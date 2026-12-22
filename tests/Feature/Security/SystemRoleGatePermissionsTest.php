<?php

namespace Tests\Feature\Security;

use App\Models\Organization\Organization;
use App\Models\User\Role;
use App\Models\User\User;
use Database\Seeders\Production\SystemRoleSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AssertsAudits;
use Tests\TestCase;

/**
 * System roles must hold the slugs the mobile API gates check, or turning
 * on MOBILE_AUTHZ_ENFORCE locks managers out of stock and buyers out of Quick Capture.
 */
class SystemRoleGatePermissionsTest extends TestCase
{
    use AssertsAudits;
    use RefreshDatabase;

    private const EXPECTED = [
        'admin' => ['inventory.manage_stock', 'products.import', 'intake.view', 'intake.process'],
        'manager' => ['inventory.manage_stock'],
        'buyer' => ['intake.view', 'intake.process'],
        'sourcing_specialist' => ['intake.view', 'intake.process'],
    ];

    private function permissionsOf(string $slug): array
    {
        $raw = DB::table('roles')->where('slug', $slug)->whereNull('organization_id')->value('permissions');

        return json_decode($raw ?? '[]', true) ?: [];
    }

    private function userWithSystemRole(string $slug): User
    {
        $organization = Organization::factory()->create();
        $user = User::factory()->create(['organization_id' => $organization->id]);
        $user->roles()->attach(Role::where('slug', $slug)->whereNull('organization_id')->value('id'), [
            'organization_id' => $organization->id,
            'team_id' => null,
        ]);

        return $user->fresh();
    }

    public function test_seeded_system_roles_hold_gate_permissions(): void
    {
        $this->seed(SystemRoleSeeder::class);

        foreach (self::EXPECTED as $slug => $expected) {
            foreach ($expected as $permission) {
                $this->assertContains($permission, $this->permissionsOf($slug), "{$slug} lacks {$permission}");
            }
        }
    }

    public function test_migration_grants_permissions_to_existing_system_roles(): void
    {
        $this->seed(SystemRoleSeeder::class);
        $organization = Organization::factory()->create();

        // Simulate a database seeded before the change.
        DB::table('roles')->where('slug', 'buyer')->whereNull('organization_id')
            ->update(['permissions' => json_encode(['products.view'])]);

        $migration = require database_path('migrations/2026_11_24_000002_grant_gated_permissions_to_system_roles.php');
        $migration->up();

        $this->assertEqualsCanonicalizing(
            ['products.view', 'intake.view', 'intake.process'],
            $this->permissionsOf('buyer'),
        );
        $this->assertDatabaseHas('user_activity_logs', [
            'action' => 'role.permissions.granted',
            'organization_id' => $organization->id,
            'category' => 'security',
        ]);

        $migration->up();
        $this->assertCount(3, $this->permissionsOf('buyer'), 'migration must be idempotent');
    }

    public function test_dev_role_seeder_matches_production_grants(): void
    {
        $this->seed(RoleSeeder::class);

        foreach (self::EXPECTED as $slug => $expected) {
            foreach ($expected as $permission) {
                $this->assertContains($permission, $this->permissionsOf($slug), "RoleSeeder {$slug} lacks {$permission}");
            }
        }
    }

    public function test_migration_down_removes_only_the_grants(): void
    {
        $this->seed(SystemRoleSeeder::class);
        $migration = require database_path('migrations/2026_11_24_000002_grant_gated_permissions_to_system_roles.php');
        $migration->down();

        $this->assertNotContains('intake.process', $this->permissionsOf('buyer'));
        $this->assertContains('products.view', $this->permissionsOf('buyer'));
    }

    public function test_enforced_gates_admit_seeded_buyer_and_manager(): void
    {
        $this->seed(SystemRoleSeeder::class);
        config(['mobile.authz_enforce' => true]);
        $this->withoutMiddleware(ValidateCsrfToken::class);

        $buyer = $this->userWithSystemRole('buyer');
        $this->actingAs($buyer, 'sanctum')
            ->postJson('/api/mobile/intake/quick-capture', [])
            ->assertStatus(422);

        $manager = $this->userWithSystemRole('manager');
        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/inventory/adjust-stock', [])
            ->assertStatus(422);

        $employee = $this->userWithSystemRole('employee');
        $this->actingAs($employee, 'sanctum')
            ->postJson('/api/mobile/intake/quick-capture', [])
            ->assertForbidden();
    }
}
