<?php

namespace App\Support;

use App\Models\User\User;
use App\Models\User\UserActivityLog;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

/**
 * Idle-timeout policy for Sanctum personal access tokens (config sanctum.idle_expiration_days).
 * A token that has not been used for N days (measured from last_used_at, or created_at if never used)
 * is rejected and deleted. There is no absolute expiry; sanctum.expiration stays null.
 */
class SanctumTokenPolicy
{
    public static function idleDays(): ?int
    {
        $days = (int) config('sanctum.idle_expiration_days');

        return $days > 0 ? $days : null;
    }

    /** Whole days since the token was last used, or null when the token is within the idle window. */
    public static function idleDaysExceeded(PersonalAccessToken $token): ?int
    {
        $limit = self::idleDays();
        if ($limit === null) {
            return null;
        }

        $reference = $token->last_used_at ?? $token->created_at;
        if (! $reference || ! $reference->lt(now()->subDays($limit))) {
            return null;
        }

        return (int) $reference->diffInDays(now());
    }

    /** True when the token exists, has not expired absolutely, and is within the idle window. */
    public static function isUsable(?PersonalAccessToken $token): bool
    {
        if (! $token) {
            return false;
        }
        if ($token->expires_at && $token->expires_at->isPast()) {
            return false;
        }

        return self::idleDaysExceeded($token) === null;
    }

    /** Register the Sanctum validity callback. */
    public static function register(): void
    {
        Sanctum::authenticateAccessTokensUsing(function ($token, bool $isValid) {
            if (! $isValid) {
                return false;
            }

            $idle = self::idleDaysExceeded($token);
            if ($idle === null) {
                return true;
            }

            self::reject($token, $idle);

            return false;
        });
    }

    private static function reject(PersonalAccessToken $token, int $idleDays): void
    {
        $owner = $token->tokenable instanceof User ? $token->tokenable : null;
        $tokenId = $token->id;

        // Only the request whose delete removed the row audits, so concurrent requests
        // with the same dead token emit the event once.
        if (PersonalAccessToken::whereKey($tokenId)->delete() === 1) {
            UserActivityLog::logSecurityAction(
                'auth.token_expired',
                "API token expired after {$idleDays} idle days",
                $owner,
                [
                    'token_id' => $tokenId,
                    'idle_days' => $idleDays,
                    'source' => 'api',
                ],
            );
        }
    }
}
