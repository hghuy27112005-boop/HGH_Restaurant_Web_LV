<?php
namespace Tests\Feature;

use App\Models\{Ingredient,User};
use App\Services\{DishRecipeBudget,GeminiChatbotService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DishRecipeBudgetTest extends TestCase
{
    use RefreshDatabase;

    private function ingredient(string $name, $cost, string $category = 'protein'): Ingredient
    {
        return Ingredient::create(['ingredient_key'=>$name,'ingredient_name'=>$name,'ingredient_name_vi'=>$name,
            'quantity_unit'=>'g','cost_per_unit'=>$cost,'quantity_category'=>$category,'approval_status'=>'approved','preparation_basis'=>'input_weight']);
    }
    private function pricing(): array
    {
        return ['price_group'=>'small','prices'=>['low'=>12000,'standard'=>15000,'high'=>20000],
            'minimum_gross_margin_percent'=>10,'tax_percent_included'=>0,'fixed_cost_per_serving'=>1000];
    }
    private function row(Ingredient $i, array $quantities): array
    {
        return ['ingredient_id'=>$i->ingredient_id,'quantity_category'=>$i->quantity_category,'quantities'=>['unit'=>'g',...$quantities]];
    }
    public function test_backend_checks_all_tiers_without_reducing_suggestions_and_passes_prices_to_ai(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        $i = $this->ingredient('Beef',200);
        $quantities = ['low'=>100,'standard'=>150,'high'=>200];
        $pricing = $this->pricing();
        $this->mock(GeminiChatbotService::class, function ($mock) use ($i,$pricing,$quantities) {
            $mock->shouldReceive('generateRecipeDraftWithQuantities')->once()->withArgs(fn ($name,$rows,$targets,$language,$prices) => $prices === $pricing && $targets[0]['cost_per_unit'] === '200.0000')->andReturn([
                'recipe_instructions'=>'Cook the beef.','quantity_suggestions'=>[['ingredient_id'=>$i->ingredient_id,'unit'=>'g',...$quantities]]]);
        });
        $response = $this->postJson('/api/admin/dishes/preview-tiered-recipe',['dish_name'=>'Beef soup','language'=>'en',
            'ingredients'=>[['ingredient_id'=>$i->ingredient_id,'name'=>'Beef','quantity_category'=>'protein']], 'pricing'=>$pricing])->assertOk();
        $response->assertJsonPath('budget_error','Ingredient quantities exceed the budget for these portion sizes: Small, Medium, Large');
        $response->assertJsonPath('quantity_suggestions.'.$i->ingredient_id.'.low',100);
        foreach (['low'=>'10200.00','standard'=>'17500.00','high'=>'23000.00'] as $tier=>$over) {
            $response->assertJsonPath('budget_report.tiers.'.$tier.'.status','exceeded')->assertJsonPath('budget_report.tiers.'.$tier.'.over_budget',$over);
        }
        $this->postJson('/api/admin/dishes/recipe-budget',['ingredients'=>[$this->row($i,['low'=>10,'standard'=>20,'high'=>30])],'pricing'=>$pricing])
            ->assertOk()->assertJsonPath('tiers.low.status','within')->assertJsonPath('tiers.standard.status','within')->assertJsonPath('tiers.high.status','within');
        $forged = $this->row($i,['low'=>10,'standard'=>20,'high'=>200]);
        $onlyHigh = app(DishRecipeBudget::class)->evaluate([$forged],$pricing);
        $this->assertSame('Định lượng nguyên liệu đang vượt ngân sách ở các mức giá: Lớn',app(DishRecipeBudget::class)->exceededMessage($onlyHigh,'vi'));
        $forged['cost_per_unit'] = 0; // A client cannot replace the catalog cost.
        $this->postJson('/api/admin/dishes/recipe-budget',['ingredients'=>[$forged],'pricing'=>$pricing])->assertOk()
            ->assertJsonPath('tiers.low.status','within')->assertJsonPath('tiers.standard.status','within')->assertJsonPath('tiers.high.status','exceeded');
    }
    public function test_missing_costs_and_quantities_are_unknown_and_fixed_cost_is_not_double_counted(): void
    {
        $service = app(DishRecipeBudget::class);
        $fixed = $this->ingredient('Fixed',100,'fixed');
        $variable = $this->ingredient('Variable',20);
        $rows = [$this->row($fixed,['low'=>20,'standard'=>20,'high'=>20]),$this->row($variable,['low'=>10,'standard'=>20,'high'=>30])];
        $report = $service->evaluate($rows,$this->pricing());
        $this->assertSame('2200.00',$report['tiers']['low']['evaluated_cost']);
        $variable->update(['cost_per_unit'=>null]);
        $report = $service->evaluate($rows,$this->pricing());
        $this->assertSame('incomplete',$report['tiers']['high']['status']);
        $this->assertNull($report['tiers']['low']['ingredient_cost']);
        $variable->update(['cost_per_unit'=>20,'preparation_basis'=>'edible_weight','yield_percent'=>50]);
        $report = $service->evaluate($rows,$this->pricing());
        $this->assertSame('2400.00',$report['tiers']['low']['evaluated_cost']);
        unset($rows[1]['quantities']['high']);
        $report = $service->evaluate($rows,$this->pricing());
        $this->assertSame('within',$report['tiers']['low']['status']);
        $this->assertSame('incomplete',$report['tiers']['high']['status']);
    }
}
