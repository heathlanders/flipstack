<?php

namespace App\Services\Fulfillment\Concerns;

use App\Jobs\Inventory\PushInventoryToMarketplaces;
use App\Models\Catalog\Product;
use App\Models\Fulfillment\Order;
use Exception;
use Illuminate\Support\Facades\Log;

/**
 * Shared stock reservation for marketplace order imports (eBay, Shopify, Amazon).
 * Records order_items.reserved_quantity, flags oversold orders and audits the result.
 */
trait ReservesOrderInventory
{
    /**
     * Audit metadata source value, e.g. ebay_sync, shopify_sync, amazon_sync.
     */
    abstract protected function reservationSource(): string;

    public function reserveInventoryForOrder(Order $order): void
    {
        $order->load('items');

        $affectedProductIds = [];
        $oversold = [];

        foreach ($order->items as $item) {
            if (! $item->product_id || ! $item->quantity) {
                continue;
            }

            try {
                $product = Product::find($item->product_id);

                if (! $product) {
                    Log::warning('Cannot reserve inventory: product not found', [
                        'order_id' => $order->id,
                        'product_id' => $item->product_id,
                    ]);

                    continue;
                }

                $requested = (int) $item->quantity;
                $reserved = $product->decrementAvailableQuantity($requested);
                $item->update(['reserved_quantity' => $reserved]);

                $affectedProductIds[] = $product->id;

                if ($reserved < $requested) {
                    $shortfall = $requested - $reserved;
                    $oversold[] = $item->sku ?: $item->id;

                    audit_event(
                        'order.inventory.oversold',
                        "Order {$order->marketplace_order_id}: only {$reserved} of {$requested} reserved for {$product->sku}",
                        $order,
                        ['product_id' => $product->id, 'sku' => $product->sku, 'requested' => $requested, 'reserved' => $reserved, 'shortfall' => $shortfall, 'source' => $this->reservationSource()],
                        'warning',
                        'inventory',
                        null,
                        $order->organization,
                    );
                }
            } catch (Exception $e) {
                Log::error('Failed to reserve inventory for order item', [
                    'order_id' => $order->id,
                    'order_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'error' => $e->getMessage(),
                ]);
                // Never fail the order import due to reservation error
            }
        }

        if ($oversold) {
            // Flag the order so staff see it needs sourcing/cancelling instead of it silently shipping short.
            $order->update([
                'internal_notes' => trim(($order->internal_notes ?? '')."\n[OVERSOLD] Insufficient stock to reserve: ".implode(', ', $oversold)),
            ]);
        }

        if ($affectedProductIds) {
            audit_event(
                'order.inventory.reserved',
                "Inventory reserved for order {$order->marketplace_order_id}",
                $order,
                ['product_ids' => array_values(array_unique($affectedProductIds)), 'oversold_lines' => count($oversold), 'source' => $this->reservationSource()],
                'info',
                'inventory',
                null,
                $order->organization,
            );
        }

        foreach (array_unique($affectedProductIds) as $productId) {
            PushInventoryToMarketplaces::dispatch($productId);
        }
    }
}
