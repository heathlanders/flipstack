<?php

namespace Tests\Feature\Routing;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Paths the mobile app and Vue components call must resolve. Route groups in
 * routes/api.php already get the /api prefix; a second 'api/' doubled it.
 */
class ClientApiPathsTest extends TestCase
{
    public static function clientPaths(): array
    {
        return [
            // mobile/lib/data/services/print_service.dart
            'print single' => ['POST', '/api/v1/printing/print/single/1'],
            'print batch' => ['POST', '/api/v1/printing/print/batch'],
            'printer discover' => ['POST', '/api/v1/printing/printers/discover'],
            'printer add discovered' => ['POST', '/api/v1/printing/printers/add-discovered'],
            'printer test' => ['POST', '/api/v1/printing/printers/1/test'],
            // mobile alert_service.dart + StockAlertPanel.vue
            'alerts index' => ['GET', '/api/v1/inventory/alerts'],
            'alerts summary' => ['GET', '/api/v1/inventory/alerts/summary'],
            'alerts dismiss' => ['POST', '/api/v1/inventory/alerts/0b7e1c3a-6a1f-4c0e-9d2b-3f5e8a9c1d2e/dismiss'],
            'alerts dismiss all' => ['POST', '/api/v1/inventory/alerts/dismiss-all'],
        ];
    }

    /**
     * @dataProvider clientPaths
     */
    public function test_client_path_resolves_to_a_route(string $method, string $path): void
    {
        $route = Route::getRoutes()->match(request()->create($path, $method));

        $this->assertStringStartsWith('api/v1/', $route->uri());
    }

    public function test_no_route_has_a_doubled_api_prefix(): void
    {
        $doubled = collect(Route::getRoutes())->map->uri()->filter(fn ($uri) => str_starts_with($uri, 'api/api/'));

        $this->assertSame([], $doubled->values()->all());
    }
}
