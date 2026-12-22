<?php

namespace Tests\Feature\Policies;

use App\Models\User\User;
use App\Policies\GeneralPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SeedsRoleUsers;
use Tests\TestCase;

/**
 * GeneralPolicy takes no resource, so it cannot enforce tenancy: it is purely role/permission based.
 * Cross-organization denial is therefore not applicable here (see the AMBIGUOUS note below).
 */
class GeneralPolicyTest extends TestCase
{
    use RefreshDatabase;
    use SeedsRoleUsers;

    private GeneralPolicy $policy;

    /** @var array<string, User> */
    private array $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSystemRoles();
        $this->policy = new GeneralPolicy;
        [$org] = $this->makeOrgWithTeam();
        $this->users = $this->makeUsersForEveryRole($org);
        $this->users['(no role)'] = User::factory()->create(['organization_id' => $org->id, 'is_active' => true]);
    }

    public static function matrix(): array
    {
        $everyone = ['super_admin', 'organization_owner', 'admin', 'manager', 'buyer', 'sourcing_specialist',
            'fulfillment_manager', 'lister', 'listing_specialist', 'shipper', 'support_agent', 'employee'];
        $top = ['super_admin', 'organization_owner', 'admin'];
        // permission not held by any seeded role: only the owner/admin role bypass applies
        $ownerAdmin = ['organization_owner', 'admin'];

        return [
            'adminAccess' => ['adminAccess', $top],
            'viewAnalytics' => ['viewAnalytics', $everyone],
            'exportAnalytics' => ['exportAnalytics', $top],
            'viewReports' => ['viewReports', [...$top, 'manager', 'buyer', 'sourcing_specialist', 'fulfillment_manager']],
            'createReports' => ['createReports', [...$top, 'manager']],
            'exportReports' => ['exportReports', $top],
            'viewSettings' => ['viewSettings', $everyone],
            'editSettings' => ['editSettings', $top],
            'manageBilling' => ['manageBilling', $top],
            'viewBilling' => ['viewBilling', $top],
            'manageIntegrations' => ['manageIntegrations', $top],
            'viewIntegrations' => ['viewIntegrations', [...$top, 'manager', 'buyer', 'sourcing_specialist', 'fulfillment_manager', 'lister', 'listing_specialist', 'shipper']],
            // AMBIGUOUS: the policy checks 'data.export'/'data.import' but SystemRoleSeeder defines 'export.data'/'import.data',
            // so super_admin (which has the seeded names) is denied. Pinned as-is.
            'exportData' => ['exportData', $ownerAdmin],
            'importData' => ['importData', $ownerAdmin],
            'manageBackups' => ['manageBackups', $top],
            'viewAuditLog' => ['viewAuditLog', $top],
            'exportAuditLog' => ['exportAuditLog', $top],
            'manageRoles' => ['manageRoles', $ownerAdmin],
            'viewRoles' => ['viewRoles', $top],
            // AMBIGUOUS: policy checks 'roles.assign' but the seed defines 'roles.assign_users'. Pinned as-is.
            'assignRoles' => ['assignRoles', $ownerAdmin],
            // admin passes because User::hasPermission() returns true for admin, not because the policy names them
            'managePermissions' => ['managePermissions', $ownerAdmin],
            'accessDeveloperFeatures' => ['accessDeveloperFeatures', $ownerAdmin],
            'manageApiTokens' => ['manageApiTokens', $ownerAdmin],
            'viewSystemHealth' => ['viewSystemHealth', $ownerAdmin],
            'manageWebhooks' => ['manageWebhooks', $ownerAdmin],
            'accessAdvancedFeatures' => ['accessAdvancedFeatures', $ownerAdmin],
        ];
    }

    #[DataProvider('matrix')]
    public function test_ability_per_role(string $ability, array $allowed): void
    {
        $this->assertAllowedOnly($ability, $this->users, fn ($u) => $this->policy->$ability($u), $allowed);
    }

    public function test_typed_export_and_import_follow_the_base_permission(): void
    {
        foreach (['users', 'teams', 'analytics', 'audit_log', 'inventory', 'products'] as $type) {
            // AMBIGUOUS: the 'inventory'/'products' branches name buyer/lister but the base 'data.export' check blocks them first.
            $this->assertAllowedOnly("exportData($type)", $this->users, fn ($u) => $this->policy->exportData($u, $type), ['organization_owner', 'admin']);
        }
        foreach (['users', 'inventory', 'products'] as $type) {
            $this->assertAllowedOnly("importData($type)", $this->users, fn ($u) => $this->policy->importData($u, $type), ['organization_owner', 'admin']);
        }
    }

    public function test_policy_ignores_tenancy_for_users_of_another_org(): void
    {
        // AMBIGUOUS: no organization argument exists, so an owner of ANY org passes. Every caller must scope the resource itself.
        [$otherOrg] = $this->makeOrgWithTeam();
        $outsider = $this->makeRoleUser('organization_owner', $otherOrg);
        $this->assertTrue($this->policy->viewAuditLog($outsider));
    }
}
