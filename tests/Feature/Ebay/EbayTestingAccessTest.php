<?php

namespace Tests\Feature\Ebay;

use App\Jobs\CreateEbayListingJob;
use App\Models\Catalog\ProductIntakeQueue;
use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\System\OnboardingProgress;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AssertsAudits;
use Tests\TestCase;

class EbayTestingAccessTest extends TestCase
{
    use AssertsAudits;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Queue::fake();
    }

    protected function makeUser(string $slug, array $permissions): User
    {
        $org = Organization::factory()->create(['status' => 'active']);
        $team = Team::factory()->create(['organization_id' => $org->id]);
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug), 'permissions' => $permissions]);
        $user = User::factory()->create(['organization_id' => $org->id, 'current_team_id' => $team->id, 'is_active' => true]);
        $user->roles()->attach($role->id, ['organization_id' => $org->id, 'team_id' => null]);
        $team->users()->attach($user->id, ['role' => 'admin']);
        OnboardingProgress::create([
            'user_id' => $user->id,
            'organization_id' => $org->id,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'current_step' => 'completed',
            'steps_completed' => ['welcome', 'profile', 'organization', 'team'],
        ]);

        return $user;
    }

    protected function makeItem(User $owner, string $status = 'ready'): ProductIntakeQueue
    {
        return ProductIntakeQueue::factory()->create([
            'organization_id' => $owner->organization_id,
            'team_id' => $owner->current_team_id,
            'captured_by' => $owner->id,
            'processing_status' => $status,
        ]);
    }

    public function test_non_admin_is_forbidden(): void
    {
        $lister = $this->makeUser('lister', ['inventory.view', 'inventory.update']);
        $item = $this->makeItem($lister);

        $this->actingAs($lister)->get('/ebay-testing')->assertForbidden();
        $this->actingAs($lister)->post('/ebay-testing/test-listing', ['queue_item_id' => $item->id])->assertForbidden();
        $this->actingAs($lister)->post('/ebay-testing/bulk-test', ['limit' => 5])->assertForbidden();
        $this->actingAs($lister)->patch("/ebay-testing/item/{$item->id}/status", ['status' => 'listed_on_ebay'])->assertForbidden();

        Queue::assertNothingPushed();
        $this->assertSame('ready', $item->fresh()->processing_status);
    }

    public function test_admin_cannot_touch_other_org_items(): void
    {
        $admin = $this->makeUser('admin', ['admin.access']);
        $other = $this->makeUser('lister', ['inventory.view']);
        $item = $this->makeItem($other);

        $this->actingAs($admin)->getJson("/ebay-testing/item/{$item->id}")->assertNotFound();
        $this->actingAs($admin)->post('/ebay-testing/test-listing', ['queue_item_id' => $item->id])->assertNotFound();
        $this->actingAs($admin)->patch("/ebay-testing/item/{$item->id}/status", ['status' => 'failed'])->assertNotFound();
        $this->actingAs($admin)->post('/ebay-testing/bulk-test', ['limit' => 5])
            ->assertRedirect()
            ->assertSessionHas('error');

        Queue::assertNothingPushed();
        $this->assertSame('ready', $item->fresh()->processing_status);
    }

    public function test_admin_actions_on_own_items_are_audited(): void
    {
        $admin = $this->makeUser('admin', ['admin.access']);
        $item = $this->makeItem($admin);

        $this->actingAs($admin)->post('/ebay-testing/test-listing', ['queue_item_id' => $item->id])->assertRedirect();
        Queue::assertPushed(CreateEbayListingJob::class);
        $this->assertAudited('listing.ebay.test_queued', $admin, ['queue_item_id' => $item->id]);

        $this->actingAs($admin)->patch("/ebay-testing/item/{$item->id}/status", ['status' => 'failed'])->assertRedirect();
        $this->assertSame('failed', $item->fresh()->processing_status);
        $this->assertAudited('product.intake.status_overridden', $admin, ['from' => 'ready', 'to' => 'failed']);

        $this->actingAs($admin)->post("/ebay-testing/item/{$item->id}/retry")->assertRedirect();
        $this->assertSame('ready', $item->fresh()->processing_status);
        $this->assertAudited('product.intake.retry_reset', $admin, ['queue_item_id' => $item->id]);

        $this->actingAs($admin)->post('/ebay-testing/bulk-test', ['limit' => 500])->assertSessionHasErrors('limit');
        $this->actingAs($admin)->post('/ebay-testing/bulk-test', ['limit' => 5])->assertRedirect();
        $this->assertAudited('listing.ebay.test_bulk_queued', $admin, ['queue_item_ids' => [$item->id]]);
    }

    public function test_manager_tier_with_admin_access_is_allowed_but_floor_roles_are_not(): void
    {
        $manager = $this->makeUser('manager', ['admin.access', 'inventory.view']);
        $shipper = $this->makeUser('shipper', ['fulfillment.view']);

        $this->actingAs($manager)->get('/ebay-testing')->assertOk();
        $this->actingAs($shipper)->get('/ebay-testing')->assertForbidden();
    }

    public function test_tool_is_unavailable_in_production(): void
    {
        $admin = $this->makeUser('admin', ['admin.access']);
        $item = $this->makeItem($admin);
        $this->app->detectEnvironment(fn () => 'production');

        $this->actingAs($admin)->get('/ebay-testing')->assertNotFound();
        $this->actingAs($admin)->post('/ebay-testing/test-listing', ['queue_item_id' => $item->id])->assertNotFound();
        $this->actingAs($admin)->patch("/ebay-testing/item/{$item->id}/status", ['status' => 'failed'])->assertNotFound();
        $this->actingAs($admin)->post("/ebay-testing/item/{$item->id}/retry")->assertNotFound();

        Queue::assertNothingPushed();
        $this->assertSame('ready', $item->fresh()->processing_status);
    }
}
