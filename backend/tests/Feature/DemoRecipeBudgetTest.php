<?php
namespace Tests\Feature;
use App\Models\{Dish,User};
use App\Services\DishRecipeBudget;
use Database\Seeders\{BilingualRecipeIngredientSeeder,TieredDishPricingSeeder,DemoMenuReadySeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
class DemoRecipeBudgetTest extends TestCase
{
 use RefreshDatabase;
 public function test_all_seeded_dishes_fit_all_three_budgets(): void
 {
  DB::table('users')->insert(['user_id'=>1001,'username'=>'seed-admin','email'=>'seed-admin@example.test','role'=>'admin']);
  foreach(range(1,8) as $id) DB::table('dish_types')->insert(['type_id'=>$id,'type_name'=>'Type '.$id,'supports_tiered_portions'=>$id!==8]);
  DB::table('dishes')->insert(require database_path('seeders/DishCatalog.php'));
  $this->seed([BilingualRecipeIngredientSeeder::class,TieredDishPricingSeeder::class,DemoMenuReadySeeder::class]);
  $errors=[];
  foreach(Dish::all() as $dish) {
   $snapshot=\App\Models\DishRecipeVersion::where('dish_id',$dish->dish_id)->latest('version')->first()->snapshot;
   $report=app(DishRecipeBudget::class)->evaluate($snapshot['ingredients'],$snapshot['price_profile'] ?? []);
   $this->assertCount(3,$report['tiers']);
   foreach($report['tiers'] as $tier=>$row) if($row['status']!=='within') $errors[]=$dish->dish_id.' '.$dish->dish_name.' '.$tier.' cost='.$row['evaluated_cost'].' budget='.$row['budget'];
  }
  $this->assertDatabaseCount('dishes',30);
  $this->assertSame([],$errors,implode("\n",$errors));
 }
}
