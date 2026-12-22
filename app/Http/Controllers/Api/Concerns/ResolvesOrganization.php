<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\User\User;

/**
 * Resolves the organization id for the authenticated mobile/API user.
 *
 * Shared by every Api controller so tenant resolution is consistent and safe.
 *
 * The only source is users.organization_id (the user's current team never
 * decides the org).
 *
 * Returns null when no organization can be resolved. Callers MUST handle null
 * (return empty result / 422) and must NEVER default to a hard-coded org id --
 * defaulting to org 1 leaks another tenant's data to the user.
 */
trait ResolvesOrganization
{
    protected function resolveOrganizationId(?User $user): ?int
    {
        return $user?->organization_id;
    }
}
