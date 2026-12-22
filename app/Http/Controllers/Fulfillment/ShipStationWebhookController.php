<?php

namespace App\Http\Controllers\Fulfillment;

use App\Http\Controllers\Controller;
use App\Jobs\Fulfillment\ProcessShipStationWebhook;
use App\Models\Integration\IntegrationCredential;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ShipStationWebhookController extends Controller
{
    /**
     * ShipStation webhooks are unsigned, so the URL carries a per-org secret
     * token. The job fetches resource_url with that org's API credentials, so
     * only ShipStation's own API host is accepted.
     */
    public function handle(Request $request, string $token)
    {
        $credential = IntegrationCredential::where('platform', 'shipstation')
            ->where('is_active', true)
            ->where('config->webhook_token', $token)
            ->first();

        if (! $credential) {
            abort(404);
        }

        $resourceType = $request->input('resource_type');
        $resourceUrl = $request->input('resource_url');

        if (! in_array($resourceType, ['SHIP_NOTIFY', 'ORDER_NOTIFY'])) {
            return response()->json(['status' => 'ignored']);
        }

        if (! is_string($resourceUrl) || $resourceUrl === '') {
            return response()->json(['status' => 'missing_resource_url'], 400);
        }

        if (! ProcessShipStationWebhook::isShipStationApiUrl($resourceUrl)) {
            Log::warning('ShipStation webhook rejected: resource_url not on ShipStation API host', [
                'credential_id' => $credential->id,
                'resource_url' => $resourceUrl,
            ]);

            audit_event(
                action: 'integration.shipstation.webhook_rejected',
                description: 'ShipStation webhook rejected: resource_url not on ShipStation API host',
                subject: $credential,
                metadata: [
                    'credential_id' => $credential->id,
                    'host' => parse_url($resourceUrl, PHP_URL_HOST),
                    'source' => 'webhook',
                    'ip' => $request->ip(),
                ],
                severity: 'warning',
                category: 'security',
                organization: $credential->organization,
            );

            return response()->json(['status' => 'invalid_resource_url'], 422);
        }

        Log::info('ShipStation webhook received', [
            'credential_id' => $credential->id,
            'resource_type' => $resourceType,
            'resource_url' => $resourceUrl,
        ]);

        ProcessShipStationWebhook::dispatch($resourceType, $resourceUrl, $credential->id);

        return response()->json(['status' => 'accepted']);
    }
}
