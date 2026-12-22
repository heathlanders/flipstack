<?php

namespace App\Http\Controllers\Fulfillment;

use App\Http\Controllers\Controller;
use App\Jobs\Fulfillment\ProcessTrackingWebhook;
use App\Models\Integration\IntegrationCredential;
use App\Services\Fulfillment\EasyPostService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class TrackingWebhookController extends Controller
{
    /**
     * The URL token identifies the org; the X-Hmac-Signature proves the body came
     * from EasyPost. Fails closed when the org has no webhook secret.
     */
    public function handleEasyPost(Request $request, string $token)
    {
        $credential = IntegrationCredential::where('platform', 'easypost')
            ->where('is_active', true)
            ->where('config->webhook_token', $token)
            ->first();

        if (! $credential) {
            abort(404);
        }

        $secret = (string) ($credential->config['webhook_secret'] ?? '');

        if (! EasyPostService::isValidWebhookSignature($request->getContent(), $request->header('X-Hmac-Signature'), $secret)) {
            Log::warning('EasyPost webhook rejected: invalid or missing signature', ['credential_id' => $credential->id]);

            audit_event(
                action: 'integration.easypost.webhook_rejected',
                description: 'EasyPost webhook rejected: invalid or missing signature',
                subject: $credential,
                metadata: [
                    'credential_id' => $credential->id,
                    'reason' => $secret === '' ? 'no_secret_configured' : 'bad_signature',
                    'source' => 'webhook',
                    'ip' => $request->ip(),
                ],
                severity: 'warning',
                category: 'security',
                organization: $credential->organization,
            );

            return response()->json(['status' => 'invalid_signature'], 401);
        }

        $payload = $request->all();
        $eventType = $payload['description'] ?? '';

        // Only process tracker events
        if (! str_contains($eventType, 'tracker')) {
            return response()->json(['status' => 'ignored']);
        }

        // EasyPost retries and replays deliver the same event id; process each once
        $eventId = $payload['id'] ?? null;
        if ($eventId && ! Cache::add("easypost:event:{$credential->id}:{$eventId}", true, now()->addHours(72))) {
            return response()->json(['status' => 'duplicate']);
        }

        Log::info('EasyPost webhook received', [
            'credential_id' => $credential->id,
            'event_type' => $eventType,
            'tracking_code' => $payload['result']['tracking_code'] ?? null,
        ]);

        ProcessTrackingWebhook::dispatch($payload, $credential->organization_id);

        return response()->json(['status' => 'accepted']);
    }
}
