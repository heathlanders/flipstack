<?php

namespace App\Jobs\Fulfillment;

use App\Models\Fulfillment\Shipment;
use App\Models\Integration\IntegrationCredential;
use App\Services\Fulfillment\TrackingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ProcessShipStationWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(
        protected string $resourceType,
        protected string $resourceUrl,
        public int $credentialId
    ) {
        $this->onQueue('fulfillment');
    }

    public static function isShipStationApiUrl(string $url): bool
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? null) === 'https'
            && ($parts['host'] ?? null) === 'ssapi.shipstation.com'
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['port']);
    }

    public function handle(TrackingService $trackingService): void
    {
        // The credential is the one whose webhook token received the request
        $credential = IntegrationCredential::where('id', $this->credentialId)
            ->where('platform', 'shipstation')
            ->where('is_active', true)
            ->first();

        if (! $credential || ! self::isShipStationApiUrl($this->resourceUrl)) {
            Log::warning('ShipStation webhook dropped: credential inactive or resource_url not allowed', [
                'credential_id' => $this->credentialId,
            ]);

            return;
        }

        withAuditActor(null, fn () => $this->process($credential, $trackingService), [
            'source' => 'webhook',
            'webhook_topic' => 'shipstation.'.strtolower($this->resourceType),
        ], $credential->organization);
    }

    protected function process(IntegrationCredential $credential, TrackingService $trackingService): void
    {
        try {
            $response = Http::withBasicAuth($credential->decrypted_client_id, $credential->decrypted_client_secret)
                ->withoutRedirecting()
                ->timeout(30)
                ->get($this->resourceUrl);

            if ($response->failed()) {
                Log::error('Failed to fetch ShipStation webhook resource', [
                    'resource_url' => $this->resourceUrl,
                    'status' => $response->status(),
                ]);
                throw new \Exception('Failed to fetch ShipStation resource data');
            }

            $data = $response->json();

            if ($this->resourceType === 'SHIP_NOTIFY') {
                $this->processShipNotify($data, $credential->organization_id, $trackingService);
            }
        } catch (\Exception $e) {
            Log::error('Failed to process ShipStation webhook', [
                'error' => $e->getMessage(),
                'resource_type' => $this->resourceType,
                'resource_url' => $this->resourceUrl,
            ]);
            throw $e;
        }
    }

    protected function processShipNotify(array $data, int $organizationId, TrackingService $trackingService): void
    {
        $shipments = isset($data['shipments']) ? $data['shipments'] : [$data];

        foreach ($shipments as $shipmentData) {
            $trackingNumber = $shipmentData['trackingNumber'] ?? null;
            $orderId = (string) ($shipmentData['orderId'] ?? '');

            if ($orderId === '' && ! $trackingNumber) {
                continue;
            }

            $shipment = Shipment::withoutGlobalScope('organization')
                ->where('organization_id', $organizationId)
                ->when($orderId, fn ($q) => $q->where('shipstation_order_id', $orderId))
                ->when(! $orderId && $trackingNumber, fn ($q) => $q->where('tracking_number', $trackingNumber))
                ->first();

            if (! $shipment) {
                Log::info('ShipStation webhook for unknown shipment', [
                    'tracking_number' => $trackingNumber,
                    'shipstation_order_id' => $orderId,
                ]);

                continue;
            }

            $trackingService->processShipStationUpdate([
                'tracking_code' => $trackingNumber,
                'status' => $shipmentData['shipmentStatus'] ?? null,
                'carrier' => $shipmentData['carrierCode'] ?? null,
                'shipment' => $shipment,
            ]);
        }
    }
}
