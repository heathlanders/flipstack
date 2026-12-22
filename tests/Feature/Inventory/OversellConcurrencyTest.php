<?php

namespace Tests\Feature\Inventory;

use App\Models\Catalog\Product;
use App\Models\Organization\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OversellConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_reservation_beyond_stock_is_floored_at_zero_and_reports_shortfall(): void
    {
        $product = Product::factory()->create(['organization_id' => Organization::factory()->create()->id]);
        $product->forceFill(['available_quantity' => 1])->saveQuietly();

        $this->assertSame(1, $product->decrementAvailableQuantity(1));
        $this->assertSame(0, $product->decrementAvailableQuantity(1));
        $this->assertSame(0, (int) $product->fresh()->available_quantity);
    }

    public function test_decrement_uses_row_lock(): void
    {
        $product = Product::factory()->create(['organization_id' => Organization::factory()->create()->id]);
        $product->forceFill(['available_quantity' => 3])->saveQuietly();

        DB::enableQueryLog();
        $product->decrementAvailableQuantity(1);
        $sql = collect(DB::getQueryLog())->pluck('query')->implode(' | ');
        DB::disableQueryLog();

        $this->assertStringContainsStringIgnoringCase('for update', $sql);
    }

    /**
     * Two real OS processes, each with its own DB connection, race for the last unit.
     * Data must be committed (not inside the RefreshDatabase transaction), so this
     * test commits its own rows and cleans up after itself.
     */
    public function test_two_concurrent_processes_cannot_both_take_the_last_unit(): void
    {
        // RefreshDatabase wraps the test in a transaction; commit it so children can see the rows.
        while (DB::transactionLevel() > 0) {
            DB::commit();
        }

        $org = Organization::factory()->create();
        $product = Product::factory()->create(['organization_id' => $org->id]);
        $product->forceFill(['available_quantity' => 1])->saveQuietly();

        $startAt = microtime(true) + 3.0;
        $code = 'require "vendor/autoload.php"; $app = require "bootstrap/app.php";'
            .'$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();'
            .'while (microtime(true) < (float) $argv[2]) { usleep(1000); }'
            .'$p = App\Models\Catalog\Product::withoutGlobalScopes()->find($argv[1]);'
            .'echo $p->decrementAvailableQuantity(1);';

        $procs = [];
        $pipes = [];
        for ($i = 0; $i < 2; $i++) {
            $cmd = [PHP_BINARY, '-r', $code, '--', (string) $product->id, (string) $startAt];
            $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], base_path(), array_merge(getenv(), [
                'APP_ENV' => 'testing',
                'DB_DATABASE' => DB::connection()->getDatabaseName(),
            ]));
        }

        $taken = [];
        $final = null;
        try {
            foreach ($procs as $i => $proc) {
                $out = stream_get_contents($pipes[$i][1]);
                $err = stream_get_contents($pipes[$i][2]);
                proc_close($proc);
                $this->assertMatchesRegularExpression('/^[01]$/', trim($out), "child {$i} failed: {$err}{$out}");
                $taken[] = (int) $out;
            }

            $final = (int) DB::table('products')->where('id', $product->id)->value('available_quantity');
        } finally {
            // Remove the rows we committed so other tests are not polluted.
            DB::table('products')->where('id', $product->id)->delete();
            DB::table('categories')->where('id', $product->category_id)->delete();
            DB::table('organizations')->where('id', $org->id)->delete();
        }

        sort($taken);
        $this->assertSame([0, 1], $taken, 'exactly one reservation may win the last unit');
        $this->assertSame(0, $final);
    }
}
