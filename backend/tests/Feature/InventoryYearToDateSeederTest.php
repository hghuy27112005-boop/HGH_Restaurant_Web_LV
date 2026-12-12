<?php
namespace Tests\Feature;

use App\Models\{Dish, DishRecipeMeasurement, DishType, Ingredient, IngredientStock, IngredientStockTransaction, Order, RestaurantTable, TableType, User};
use App\Services\InventoryLedgerService;
use Database\Seeders\InventoryShowcaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Date};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InventoryYearToDateSeederTest extends TestCase
{
    use RefreshDatabase;

    public static function cutoffs(): array
    {
        return [['2026-12-09 18:00:00'], ['2026-01-01 18:00:00'], ['2026-03-01 00:05:00']];
    }

    #[DataProvider('cutoffs')]
    public function test_every_elapsed_month_has_priced_flows_without_future_stock_events(string $cutoff): void
    {
        $this->travelTo(\Carbon\Carbon::parse($cutoff, config('app.timezone')));
        $anchor = now()->copy();
        $admin = User::factory()->create(['role'=>'admin']);
        User::factory()->create(['role'=>'kitchen']);
        User::factory()->create(['role'=>'staff','username'=>'DemoCourier']);
        User::factory()->create(['role'=>'user','username'=>'DemoCustomer05']);
        $tableType = TableType::create(['table_type_name'=>'Seed table','capacity'=>5]);
        foreach ([1,2,3] as $number) RestaurantTable::create(['table_number'=>$number,'table_type_id'=>$tableType->table_type_id,'is_active'=>true]);
        $ingredients = collect();
        foreach (['g','ml','g'] as $index=>$unit) {
            $ingredient = Ingredient::create(['ingredient_key'=>'year-'.$index,'ingredient_name'=>'Ingredient '.$index,'ingredient_name_vi'=>'Nguyên liệu '.$index,'approval_status'=>'approved','quantity_unit'=>$unit,'purchase_unit'=>$unit==='ml'?'l':'kg','purchase_to_stock_factor'=>1000,'cost_per_unit'=>10]);
            $ingredients->push($ingredient);
            Date::withTestNow($anchor->copy()->startOfYear()->subDay(), fn () => app(InventoryLedgerService::class)->receivePurchase($ingredient->ingredient_id, 1, $ingredient->purchase_unit, 10000, $admin->user_id, expiryDate: $anchor->copy()->startOfYear()->addMonths(6)->toDateString()));
        }
        $type = DishType::create(['type_name'=>'Fixed seed dishes','supports_tiered_portions'=>false]);
        foreach ([1,2] as $index) {
            $dish = Dish::create(['dish_name'=>'Món '.$index,'dish_name_en'=>'Dish '.$index,'type_id'=>$type->type_id,'price'=>1000,'image_url'=>'00.jpg','is_active'=>true]);
            foreach ($ingredients->take(2) as $ingredient) DishRecipeMeasurement::create(['dish_id'=>$dish->dish_id,'ingredient_id'=>$ingredient->ingredient_id,'quantity_unit'=>$ingredient->quantity_unit,'quantity_standard'=>100,'is_variable'=>false]);
        }
        $this->seed(InventoryShowcaseSeeder::class);
        $this->assertSame($cutoff, now()->format('Y-m-d H:i:s'));
        $year = $anchor->copy()->startOfYear();
        foreach (['receipt','issue','consumption'] as $type) {
            $months = IngredientStockTransaction::where('transaction_type',$type)->where('created_at','>=',$year)->selectRaw("EXTRACT(MONTH FROM created_at)::int AS month")->distinct()->orderBy('month')->pluck('month')->all();
            $this->assertSame(range(1,$anchor->month),$months,$type.' must cover every elapsed month');
        }
        $this->assertSame(0,IngredientStockTransaction::where('created_at','>',$anchor)->count());
        $this->assertSame(0,IngredientStockTransaction::where('transaction_type','!=','inventory_reconciliation')->whereNull('cost_per_stock_unit')->count());
        $this->assertSame(0,DB::table('ingredient_reservation_allocations')->whereNull('held_available_before')->count());
        $this->assertSame(0,DB::table('ingredient_reservation_allocations')->where('status','released')->whereNull('released_available_after')->count());
        $this->assertSame(0,DB::table('ingredient_stock_reservations')->where('status','active')->where('created_at','<',$anchor->copy()->startOfDay())->count());
        foreach ($ingredients as $ingredient) {
            $months = IngredientStockTransaction::whereHas('stock',fn($q)=>$q->where('ingredient_id',$ingredient->ingredient_id))->where('transaction_type','receipt')->where('created_at','>=',$year)->selectRaw("EXTRACT(MONTH FROM created_at)::int AS month")->distinct()->orderBy('month')->pluck('month')->all();
            $this->assertSame(range(1,$anchor->month),$months);
        }
        $this->actingAs($admin);
        foreach ($this->getJson('/api/admin/stocks/reports?calendar=1')->assertOk()->json('data') as $row) {
            $this->assertTrue($row['reconciled']);
            $this->assertNotNull($row['closing_value']);
        }
        $before = [Order::count(), IngredientStockTransaction::count()];
        $this->seed(InventoryShowcaseSeeder::class);
        $this->assertSame($before,[Order::count(),IngredientStockTransaction::count()]);
    }
}
