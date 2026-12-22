<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_marketplace_order_id_unique');
        DB::statement('DROP INDEX IF EXISTS orders_marketplace_order_id_unique');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS orders_org_marketplace_order_id_unique ON orders (organization_id, marketplace, marketplace_order_id)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS orders_org_marketplace_order_id_unique');
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_marketplace_order_id_unique UNIQUE (marketplace_order_id)');
    }
};
