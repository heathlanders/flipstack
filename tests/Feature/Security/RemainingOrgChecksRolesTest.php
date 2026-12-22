<?php

namespace Tests\Feature\Security;

use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\Supplier\SupplierProductSubmission;
use App\Models\System\OnboardingProgress;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * No Gate::before bypass here: a real, unprivileged role must be stopped by the route gates.
 */
class RemainingOrgChecksRolesTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);

        $role = Role::factory()->create(['name' => 'Plain Staff', 'slug' => 'plain_staff', 'is_system' => false, 'permissions' => ['products.view']]);
        $this->org = Organization::factory()->create(['status' => 'active']);
        $team = Team::factory()->create(['organization_id' => $this->org->id]);
        $this->user = User::factory()->create(['organization_id' => $this->org->id, 'current_team_id' => $team->id, 'is_active' => true]);
        $this->user->roles()->attach($role->id, ['organization_id' => $this->org->id, 'team_id' => null]);
        $team->users()->attach($this->user->id, ['role' => 'member']);
        OnboardingProgress::create([
            'user_id' => $this->user->id, 'organization_id' => $this->org->id, 'started_at' => now()->subHour(), 'completed_at' => now(),
            'current_step' => 'completed', 'steps_completed' => ['welcome', 'profile', 'organization', 'team'],
        ]);
    }

    public function test_user_without_admin_access_cannot_review_submissions(): void
    {
        $sub = SupplierProductSubmission::factory()->create(['organization_id' => $this->org->id]);
        $this->actingAs($this->user);

        $this->get('/admin/supplier-submissions')->assertForbidden();
        $this->get("/admin/supplier-submissions/{$sub->id}")->assertForbidden();
        $this->post("/admin/supplier-submissions/{$sub->id}/approve")->assertForbidden();
        $this->post("/admin/supplier-submissions/{$sub->id}/reject", ['review_notes' => 'x'])->assertForbidden();
        $this->assertSame(SupplierProductSubmission::STATUS_PENDING_REVIEW, $sub->fresh()->status);
    }

    public function test_user_without_inventory_view_cannot_use_movement_routes(): void
    {
        $this->actingAs($this->user);

        $this->get('/inventory/movements')->assertForbidden();
        $this->get('/inventory/movements/create')->assertForbidden();
        $this->post('/inventory/movements', ['type' => 'adjustment'])->assertForbidden();
    }
}
