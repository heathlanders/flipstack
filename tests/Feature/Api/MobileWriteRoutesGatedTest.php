<?php

namespace Tests\Feature\Api;

use App\Models\Organization\Organization;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\Support\AssertsAudits;
use Tests\TestCase;

/**
 * Regression guard for the mobile authz hole: every authenticated write route
 * under api/ must carry an api.permission / api.role gate unless it is
 * explicitly allowlisted below with a reason.
 */
class MobileWriteRoutesGatedTest extends TestCase
{
    use AssertsAudits;
    use RefreshDatabase;

    /**
     * URIs (exact, as in route:list) intentionally left without api.permission / api.role.
     *
     * @var array<string, string>
     */
    private const ALLOWLIST = [
        // Pre-auth or token lifecycle: no authenticated actor to authorize.
        'api/auth/login' => 'pre-auth',
        'api/auth/register' => 'pre-auth',
        'api/auth/forgot-password' => 'pre-auth',
        'api/auth/reset-password' => 'pre-auth',
        'api/auth/two-factor-challenge' => 'pre-auth',
        'api/auth/logout' => 'own session',
        'api/auth/refresh' => 'own token',
        'api/auth/fcm-token' => 'own device token',
        // Self-scoped profile and preferences.
        'api/profile' => 'own profile',
        'api/profile/password' => 'own password',
        'api/profile/sessions/{sessionId}' => 'own sessions',
        'api/users/profile/preferences' => 'own preferences',
        // Self-scoped notifications and activity.
        'api/notifications/{id}/read' => 'own notifications',
        'api/notifications/mark-all-read' => 'own notifications',
        'api/notifications/{id}' => 'own notifications',
        'api/analytics/track-activity' => 'own activity telemetry',
        // Pure function, no state change.
        'api/detect-identifier-type' => 'pure function',
        // Signature-verified by the controller.
        'api/webhooks/amazon' => 'webhook signature',
        'api/webhooks/ebay' => 'webhook signature',
        'api/webhooks/ebay/{credential}' => 'webhook signature',
        // Self-service, organization checked in the controller.
        'api/teams/{team}/join' => 'self-service',
        'api/teams/{team}/leave' => 'self-service',
    ];

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organization = Organization::factory()->create();
        // api/v1 routes in web.php run under the web stack; only CSRF is bypassed here.
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    private function userWithRole(string $slug, array $permissions = []): User
    {
        $role = Role::create([
            'name' => ucfirst(str_replace('_', ' ', $slug)),
            'slug' => $slug,
            'scope' => 'organization',
            'permissions' => $permissions,
            'organization_id' => $this->organization->id,
            'is_active' => true,
            'level' => 100,
        ]);

        $user = User::factory()->create(['organization_id' => $this->organization->id]);
        $user->roles()->attach($role->id, [
            'organization_id' => $this->organization->id,
            'team_id' => null,
        ]);

        return $user->fresh();
    }

    public function test_every_api_write_route_is_gated_or_allowlisted(): void
    {
        $offenders = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/')) {
                continue;
            }

            $methods = array_values(array_diff($route->methods(), ['GET', 'HEAD']));
            if ($methods === [] || array_key_exists($uri, self::ALLOWLIST)) {
                continue;
            }

            $gated = collect($route->gatherMiddleware())
                ->contains(fn ($mw) => is_string($mw)
                    && (str_starts_with($mw, 'api.permission:') || str_starts_with($mw, 'api.role:')));

            if (! $gated) {
                $offenders[] = implode('|', $methods).' '.$uri;
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "Ungated api/ write routes (add api.permission:/api.role: or allowlist with a reason):\n".implode("\n", $offenders),
        );
    }

    public function test_employee_is_denied_on_gated_write_routes_in_enforce_mode(): void
    {
        config(['mobile.authz_enforce' => true]);
        $user = $this->userWithRole('employee', []);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/inventory/adjust-stock', [])->assertStatus(403);
        $this->assertAudited('security.mobile.authz_denied', $user, [
            'gate_type' => 'permission',
            'mode' => 'enforce',
            'required' => 'inventory.manage_stock',
        ]);

        $this->postJson('/api/ebay/sync/all', [])->assertStatus(403);
        $this->assertAudited('security.mobile.authz_denied', $user, [
            'gate_type' => 'permission',
            'mode' => 'enforce',
            'required' => 'integrations.manage',
        ]);
    }

    public function test_role_with_permission_passes_the_gate(): void
    {
        config(['mobile.authz_enforce' => true]);
        $user = $this->userWithRole('fulfillment_manager', ['inventory.manage_stock']);
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson('/api/v1/inventory/adjust-stock', []);

        $this->assertNotSame(403, $response->getStatusCode());
        $this->assertNotAudited('security.mobile.authz_denied', $user);
    }
}
