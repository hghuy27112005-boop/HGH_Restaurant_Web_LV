<?php

namespace Tests\Feature;

use App\Models\{BookingTable, Delivery, Dish, DishRecipeVersion, DishType, Order, OrderItem, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DishSoftDeletionTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private Dish $dish;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create(['role'=>'admin']));
        $this->customer = User::factory()->create(['role'=>'user']);
        $type = DishType::create(['type_name'=>'Soft delete test', 'supports_tiered_portions'=>false]);
        $this->dish = Dish::create(['type_id'=>$type->type_id,'dish_name'=>'Món thử xóa','dish_name_en'=>'Deletion test dish','image_url'=>'00.jpg','price'=>30000,'is_active'=>false]);
        DishRecipeVersion::create(['dish_id'=>$this->dish->dish_id,'version'=>1,'status'=>'published','snapshot'=>[]]);
    }

    private function order(string $id, string $type): Order
    {
        $order = Order::create(['order_id'=>$id,'order_type'=>$type,'user_id'=>$this->customer->user_id,'subtotal_price'=>30000]);
        OrderItem::create(['order_id'=>$id,'dish_id'=>$this->dish->dish_id,'quantity'=>1,'unit_price'=>30000]);
        return $order;
    }

    private function booking(Order $order, string $status, int $table = 1): BookingTable
    {
        return BookingTable::create(['booking_id'=>$order->order_id.'-'.$table,'order_id'=>$order->order_id,'table_number'=>$table,
            'booking_date'=>today()->subDay()->toDateString(),'start_time'=>'10:00','end_time'=>'11:00','B_payment_status'=>'paid','booking_status'=>$status]);
    }

    private function delivery(Order $order, string $status): Delivery
    {
        return Delivery::create(['delivery_id'=>'D-'.$order->order_id,'order_id'=>$order->order_id,'address'=>'Test address','D_payment_status'=>'paid','delivery_status'=>$status]);
    }

    private function deleteDish()
    {
        return $this->deleteJson('/api/admin/dishes/'.$this->dish->dish_id);
    }

    public static function terminalOrders(): array
    {
        return [
            'completed booking'=>['booking_table','completed'], 'cancelled booking'=>['booking_table','cancelled'], 'rejected booking'=>['booking_table','rejected'],
            'completed delivery'=>['delivery','completed'], 'cancelled delivery'=>['delivery','cancelled'], 'rejected delivery'=>['delivery','rejected'],
        ];
    }

    #[DataProvider('terminalOrders')]
    public function test_both_order_types_block_until_terminal_and_keep_history(string $type, string $terminal): void
    {
        $order = $this->order('SOFT-ORDER', $type);
        $row = $type === 'delivery' ? $this->delivery($order,'waiting_approval') : $this->booking($order,'waiting_approval');
        $this->deleteDish()->assertConflict()->assertJsonPath('code','dish_has_open_orders');
        $this->assertNotNull(Dish::find($this->dish->dish_id));
        $row->update([$type === 'delivery' ? 'delivery_status' : 'booking_status'=>$terminal]);
        $this->deleteDish()->assertOk();
        $this->assertSoftDeleted('dishes',['dish_id'=>$this->dish->dish_id]);
        $this->assertSame($this->dish->dish_name,$order->items()->firstOrFail()->dish->dish_name);
        $this->assertSame('30000.00',$order->items()->firstOrFail()->unit_price);
    }

    public function test_no_order_can_still_be_deleted_and_deleted_dish_cannot_be_shown_again(): void
    {
        $this->deleteDish()->assertOk();
        $this->assertSoftDeleted('dishes',['dish_id'=>$this->dish->dish_id]);
        $this->getJson('/api/dishes')->assertOk()->assertJsonMissing(['dish_id'=>$this->dish->dish_id]);
        $this->getJson('/api/admin/dishes')->assertOk()->assertJsonMissing(['dish_id'=>$this->dish->dish_id]);
        $this->getJson('/api/dishes/'.$this->dish->dish_id)->assertNotFound();
        $this->postJson('/api/admin/dishes/'.$this->dish->dish_id.'/toggle-status')->assertNotFound();
        $this->deleteDish()->assertNotFound();
        Sanctum::actingAs($this->customer);
        $this->getJson('/api/ratings/eligible-dishes')->assertOk()->assertJsonMissing(['dish_id'=>$this->dish->dish_id]);
    }

    public function test_checks_every_order_and_every_booking_table_in_a_mixed_history(): void
    {
        $this->delivery($this->order('SOFT-SHIP-DONE','delivery'),'completed');
        $bookingOrder = $this->order('SOFT-BOOK','booking_table');
        $this->booking($bookingOrder,'completed');
        $secondTable = $this->booking($bookingOrder,'scheduled',2);
        $openShip = $this->delivery($this->order('SOFT-SHIP-OPEN','delivery'),'cancellation_pending');
        $this->deleteDish()->assertConflict();
        $secondTable->update(['booking_status'=>'cancelled']);
        $this->deleteDish()->assertConflict(); // The ship is still awaiting cancellation approval.
        $openShip->update(['delivery_status'=>'cancelled']);
        $this->deleteDish()->assertOk();
        $this->assertDatabaseCount('order_items',3);
        $this->assertDatabaseCount('booking_tables',2);
    }

    public function test_converted_booking_waits_for_the_linked_delivery_to_finish(): void
    {
        $order = $this->order('SOFT-CONVERT','booking_table');
        $this->booking($order,'converted_to_delivery');
        $delivery = $this->delivery($order,'awaiting_customer');
        $this->deleteDish()->assertConflict();
        $delivery->update(['delivery_status'=>'completed']);
        $this->deleteDish()->assertOk();
        $this->assertSoftDeleted('dishes',['dish_id'=>$this->dish->dish_id]);
        $this->assertSame('converted_to_delivery',$order->bookings()->firstOrFail()->booking_status);
    }
}
