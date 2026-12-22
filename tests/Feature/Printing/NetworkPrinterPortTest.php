<?php

namespace Tests\Feature\Printing;

use App\Services\Fulfillment\FulfillmentPrintService;
use Tests\TestCase;

/**
 * A network printer record must not turn the server into a client for
 * arbitrary internal services (e.g. Redis on 6379).
 */
class NetworkPrinterPortTest extends TestCase
{
    protected function send(string $connection): bool
    {
        $method = new \ReflectionMethod(FulfillmentPrintService::class, 'sendToNetworkPrinter');

        return $method->invoke(app(FulfillmentPrintService::class), $connection, 'PING');
    }

    public function test_non_printer_ports_are_refused(): void
    {
        // The dev Redis is reachable from the app container, so a connect would succeed
        $this->assertFalse($this->send('redis:6379'));
        $this->assertFalse($this->send('db:5432'));
    }

    public function test_printer_ports_are_allowed(): void
    {
        $this->assertContains(9100, FulfillmentPrintService::PRINTER_PORTS);
        $this->assertContains(515, FulfillmentPrintService::PRINTER_PORTS);
        $this->assertContains(631, FulfillmentPrintService::PRINTER_PORTS);
    }
}
