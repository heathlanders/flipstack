<?php

namespace App\Services\Ebay;

use App\Services\EbayConfigService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Verifies ECDSA signatures on eBay Notification API messages
 * (e.g. MARKETPLACE_ACCOUNT_DELETION).
 */
class EbayNotificationSignatureVerifier
{
    public function __construct(protected EbayConfigService $config) {}

    /**
     * Never throws; returns false on any failure.
     */
    public function verify(string $rawBody, string $signatureHeader): bool
    {
        try {
            $decoded = base64_decode($signatureHeader, strict: true);
            $data = $decoded === false ? null : json_decode($decoded, associative: true);

            if (! is_array($data) || empty($data['kid']) || empty($data['signature'])) {
                Log::warning('EbayNotificationSignatureVerifier: malformed signature header');

                return false;
            }

            $signature = base64_decode((string) $data['signature'], strict: true);
            if ($signature === false) {
                return false;
            }

            $pem = $this->publicKey((string) $data['kid']);
            if (! $pem) {
                return false;
            }

            return openssl_verify($rawBody, $signature, $pem, OPENSSL_ALGO_SHA1) === 1;
        } catch (\Throwable $e) {
            Log::warning('EbayNotificationSignatureVerifier: verification error', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    protected function publicKey(string $kid): ?string
    {
        $cacheKey = 'ebay_notification_public_key:'.$this->envName().':'.hash('sha256', $kid);

        $cached = Cache::get($cacheKey);
        if ($cached) {
            return $cached;
        }

        $token = $this->appToken();
        if (! $token) {
            return null;
        }

        $response = Http::withToken($token)
            ->acceptJson()
            ->get($this->config->getApiBaseUrl().'/commerce/notification/v1/public_key/'.rawurlencode($kid));

        if (! $response->successful()) {
            Log::warning('EbayNotificationSignatureVerifier: public key fetch failed', [
                'status' => $response->status(),
            ]);

            return null;
        }

        $pem = $this->normalizePem((string) $response->json('key'));
        if (! $pem || ! openssl_pkey_get_public($pem)) {
            Log::warning('EbayNotificationSignatureVerifier: invalid public key returned');

            return null;
        }

        Cache::put($cacheKey, $pem, now()->addHour());

        return $pem;
    }

    /**
     * eBay may return the key on a single line; rebuild a PEM openssl accepts.
     */
    protected function normalizePem(string $key): ?string
    {
        $body = preg_replace('/-----(BEGIN|END) PUBLIC KEY-----|\s+/', '', $key);

        if (! $body) {
            return null;
        }

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split($body, 64, "\n").'-----END PUBLIC KEY-----';
    }

    protected function appToken(): ?string
    {
        $env = $this->envName();

        return Cache::remember('ebay_app_token_notification:'.$env, 60 * 110, function () {
            $clientId = $this->config->getClientId();
            $clientSecret = $this->config->getClientSecret();

            if (! $clientId || ! $clientSecret) {
                Log::warning('EbayNotificationSignatureVerifier: eBay app credentials not configured');

                return null;
            }

            $response = Http::asForm()
                ->withBasicAuth($clientId, $clientSecret)
                ->post($this->config->getOAuthTokenUrl(), [
                    'grant_type' => 'client_credentials',
                    'scope' => 'https://api.ebay.com/oauth/api_scope',
                ]);

            if (! $response->successful()) {
                Log::warning('EbayNotificationSignatureVerifier: app token request failed', [
                    'status' => $response->status(),
                ]);

                return null;
            }

            return $response->json('access_token');
        });
    }

    protected function envName(): string
    {
        return $this->config->isSandbox() ? 'sandbox' : 'production';
    }
}
