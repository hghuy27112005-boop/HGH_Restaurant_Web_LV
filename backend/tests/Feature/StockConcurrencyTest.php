<?php

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Services\InventoryLedgerService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class StockConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_parallel_receipts_get_distinct_daily_lot_codes(): void
    {
        $ingredient = Ingredient::create(['ingredient_key' => 'parallel-import', 'ingredient_name' => 'Rice', 'ingredient_name_vi' => 'Gạo', 'stock_kind' => 'solid', 'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => 1000, 'preparation_basis' => 'input_weight']);
        $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default'=>'pgsql','database.connections.pgsql.database'=>'hgh_restaurant_test']);
Illuminate\Support\Facades\DB::purge('pgsql');
app(App\Services\InventoryLedgerService::class)->receivePurchase((int)$argv[1], '1', 'kg', '100000', null, expiryDate: today()->addDays(10)->toDateString());
PHP;
        $workers = [new Process([PHP_BINARY, '-r', $code, (string) $ingredient->ingredient_id], base_path()), new Process([PHP_BINARY, '-r', $code, (string) $ingredient->ingredient_id], base_path())];
        foreach ($workers as $worker) $worker->start();
        foreach ($workers as $worker) {
            $worker->wait();
            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
        }
        $this->assertSame(['LN-'.now()->format('Ymd').'-0001', 'LN-'.now()->format('Ymd').'-0002'], \App\Models\IngredientStockLot::orderBy('batch_code')->pluck('batch_code')->all());
        $this->assertSame('2000.000', IngredientStock::first()->quantity_left);
    }

    public function test_two_processes_cannot_issue_more_than_the_same_lot_contains(): void
    {
        $ingredient = Ingredient::create(['ingredient_key' => 'concurrent-rice', 'ingredient_name' => 'Rice', 'ingredient_name_vi' => 'Gạo', 'stock_kind' => 'solid', 'quantity_unit' => 'g', 'approval_status' => 'approved', 'purchase_unit' => 'kg', 'purchase_to_stock_factor' => 1000, 'preparation_basis' => 'input_weight']);
        app(InventoryLedgerService::class)->receivePurchase($ingredient->ingredient_id, '1', 'kg', '100000', null, expiryDate: today()->addDays(10)->toDateString());
        $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default'=>'pgsql','database.connections.pgsql.database'=>'hgh_restaurant_test']);
Illuminate\Support\Facades\DB::purge('pgsql');
try {
    app(App\Services\InventoryLedgerService::class)->issue((int)$argv[1], '700', 'g', 'internal_use', null);
    echo 'STOCK_OK';
} catch (App\Exceptions\StockUnavailableException $e) { echo 'STOCK_SHORTAGE'; }
PHP;
        $workers = [new Process([PHP_BINARY, '-r', $code, (string) $ingredient->ingredient_id], base_path()), new Process([PHP_BINARY, '-r', $code, (string) $ingredient->ingredient_id], base_path())];
        foreach ($workers as $worker) {
            $worker->start();
        }
        $outputs = [];
        foreach ($workers as $worker) {
            $worker->wait();
            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
            $outputs[] = $worker->getOutput();
        }
        $this->assertSame(1, count(array_filter($outputs, fn ($s) => str_contains($s, 'STOCK_OK'))));
        $this->assertSame(1, count(array_filter($outputs, fn ($s) => str_contains($s, 'STOCK_SHORTAGE'))));
        $this->assertSame('300.000', IngredientStock::first()->quantity_left);
    }
}
