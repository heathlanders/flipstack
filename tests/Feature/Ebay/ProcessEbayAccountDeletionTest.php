<?php

namespace Tests\Feature\Ebay;

use App\Jobs\Ebay\ProcessEbayAccountDeletion;
use App\Models\Communication\MarketplaceMessage;
use App\Models\Customer\Customer;
use App\Models\Customer\CustomerAddress;
use App\Models\Fulfillment\Order;
use App\Models\Organization\Organization;
use App\Models\Organization\Team;
use App\Models\User\UserActivityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AssertsAudits;
use Tests\TestCase;

class ProcessEbayAccountDeletionTest extends TestCase
{
    use AssertsAudits, RefreshDatabase;

    protected function makeOrder(Organization $org, string $buyer, string $number): Order
    {
        $team = Team::factory()->create(['organization_id' => $org->id]);

        return Order::create([
            'organization_id' => $org->id,
            'team_id' => $team->id,
            'marketplace' => 'ebay',
            'marketplace_order_id' => $number,
            'buyer_username' => $buyer,
            'buyer_name' => 'Jane Buyer',
            'buyer_email' => 'jane@example.com',
            'buyer_phone' => '555-0100',
            'shipping_address_name' => 'Jane Buyer',
            'shipping_address_line1' => '1 Secret Street',
            'shipping_address_line2' => 'Apt 2',
            'shipping_city' => 'Springfield',
            'shipping_state' => 'IL',
            'shipping_postal_code' => '62701',
            'shipping_country' => 'US',
            'subtotal' => 40,
            'total_amount' => 50,
            'items_count' => 2,
            'marketplace_data' => [
                'orderId' => $number,
                'buyer' => ['username' => $buyer],
                'fulfillmentStartInstructions' => [['shipTo' => ['fullName' => 'Jane Buyer']]],
                'pricingSummary' => ['total' => '50.00'],
            ],
        ]);
    }

    public function test_anonymizes_matching_buyer_data_only(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();

        $orderA = $this->makeOrder($orgA, 'buyer_x', 'EB-A');
        $orderB = $this->makeOrder($orgB, 'buyer_y', 'EB-B');
        $orderA->update(['buyer_email' => 'changed@example.com']);

        $message = MarketplaceMessage::create([
            'organization_id' => $orgA->id,
            'marketplace' => 'ebay',
            'direction' => 'inbound',
            'subject' => 'Where is my item',
            'body' => 'Please ship to 1 Secret Street',
            'sender_name' => 'Jane Buyer',
            'sender_id' => 'buyer_x',
        ]);

        $customer = Customer::create([
            'organization_id' => $orgA->id,
            'name' => 'Jane Buyer',
            'email' => 'jane@example.com',
            'phone' => '555-0100',
            'marketplace_source' => 'ebay',
            'marketplace_customer_id' => 'buyer_x',
            'notes' => 'Lives on Secret Street',
        ]);
        $address = CustomerAddress::create([
            'customer_id' => $customer->id,
            'name' => 'Jane Buyer',
            'line1' => '1 Secret Street',
            'city' => 'Springfield',
            'state' => 'IL',
            'postal_code' => '62701',
        ]);

        $this->assertGreaterThan(0, UserActivityLog::where('metadata', 'like', '%buyer_x%')->count());
        $auditBefore = UserActivityLog::count();

        (new ProcessEbayAccountDeletion('buyer_x', 'uid', 'nid-9'))->handle();

        $order = DB::table('orders')->where('id', $orderA->id)->first();
        $this->assertSame('Deleted eBay user', $order->buyer_name);
        $this->assertStringStartsWith('deleted-user-', $order->buyer_username);
        $this->assertNull($order->buyer_email);
        $this->assertNull($order->buyer_phone);
        $this->assertSame('', $order->shipping_address_line1);
        $this->assertNull($order->shipping_address_line2);
        $this->assertSame('US', $order->shipping_country);
        $this->assertEquals(50, $order->total_amount);
        $this->assertSame(2, $order->items_count);
        $data = json_decode($order->marketplace_data, true);
        $this->assertArrayNotHasKey('buyer', $data);
        $this->assertArrayNotHasKey('fulfillmentStartInstructions', $data);
        $this->assertSame('50.00', $data['pricingSummary']['total']);
        $this->assertSame('EB-A', $data['orderId']);

        $msg = DB::table('marketplace_messages')->where('id', $message->id)->first();
        $this->assertSame('Deleted eBay user', $msg->sender_name);
        $this->assertStringStartsWith('deleted-user-', $msg->sender_id);
        $this->assertSame('[deleted]', $msg->subject);
        $this->assertSame('[Deleted at buyer request]', $msg->body);

        $cust = DB::table('customers')->where('id', $customer->id)->first();
        $this->assertSame('Deleted eBay user', $cust->name);
        $this->assertNull($cust->email);
        $this->assertNull($cust->phone);
        $this->assertNull($cust->notes);
        $this->assertStringStartsWith('deleted-user-', $cust->marketplace_customer_id);

        $addr = DB::table('customer_addresses')->where('id', $address->id)->first();
        $this->assertNull($addr->line1);
        $this->assertNull($addr->postal_code);
        $this->assertNull($addr->name);

        $untouched = DB::table('orders')->where('id', $orderB->id)->first();
        $this->assertSame('buyer_y', $untouched->buyer_username);
        $this->assertSame('jane@example.com', $untouched->buyer_email);
        $this->assertArrayHasKey('buyer', json_decode($untouched->marketplace_data, true));

        // Audit copies scrubbed, nothing leaks the username or PII.
        foreach (['buyer_x', 'Jane Buyer', 'jane@example.com', 'changed@example.com', 'Secret Street'] as $needle) {
            $this->assertSame(
                0,
                DB::table('user_activity_logs')
                    ->where('organization_id', $orgA->id)
                    ->whereRaw('metadata::text ilike ?', ['%'.$needle.'%'])
                    ->count(),
                "audit metadata still contains [{$needle}]"
            );
            $this->assertSame(
                0,
                DB::table('user_activity_logs')->whereRaw('description ilike ?', ['%'.$needle.'%'])->count(),
                "audit description still contains [{$needle}]"
            );
        }
        // Org B audit untouched.
        $this->assertGreaterThan(
            0,
            DB::table('user_activity_logs')->where('organization_id', $orgB->id)
                ->whereRaw('metadata::text ilike ?', ['%buyer_y%'])->count()
        );

        $row = $this->assertAudited('ebay.account_deletion.processed', null, [
            'orders' => 1,
            'messages' => 1,
            'customers' => 1,
            'addresses' => 1,
            'notification_id' => 'nid-9',
            'source' => 'webhook',
            'webhook_topic' => 'ebay.marketplace_account_deletion',
        ]);
        $this->assertSame($orgA->id, $row->organization_id);
        $this->assertSame('warning', $row->severity);
        $this->assertGreaterThan(0, $row->metadata['audit_rows_scrubbed']);
        $this->assertSame(1, UserActivityLog::where('action', 'ebay.account_deletion.processed')->count());
        $this->assertSame($auditBefore + 1, UserActivityLog::count());
    }

    public function test_no_match_changes_nothing_and_writes_no_audit(): void
    {
        $org = Organization::factory()->create();
        $order = $this->makeOrder($org, 'buyer_y', 'EB-B');
        $auditBefore = UserActivityLog::count();

        (new ProcessEbayAccountDeletion('nobody_here'))->handle();

        $this->assertSame('jane@example.com', DB::table('orders')->where('id', $order->id)->value('buyer_email'));
        $this->assertSame($auditBefore, UserActivityLog::count());
        $this->assertNotAudited('ebay.account_deletion.processed');
    }

    public function test_username_match_ignores_case_and_scrubs_notes_replies_and_audit_mentions(): void
    {
        $org = Organization::factory()->create();
        $otherOrg = Organization::factory()->create();
        $order = $this->makeOrder($org, 'JaneB_88', 'EB-C');
        DB::table('orders')->where('id', $order->id)->update([
            'order_notes' => 'Leave at 1 Secret Street',
            'internal_notes' => 'Jane Buyer called twice',
        ]);

        $message = MarketplaceMessage::create([
            'organization_id' => $org->id,
            'marketplace' => 'ebay',
            'direction' => 'inbound',
            'subject' => 'Address change',
            'body' => 'New address please',
            'sender_name' => 'Jane Buyer',
            'sender_id' => 'janeb_88',
        ]);
        DB::table('marketplace_message_replies')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'message_id' => $message->id,
            'body' => 'Hi Jane Buyer, we will ship to 1 Secret Street',
            'status' => 'sent',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Audit rows of other models that name the buyer
        foreach ([$org, $otherOrg] as $owner) {
            DB::table('user_activity_logs')->insert([
                'organization_id' => $owner->id,
                'action' => 'order.shipped',
                'description' => 'Order EB-C for Jane Buyer (JANEB_88) shipped',
                'metadata' => json_encode(['buyer' => ['email' => 'jane@example.com'], 'tracking' => '1Z999']),
                'severity' => 'info',
                'category' => 'fulfillment',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        (new ProcessEbayAccountDeletion('janeb_88'))->handle();

        $row = DB::table('orders')->where('id', $order->id)->first();
        $this->assertStringStartsWith('deleted-user-', $row->buyer_username);
        $this->assertNull($row->order_notes);
        $this->assertNull($row->internal_notes);
        $this->assertSame('[Deleted at buyer request]', DB::table('marketplace_message_replies')->where('message_id', $message->id)->value('body'));

        $scrubbed = DB::table('user_activity_logs')->where('organization_id', $org->id)->where('action', 'order.shipped')->first();
        $this->assertStringNotContainsStringIgnoringCase('jane buyer', $scrubbed->description);
        $this->assertStringNotContainsStringIgnoringCase('janeb_88', $scrubbed->description);
        $this->assertStringNotContainsString('jane@example.com', $scrubbed->metadata);
        $this->assertStringContainsString('1Z999', $scrubbed->metadata);

        $untouched = DB::table('user_activity_logs')->where('organization_id', $otherOrg->id)->where('action', 'order.shipped')->first();
        $this->assertStringContainsString('Jane Buyer', $untouched->description);
    }
}
