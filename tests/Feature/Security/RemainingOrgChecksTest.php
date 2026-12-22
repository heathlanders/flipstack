<?php

namespace Tests\Feature\Security;

use App\Models\Catalog\Category;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductIntakeQueue;
use App\Models\Inventory\InventoryLocation;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\LabelingWorkOrder;
use App\Models\Inventory\LabelingWorkOrderItem;
use App\Models\Inventory\WarehouseBin;
use App\Models\Inventory\WarehouseZone;
use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\Printing\LabelTemplate;
use App\Models\Printing\OrganizationPrinter;
use App\Models\Printing\PrintJob;
use App\Models\Supplier\SupplierProductSubmission;
use App\Models\System\BulkOperationJob;
use App\Models\System\OnboardingProgress;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Support\AssertsAudits;
use Tests\TestCase;

/**
 * Label printing, category parents, bulk operations, mobile labeling,
 * supplier submission review and inventory movements must stay inside one org.
 */
class RemainingOrgChecksTest extends TestCase
{
    use AssertsAudits, RefreshDatabase;

    protected Organization $orgA;

    protected Organization $orgB;

    protected User $userA;

    protected User $userB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Queue::fake();
        // Route `can:` gates are bypassed so only tenancy (scope / explicit checks) can stop a request
        Gate::before(fn () => true);

        $ownerRole = Role::factory()->create(['name' => 'Organization Owner', 'slug' => 'organization_owner', 'is_system' => true]);

        [$this->orgA, $this->userA] = $this->makeTenant($ownerRole);
        [$this->orgB, $this->userB] = $this->makeTenant($ownerRole);
    }

    protected function makeTenant(Role $role): array
    {
        $org = Organization::factory()->create(['status' => 'active']);
        $team = Team::factory()->create(['organization_id' => $org->id]);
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

        return [$org, $user];
    }

    protected function product(Organization $org, User $user): Product
    {
        return Product::factory()->create([
            'organization_id' => $org->id,
            'category_id' => Category::factory()->create(['organization_id' => $org->id])->id,
            'created_by' => $user->id,
        ]);
    }

    protected function template(Organization $org): LabelTemplate
    {
        return LabelTemplate::create([
            'organization_id' => $org->id, 'name' => 'T', 'width_mm' => 50, 'height_mm' => 25, 'template_data' => ['x' => 1],
        ]);
    }

    protected function printer(Organization $org): OrganizationPrinter
    {
        return OrganizationPrinter::create([
            'organization_id' => $org->id, 'name' => 'P', 'printer_type' => 'network', 'connection_string' => '10.0.0.1', 'driver' => 'zebra_zpl',
        ]);
    }

    // ---- Site 1: label printing -------------------------------------------------

    public function test_label_print_single_rejects_other_orgs_product(): void
    {
        $product = $this->product($this->orgA, $this->userA);
        Sanctum::actingAs($this->userB, ['*']);

        $this->postJson(route('api.v1.printing.print.single', $product->id), ['quantity' => 1])->assertNotFound();
        $this->assertSame(0, PrintJob::withoutGlobalScopes()->count());
    }

    public function test_label_print_rejects_other_orgs_template_and_printer(): void
    {
        $own = $this->product($this->orgB, $this->userB);
        $foreignTemplate = $this->template($this->orgA);
        $foreignPrinter = $this->printer($this->orgA);
        Sanctum::actingAs($this->userB, ['*']);

        $this->postJson(route('api.v1.printing.print.single', $own->id), ['template_id' => $foreignTemplate->id, 'printer_id' => $this->printer($this->orgB)->id])
            ->assertStatus(422)->assertJsonValidationErrors('template_id');
        $this->postJson(route('api.v1.printing.print.single', $own->id), ['template_id' => $this->template($this->orgB)->id, 'printer_id' => $foreignPrinter->id])
            ->assertStatus(422)->assertJsonValidationErrors('printer_id');
        $this->assertSame(0, PrintJob::withoutGlobalScopes()->count());
    }

    public function test_label_print_batch_rejects_other_orgs_products(): void
    {
        $foreign = $this->product($this->orgA, $this->userA);
        Sanctum::actingAs($this->userB, ['*']);

        $this->postJson(route('api.v1.printing.print.batch'), ['product_ids' => [$foreign->id]])
            ->assertStatus(422)->assertJsonValidationErrors('product_ids.0');
        $this->assertSame(0, PrintJob::withoutGlobalScopes()->count());
    }

    // ---- Site 2: category parent lookups ----------------------------------------

    public function test_category_store_update_move_reject_other_orgs_parent(): void
    {
        $foreignParent = Category::factory()->create(['organization_id' => $this->orgA->id, 'name' => 'A parent']);
        $own = Category::factory()->create(['organization_id' => $this->orgB->id, 'name' => 'B own']);
        $this->actingAs($this->userB);

        $this->post('/inventory/categories', ['name' => 'Sneaky', 'parent_id' => $foreignParent->id])->assertSessionHasErrors();
        $this->put("/inventory/categories/{$own->id}", ['name' => 'B own', 'parent_id' => $foreignParent->id])->assertSessionHasErrors();
        $this->post("/inventory/categories/{$own->id}/move", ['new_parent_id' => $foreignParent->id])->assertSessionHasErrors();

        $this->assertNull(Category::withoutGlobalScopes()->where('name', 'Sneaky')->first());
        $this->assertNull($own->fresh()->parent_id);
    }

    // ---- Site 3: bulk operations ------------------------------------------------

    public function test_bulk_preview_and_execute_reject_other_orgs_products(): void
    {
        $foreign = $this->product($this->orgA, $this->userA);
        $this->actingAs($this->userB);
        $body = ['product_ids' => [$foreign->id], 'operation' => 'update_status', 'data' => ['status' => 'archived']];

        $this->postJson('/inventory/bulk/preview', $body)->assertForbidden();
        $this->postJson('/inventory/bulk/execute', $body)->assertForbidden();
        $this->assertSame(0, BulkOperationJob::withoutGlobalScopes()->count());
    }

    public function test_bulk_execute_rejects_other_orgs_category_and_audits_own_run(): void
    {
        $own = $this->product($this->orgB, $this->userB);
        $foreignCategory = Category::factory()->create(['organization_id' => $this->orgA->id]);
        $this->actingAs($this->userB);

        $this->postJson('/inventory/bulk/execute', [
            'product_ids' => [$own->id], 'operation' => 'update_category', 'data' => ['category_id' => $foreignCategory->id],
        ])->assertStatus(422);
        $this->assertSame(0, BulkOperationJob::withoutGlobalScopes()->count());

        $ownCategory = Category::factory()->create(['organization_id' => $this->orgB->id]);
        $this->postJson('/inventory/bulk/execute', [
            'product_ids' => [$own->id], 'operation' => 'update_category', 'data' => ['category_id' => $ownCategory->id],
        ])->assertOk();
        $this->assertAudited('product.bulk_operation_started', $this->userB, ['operation' => 'update_category', 'count' => 1]);
    }

    // ---- Site 4: mobile labeling ------------------------------------------------

    public function test_mobile_suggest_bin_rejects_other_orgs_product_location_and_bins(): void
    {
        $foreignProduct = $this->product($this->orgA, $this->userA);
        $ownProduct = $this->product($this->orgB, $this->userB);
        $foreignZone = WarehouseZone::create(['organization_id' => $this->orgA->id, 'location_id' => InventoryLocation::factory()->create(['organization_id' => $this->orgA->id])->id, 'name' => 'Z', 'code' => 'ZA', 'type' => 'storage', 'is_active' => true]);
        WarehouseBin::create(['zone_id' => $foreignZone->id, 'code' => 'A1', 'is_active' => true, 'barcode' => 'FOREIGN-BIN']);
        Sanctum::actingAs($this->userB, ['*']);

        $this->getJson('/api/labeling/suggest-bin?product_id='.$foreignProduct->id)->assertNotFound();

        // Org B has no bins: must not be handed org A's bin
        $this->getJson('/api/labeling/suggest-bin?product_id='.$ownProduct->id)
            ->assertOk()->assertJsonPath('success', false)->assertJsonMissingPath('bin');
    }

    // ---- Site 5: supplier submissions -------------------------------------------

    public function test_supplier_submission_review_is_org_scoped_and_audited(): void
    {
        $foreign = SupplierProductSubmission::factory()->create(['organization_id' => $this->orgA->id]);
        $this->actingAs($this->userB);

        $this->get("/admin/supplier-submissions/{$foreign->id}")->assertNotFound();
        $this->post("/admin/supplier-submissions/{$foreign->id}/approve")->assertNotFound();
        $this->post("/admin/supplier-submissions/{$foreign->id}/reject", ['review_notes' => 'no'])->assertNotFound();

        $this->assertSame(SupplierProductSubmission::STATUS_PENDING_REVIEW, $foreign->fresh()->status);
        $this->assertSame(0, ProductIntakeQueue::withoutGlobalScopes()->count());

        $own = SupplierProductSubmission::factory()->create(['organization_id' => $this->orgB->id]);
        $this->post("/admin/supplier-submissions/{$own->id}/approve")->assertRedirect();
        $this->assertSame(SupplierProductSubmission::STATUS_APPROVED, $own->fresh()->status);
        $intake = ProductIntakeQueue::withoutGlobalScopes()->findOrFail($own->fresh()->intake_queue_id);
        $this->assertSame($this->userB->current_team_id, $intake->team_id);
        $this->assertSame($this->userB->id, $intake->captured_by);
        $this->assertSame($this->orgB->id, $intake->organization_id);
        $this->assertAudited('supplier.submission.approved', $this->userB, ['submission_id' => $own->id]);

        $own2 = SupplierProductSubmission::factory()->create(['organization_id' => $this->orgB->id]);
        $this->post("/admin/supplier-submissions/{$own2->id}/reject", ['review_notes' => 'bad photos'])->assertRedirect();
        $this->assertAudited('supplier.submission.rejected', $this->userB, ['submission_id' => $own2->id]);
    }

    public function test_supplier_submission_routes_require_admin_access_gate(): void
    {
        $route = app('router')->getRoutes()->getByName('admin.supplier-submissions.approve');
        $this->assertContains('can:admin.access', $route->gatherMiddleware());
        $route = app('router')->getRoutes()->getByName('admin.supplier-submissions.reject');
        $this->assertContains('can:admin.access', $route->gatherMiddleware());
    }

    // ---- Site 6: inventory movements (was unauthenticated) ----------------------

    public function test_inventory_movement_web_routes_require_login(): void
    {
        $before = InventoryMovement::withoutGlobalScopes()->count();

        $this->get('/inventory/movements')->assertRedirect();
        $this->get('/inventory/movements/create')->assertRedirect();
        $this->get('/inventory/movements/does-not-matter')->assertRedirect();
        $this->post('/inventory/movements', ['type' => 'adjustment'])->assertRedirect();

        $this->assertSame($before, InventoryMovement::withoutGlobalScopes()->count());
    }

    public function test_inventory_movement_guest_json_gets_401(): void
    {
        $this->getJson('/inventory/movements')->assertUnauthorized();
        $this->postJson('/inventory/movements', ['type' => 'adjustment'])->assertUnauthorized();
    }

    // ---- labeling items, bins, submissions ----

    protected function workOrderItem(Organization $org, User $user, ?string $locationId = null, array $itemAttrs = []): LabelingWorkOrderItem
    {
        $wo = LabelingWorkOrder::create([
            'organization_id' => $org->id, 'work_order_number' => 'WO-'.uniqid(), 'source_type' => 'manual',
            'location_id' => $locationId, 'status' => 'open', 'priority' => 'standard', 'total_items' => 1,
        ]);

        return LabelingWorkOrderItem::create(array_merge([
            'work_order_id' => $wo->id, 'product_id' => $this->product($org, $user)->id, 'quantity' => 1, 'status' => 'pending',
        ], $itemAttrs));
    }

    protected function bin(Organization $org, string $barcode, ?string $locationId = null): WarehouseBin
    {
        $zone = WarehouseZone::create([
            'organization_id' => $org->id,
            'location_id' => $locationId ?? InventoryLocation::factory()->create(['organization_id' => $org->id])->id,
            'name' => 'Z', 'code' => 'Z'.uniqid(), 'type' => 'storage', 'is_active' => true,
        ]);

        return WarehouseBin::create(['zone_id' => $zone->id, 'code' => 'B'.uniqid(), 'is_active' => true, 'barcode' => $barcode, 'current_count' => 0]);
    }

    public static function labelingItemRoutes(): array
    {
        return [
            'mark-labeled' => ['mark-labeled', []],
            'scan-bin' => ['scan-bin', ['barcode' => 'SAME-BARCODE']],
            'skip' => ['skip', ['reason' => 'nope']],
            'verify' => ['verify', ['barcode' => 'SAME-BARCODE']],
        ];
    }

    /**
     * @dataProvider labelingItemRoutes
     */
    public function test_labeling_item_actions_are_404_for_other_orgs_item(string $action, array $body): void
    {
        $bin = $this->bin($this->orgA, 'SAME-BARCODE');
        $item = $this->workOrderItem($this->orgA, $this->userA, null, ['status' => 'shelved', 'bin_id' => $bin->id]);
        Sanctum::actingAs($this->userB, ['*']);

        $this->postJson("/api/labeling/items/{$item->id}/{$action}", $body)->assertNotFound();

        $fresh = LabelingWorkOrderItem::withoutGlobalScopes()->find($item->id);
        $this->assertSame('shelved', $fresh->status);
        $this->assertFalse($fresh->bin_verified);
        $this->assertNull($fresh->skip_reason);
        $this->assertSame(0, $bin->fresh()->current_count);
    }

    public function test_scan_bin_resolves_callers_own_bin_when_barcodes_collide(): void
    {
        $foreignBin = $this->bin($this->orgA, 'SAME-BARCODE');
        $ownBin = $this->bin($this->orgB, 'SAME-BARCODE');
        $item = $this->workOrderItem($this->orgB, $this->userB);
        Sanctum::actingAs($this->userB, ['*']);

        $this->postJson("/api/labeling/items/{$item->id}/scan-bin", ['barcode' => 'SAME-BARCODE'])->assertOk();

        $this->assertSame($ownBin->id, LabelingWorkOrderItem::withoutGlobalScopes()->find($item->id)->bin_id);
        $this->assertSame(1, $ownBin->fresh()->current_count);
        $this->assertSame(0, $foreignBin->fresh()->current_count);
    }

    public function test_scan_bin_cannot_use_a_bin_only_another_org_has(): void
    {
        $foreignBin = $this->bin($this->orgA, 'ONLY-A');
        $item = $this->workOrderItem($this->orgB, $this->userB);
        Sanctum::actingAs($this->userB, ['*']);

        $this->withoutExceptionHandling();
        try {
            $this->postJson("/api/labeling/items/{$item->id}/scan-bin", ['barcode' => 'ONLY-A']);
            $this->fail('Expected the foreign bin to be unresolvable');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No bin found', $e->getMessage());
        }
        $this->assertSame(0, $foreignBin->fresh()->current_count);
        $this->assertNull(LabelingWorkOrderItem::withoutGlobalScopes()->find($item->id)->bin_id);
    }

    public function test_suggest_bin_rejects_foreign_location_id(): void
    {
        $foreignLocation = InventoryLocation::factory()->create(['organization_id' => $this->orgA->id]);
        $this->bin($this->orgA, 'A-BIN', $foreignLocation->id);
        $own = $this->product($this->orgB, $this->userB);
        Sanctum::actingAs($this->userB, ['*']);

        $res = $this->getJson('/api/labeling/suggest-bin?product_id='.$own->id.'&location_id='.$foreignLocation->id);
        $this->assertTrue($res->status() === 422 || $res->json('success') === false);
        $res->assertJsonMissingPath('bin');
    }

    public function test_bulk_execute_rejects_other_orgs_brand(): void
    {
        $own = $this->product($this->orgB, $this->userB);
        $foreignBrand = \App\Models\Catalog\Brand::create(['organization_id' => $this->orgA->id, 'name' => 'A Brand', 'slug' => 'a-brand']);
        $this->actingAs($this->userB);

        $this->postJson('/inventory/bulk/execute', [
            'product_ids' => [$own->id], 'operation' => 'update_brand', 'data' => ['brand_id' => $foreignBrand->id],
        ])->assertStatus(422);
        $this->assertSame(0, BulkOperationJob::withoutGlobalScopes()->count());
    }

    public function test_second_review_creates_no_second_intake_row(): void
    {
        $sub = SupplierProductSubmission::factory()->create(['organization_id' => $this->orgB->id]);
        $this->actingAs($this->userB);

        $this->post("/admin/supplier-submissions/{$sub->id}/approve")->assertRedirect();
        $this->post("/admin/supplier-submissions/{$sub->id}/approve")->assertSessionHas('error');
        $this->post("/admin/supplier-submissions/{$sub->id}/reject", ['review_notes' => 'late'])->assertSessionHas('error');

        $this->assertSame(1, ProductIntakeQueue::withoutGlobalScopes()->count());
        $this->assertSame(SupplierProductSubmission::STATUS_APPROVED, $sub->fresh()->status);

        $rejected = SupplierProductSubmission::factory()->create(['organization_id' => $this->orgB->id]);
        $this->post("/admin/supplier-submissions/{$rejected->id}/reject", ['review_notes' => 'bad'])->assertRedirect();
        $this->post("/admin/supplier-submissions/{$rejected->id}/approve")->assertSessionHas('error');
        $this->assertSame(1, ProductIntakeQueue::withoutGlobalScopes()->count());
        $this->assertSame(SupplierProductSubmission::STATUS_REJECTED, $rejected->fresh()->status);
    }

    public function test_approve_in_org_without_team_is_a_readable_error(): void
    {
        $org = Organization::factory()->create(['status' => 'active']);
        $user = User::factory()->create(['organization_id' => $org->id, 'current_team_id' => null, 'is_active' => true]);
        OnboardingProgress::create([
            'user_id' => $user->id, 'organization_id' => $org->id, 'started_at' => now()->subHour(), 'completed_at' => now(),
            'current_step' => 'completed', 'steps_completed' => ['welcome', 'profile', 'organization', 'team'],
        ]);
        $sub = SupplierProductSubmission::factory()->create(['organization_id' => $org->id]);
        $this->actingAs($user);

        $this->post("/admin/supplier-submissions/{$sub->id}/approve")->assertRedirect()->assertSessionHas('error');
        $this->assertSame(SupplierProductSubmission::STATUS_PENDING_REVIEW, $sub->fresh()->status);
        $this->assertSame(0, ProductIntakeQueue::withoutGlobalScopes()->count());
    }
}
