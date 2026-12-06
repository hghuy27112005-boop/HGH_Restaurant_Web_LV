<?php

namespace Tests\Unit;

use App\Models\Bill;
use App\Models\Dish;
use App\Models\Order;
use App\Models\OrderItem;
use Tests\TestCase;

class ChatbotInvoiceViewTest extends TestCase
{
    public function test_invoice_view_renders_order_items_without_legacy_custom_fields(): void
    {
        $dish = new Dish(['dish_name' => 'Pho nam bo']);
        $dish->setRelation('priceProfile', null);

        $item = new OrderItem([
            'quantity' => 1,
            'unit_price' => 45000,
            'price_tier' => 'regular',
        ]);
        $item->setRelation('dish', $dish);

        $order = new Order(['subtotal_price' => 45000]);
        $order->setRelation('items', collect([$item]));

        $bill = new Bill([
            'bill_id' => 'TEST-INVOICE',
            'total_price' => 45000,
            'payment_method' => 'vnpay',
            'sale_off_percentage' => null,
        ]);
        $bill->setRelation('order', $order);

        $svg = view('chatbot.invoice', ['bill' => $bill, 'en' => false])->render();

        $this->assertStringContainsString('TEST-INVOICE', $svg);
        $this->assertStringContainsString('Pho nam bo', $svg);
        $this->assertStringContainsString('45.000VND', $svg);
    }
}
