<?php

namespace App\Jobs\Ebay;

use App\Models\Communication\MarketplaceMessage;
use App\Models\Customer\Customer;
use App\Models\Customer\CustomerAddress;
use App\Models\Fulfillment\Order;
use App\Models\Organization\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Anonymizes personal data of an eBay buyer after a MARKETPLACE_ACCOUNT_DELETION
 * notification. Uses query-builder writes so LogsAudit observers do not copy PII
 * into new audit rows, and scrubs PII already copied into existing audit rows.
 */
class ProcessEbayAccountDeletion implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    protected const DELETED_NAME = 'Deleted eBay user';

    protected const REDACTED = '[redacted]';

    /** Audit metadata keys holding PII, per audited model class. */
    protected const AUDIT_PII_KEYS = [
        Order::class => [
            'buyer_username', 'buyer_name', 'buyer_email', 'buyer_phone',
            'shipping_address_name', 'shipping_address_line1', 'shipping_address_line2',
            'shipping_city', 'shipping_state', 'shipping_postal_code',
        ],
        MarketplaceMessage::class => ['sender_name', 'sender_id', 'subject', 'body'],
        Customer::class => ['name', 'email', 'phone', 'notes', 'marketplace_customer_id'],
        CustomerAddress::class => ['name', 'line1', 'line2', 'city', 'state', 'postal_code'],
    ];

    public function __construct(
        protected string $username,
        protected ?string $userId = null,
        protected ?string $notificationId = null,
    ) {
        $this->onQueue('ebay');
    }

    public function handle(): void
    {
        $alias = 'deleted-user-'.substr(hash('sha256', $this->username), 0, 12);
        // eBay usernames are case-insensitive
        $username = mb_strtolower($this->username);

        $orders = DB::table('orders')
            ->where('marketplace', 'ebay')->whereRaw('LOWER(buyer_username) = ?', [$username])
            ->get(['id', 'organization_id', 'buyer_name', 'buyer_email']);
        $messages = DB::table('marketplace_messages')
            ->where('marketplace', 'ebay')->whereRaw('LOWER(sender_id) = ?', [$username])
            ->get(['id', 'organization_id']);
        $customers = DB::table('customers')
            ->where('marketplace_source', 'ebay')->whereRaw('LOWER(marketplace_customer_id) = ?', [$username])
            ->get(['id', 'organization_id', 'name', 'email']);

        if ($orders->isEmpty() && $messages->isEmpty() && $customers->isEmpty()) {
            return;
        }

        $addresses = $customers->isEmpty() ? collect() : DB::table('customer_addresses')
            ->whereIn('customer_id', $customers->pluck('id'))
            ->get(['id', 'customer_id']);
        $customerOrg = $customers->pluck('organization_id', 'id');

        // Strings that identify the buyer anywhere else (audit descriptions, metadata)
        $needles = collect([$this->username])
            ->merge($orders->pluck('buyer_name'))->merge($orders->pluck('buyer_email'))
            ->merge($customers->pluck('name'))->merge($customers->pluck('email'))
            ->filter(fn ($value) => is_string($value) && mb_strlen(trim($value)) >= 4)
            ->map(fn ($value) => trim($value))
            ->unique(fn ($value) => mb_strtolower($value))
            ->values()
            ->all();
        $orgIds = $orders->pluck('organization_id')->merge($messages->pluck('organization_id'))
            ->merge($customers->pluck('organization_id'))->filter()->unique()->values()->all();

        /** @var array<int, array<string, int>> $perOrg */
        $perOrg = [];
        $bump = function (int $orgId, string $key, int $n = 1) use (&$perOrg) {
            $perOrg[$orgId] ??= ['orders' => 0, 'messages' => 0, 'customers' => 0, 'addresses' => 0, 'audit_rows_scrubbed' => 0];
            $perOrg[$orgId][$key] += $n;
        };

        DB::transaction(function () use ($alias, $orders, $messages, $customers, $addresses, $customerOrg, $bump, $needles, $orgIds) {
            $now = now();

            foreach ($orders as $o) {
                $bump($o->organization_id, 'orders');
            }
            foreach ($messages as $m) {
                $bump($m->organization_id, 'messages');
            }
            foreach ($customers as $c) {
                $bump($c->organization_id, 'customers');
            }
            foreach ($addresses as $a) {
                $bump((int) $customerOrg[$a->customer_id], 'addresses');
            }

            foreach ($orders->pluck('id')->chunk(500) as $ids) {
                DB::table('orders')->whereIn('id', $ids)->update([
                    'buyer_username' => $alias,
                    'buyer_name' => self::DELETED_NAME,
                    'buyer_email' => null,
                    'buyer_phone' => null,
                    'shipping_address_name' => self::DELETED_NAME,
                    'shipping_address_line1' => '',
                    'shipping_address_line2' => null,
                    'shipping_city' => '',
                    'shipping_state' => '',
                    'shipping_postal_code' => '',
                    'order_notes' => null,
                    'internal_notes' => null,
                    'updated_at' => $now,
                ]);
            }
            $this->stripOrderMarketplaceData($orders->pluck('id'));

            foreach ($messages->pluck('id')->chunk(500) as $ids) {
                DB::table('marketplace_messages')->whereIn('id', $ids)->update([
                    'sender_name' => self::DELETED_NAME,
                    'sender_id' => $alias,
                    'subject' => '[deleted]',
                    'body' => '[Deleted at buyer request]',
                    'updated_at' => $now,
                ]);
                // Seller replies quote the buyer and carry their address
                DB::table('marketplace_message_replies')->whereIn('message_id', $ids)->update([
                    'body' => '[Deleted at buyer request]',
                    'updated_at' => $now,
                ]);
            }

            foreach ($customers->pluck('id')->chunk(500) as $ids) {
                DB::table('customers')->whereIn('id', $ids)->update([
                    'name' => self::DELETED_NAME,
                    'email' => null,
                    'phone' => null,
                    'notes' => null,
                    'marketplace_customer_id' => $alias,
                    'updated_at' => $now,
                ]);
            }

            foreach ($addresses->pluck('id')->chunk(500) as $ids) {
                DB::table('customer_addresses')->whereIn('id', $ids)->update([
                    'name' => null,
                    'line1' => null,
                    'line2' => null,
                    'city' => null,
                    'state' => null,
                    'postal_code' => null,
                    'updated_at' => $now,
                ]);
            }

            $targets = [
                Order::class => $orders->pluck('id'),
                MarketplaceMessage::class => $messages->pluck('id'),
                Customer::class => $customers->pluck('id'),
                CustomerAddress::class => $addresses->pluck('id'),
            ];
            foreach ($targets as $class => $ids) {
                foreach ($ids->chunk(500) as $chunk) {
                    $this->scrubAuditRows($class, $chunk->map(fn ($id) => (string) $id)->all(), $bump);
                }
            }

            $this->scrubAuditMentions($orgIds, $needles, $bump);
        });

        foreach ($perOrg as $orgId => $counts) {
            $organization = Organization::find($orgId);
            if (! $organization) {
                continue;
            }

            withAuditActor(null, function () use ($counts) {
                audit_event(
                    'ebay.account_deletion.processed',
                    'Anonymized eBay buyer data on account deletion request',
                    null,
                    $counts + ['notification_id' => $this->notificationId],
                    'warning',
                    'customer',
                );
            }, [
                'source' => 'webhook',
                'webhook_topic' => 'ebay.marketplace_account_deletion',
            ], $organization);
        }
    }

    protected function stripOrderMarketplaceData($orderIds): void
    {
        foreach ($orderIds->chunk(200) as $ids) {
            $rows = DB::table('orders')->whereIn('id', $ids)->whereNotNull('marketplace_data')
                ->get(['id', 'marketplace_data']);

            foreach ($rows as $row) {
                $data = json_decode($row->marketplace_data, true);
                if (! is_array($data)) {
                    continue;
                }
                unset($data['buyer'], $data['fulfillmentStartInstructions']);

                DB::table('orders')->where('id', $row->id)->update([
                    'marketplace_data' => json_encode($data),
                ]);
            }
        }
    }

    /**
     * Replace PII values copied into audit metadata (attributes / changes), plus the
     * PII-derived entity label and description.
     */
    protected function scrubAuditRows(string $class, array $ids, callable $bump): void
    {
        $piiKeys = self::AUDIT_PII_KEYS[$class];
        $base = class_basename($class);

        $rows = DB::table('user_activity_logs')
            ->where('model_type', $class)
            ->whereIn('model_id', $ids)
            ->get(['id', 'organization_id', 'model_id', 'metadata']);

        foreach ($rows as $row) {
            $meta = json_decode($row->metadata ?? 'null', true);
            $meta = is_array($meta) ? $meta : [];

            foreach (['attributes', 'changes'] as $section) {
                if (! isset($meta[$section]) || ! is_array($meta[$section])) {
                    continue;
                }
                foreach ($piiKeys as $key) {
                    if (array_key_exists($key, $meta[$section])) {
                        $meta[$section][$key] = self::REDACTED;
                    }
                }
            }

            if (isset($meta['entity_label'])) {
                $meta['entity_label'] = $base.' #'.$row->model_id;
            }

            DB::table('user_activity_logs')->where('id', $row->id)->update([
                'metadata' => json_encode($meta),
                'description' => $base.' #'.$row->model_id.' (redacted)',
            ]);

            if ($row->organization_id) {
                $bump((int) $row->organization_id, 'audit_rows_scrubbed');
            }
        }
    }

    /**
     * Audit rows of other models (e.g. order.shipped, shipment or message events) can
     * name the buyer in their description or metadata; replace every mention.
     */
    protected function scrubAuditMentions(array $orgIds, array $needles, callable $bump): void
    {
        if ($orgIds === [] || $needles === []) {
            return;
        }

        $rows = DB::table('user_activity_logs')
            ->whereIn('organization_id', $orgIds)
            ->where(function ($query) use ($needles) {
                foreach ($needles as $needle) {
                    $like = '%'.addcslashes($needle, '%_\\').'%';
                    $query->orWhereRaw('description ILIKE ?', [$like])
                        ->orWhereRaw('metadata::text ILIKE ?', [$like]);
                }
            })
            ->get(['id', 'organization_id', 'description', 'metadata']);

        $redact = fn ($value) => is_string($value) ? str_ireplace($needles, self::REDACTED, $value) : $value;

        foreach ($rows as $row) {
            $meta = json_decode($row->metadata ?? 'null', true);
            if (is_array($meta)) {
                array_walk_recursive($meta, function (&$value) use ($redact) {
                    $value = $redact($value);
                });
            }

            DB::table('user_activity_logs')->where('id', $row->id)->update([
                'description' => $redact($row->description),
                'metadata' => is_array($meta) ? json_encode($meta) : $row->metadata,
            ]);

            if ($row->organization_id) {
                $bump((int) $row->organization_id, 'audit_rows_scrubbed');
            }
        }
    }

    public function tags(): array
    {
        return ['ebay-notification', 'topic:MARKETPLACE_ACCOUNT_DELETION'];
    }
}
