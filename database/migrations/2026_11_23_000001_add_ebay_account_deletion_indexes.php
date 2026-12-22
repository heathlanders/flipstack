<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Account-deletion lookups match eBay usernames across all organizations.
        Schema::table('orders', function (Blueprint $table) {
            $table->index('buyer_username', 'idx_orders_buyer_username');
        });

        Schema::table('marketplace_messages', function (Blueprint $table) {
            $table->index('sender_id', 'idx_marketplace_messages_sender_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('idx_orders_buyer_username');
        });

        Schema::table('marketplace_messages', function (Blueprint $table) {
            $table->dropIndex('idx_marketplace_messages_sender_id');
        });
    }
};
