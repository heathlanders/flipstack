<?php

use App\Models\Organization\Organization;
use App\Support\AuditHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The mobile API permission gates need slugs that some system roles never
 * had (managers could not adjust stock, buyers could not use Quick Capture).
 * Admins already pass every check through User::hasPermission; their grants keep
 * the role data honest. Mirrors the SystemRoleSeeder change for seeded databases.
 */
return new class extends Migration
{
    // Postgres aborts the whole transaction on any failed statement, so a failed
    // audit insert would roll back the grants. The grants are idempotent instead.
    public $withinTransaction = false;

    private const GRANTS = [
        'admin' => ['inventory.manage_stock', 'products.import', 'intake.view', 'intake.process'],
        'manager' => ['inventory.manage_stock'],
        'buyer' => ['intake.view', 'intake.process'],
        'sourcing_specialist' => ['intake.view', 'intake.process'],
    ];

    public function up(): void
    {
        foreach (self::GRANTS as $slug => $grants) {
            $this->systemRoles($slug)->each(function ($role) use ($grants) {
                $permissions = json_decode($role->permissions ?? '[]', true) ?: [];
                $this->save($role->id, array_values(array_unique(array_merge($permissions, $grants))));
            });
        }

        // System roles are shared by every organization, and audit rows are per organization.
        Organization::query()->each(fn (Organization $organization) => AuditHelper::event(
            action: 'role.permissions.granted',
            description: 'Granted mobile API gate permissions to system roles',
            metadata: ['grants' => self::GRANTS, 'source' => 'migration'],
            severity: 'warning',
            category: 'security',
            organization: $organization,
        ));
    }

    public function down(): void
    {
        foreach (self::GRANTS as $slug => $grants) {
            $this->systemRoles($slug)->each(function ($role) use ($grants) {
                $permissions = json_decode($role->permissions ?? '[]', true) ?: [];
                $this->save($role->id, array_values(array_diff($permissions, $grants)));
            });
        }
    }

    private function systemRoles(string $slug)
    {
        return DB::table('roles')
            ->where('slug', $slug)
            ->whereNull('organization_id')
            ->get(['id', 'permissions']);
    }

    private function save(int $id, array $permissions): void
    {
        DB::table('roles')->where('id', $id)->update([
            'permissions' => json_encode($permissions),
            'updated_at' => now(),
        ]);
    }
};
