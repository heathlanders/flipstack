<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Units actually taken out of Product.available_quantity for this line.
     * NULL = unknown/legacy (treat as the full line quantity). A value lower
     * than quantity means the line was oversold at reservation time.
     */
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('reserved_quantity')->nullable()->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('reserved_quantity');
        });
    }
};
