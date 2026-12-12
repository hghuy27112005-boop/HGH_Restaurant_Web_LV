<?php

namespace Database\Seeders;

use App\Models\{BookingTable, Delivery, Dish, Ingredient, RestaurantTable, StockDocument, IngredientStockTransaction, User};
use App\Services\OrderCodeGenerator;
use Database\Seeders\Support\InventorySeedLedger;
use App\Support\StockDecimal as D;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\{DB, Date};
use RuntimeException;

/**
 * Synthetic inventory walkthrough, using the existing catalog, recipes and lot prices only.
 * DatabaseSeeder dates opening stock at the end of the preceding year, then runs this after ordinary orders
 * and before the courier fixture. Existing newer ledger data is never backdated or rewritten.
 * Seed-only FEFO simulation + bounded bulk inserts; no production service loops per row.
 * No AI/network, resets or notifications.
 * Every dish: historical cooking, today's cooking, today's hold then release, an active hold.
 * Every approved ingredient: costed receipts + a manual issue, including ingredients without a dish.
 * The entire dataset is atomic and keyed once; rerunning never duplicates its orders/documents.
 */
class InventoryShowcaseSeeder extends Seeder
{
    private const MARKER = '93126090-0000-4000-8000-000000000002';
    private InventorySeedLedger $ledger;
    private InventorySeedLedger $documents;
    private User $admin;
    private User $kitchen;
    private User $customer;
    private User $courier;
    private Carbon $anchor;
    private array $prices = [];
    private array $snapshots = [];
    private array $counters = [];
    private array $billIds = [];
    private array $tables = [];
    private array $occupied = [];
    private int $orderStt = 0;

    public function run(): void
    {
        $previousClock = Date::getTestNow();
        $this->anchor = now()->copy();
        $started = microtime(true);
        $completed = false;
        try {
            DB::transaction(function () use (&$completed): void {
                DB::select('SELECT pg_advisory_xact_lock(9312609)');
                if (StockDocument::where('request_key', self::MARKER)->exists()) {
                    $this->command?->info('Inventory showcase already exists; no duplicate data was added.');
                    return;
                }
                // Never insert historical snapshots behind a newer physical ledger balance.
                $latest = IngredientStockTransaction::where('transaction_type', '!=', 'inventory_reconciliation')->max('created_at');
                if ($latest && Carbon::parse($latest)->gt($this->anchor->copy()->startOfYear())) {
                    throw new RuntimeException('InventoryShowcaseSeeder requires opening stock dated before its year-to-date walkthrough. Use the normal fresh DatabaseSeeder order; existing ledger history will not be rewritten.');
                }
                $this->admin = User::where('role', 'admin')->firstOrFail();
                $this->kitchen = User::where('role', 'kitchen')->firstOrFail();
                $this->courier = User::where('username', 'DemoCourier')->first() ?? User::where('role', 'staff')->firstOrFail();
                $this->customer = User::where('username', 'DemoCustomer05')->first() ?? User::where('role', 'user')->firstOrFail();
                $dishes = Dish::with(['type','priceProfile','recipeMeasurements'])->where('is_active', true)->orderBy('dish_id')->get();
                if ($dishes->isEmpty()) throw new RuntimeException('Seed the menu before InventoryShowcaseSeeder.');
                $ingredients = Ingredient::where('approval_status', 'approved')->where('is_discontinued', false)->orderBy('ingredient_id')->get();
                if ($ingredients->isEmpty()) throw new RuntimeException('No approved ingredients to seed.');
                $this->ledger = new InventorySeedLedger($ingredients);
                $this->documents = $this->ledger;
                $this->loadMetadata();
                $catalog = $ingredients->keyBy('ingredient_id');
                foreach ($dishes as $dish) {
                    $snapshot = [];
                    foreach ($dish->recipeMeasurements as $measurement) {
                        $ingredient = $catalog->get($measurement->ingredient_id);
                        if (!$ingredient || $measurement->quantity_unit !== $ingredient->quantity_unit || D::cmp($measurement->quantity_standard,0)<=0) throw new RuntimeException("Dish {$dish->dish_id} has an invalid measured recipe.");
                        $snapshot[] = ['ingredient_id'=>$ingredient->ingredient_id,'name'=>$ingredient->ingredient_name_vi ?: $ingredient->ingredient_name,'quantity'=>D::value($measurement->quantity_standard),'unit'=>$ingredient->quantity_unit,'unit_cost_snapshot'=>$measurement->is_variable ? $measurement->unit_cost_snapshot : null];
                    }
                    if (!$snapshot) throw new RuntimeException("Dish {$dish->dish_id} has no usable standard recipe.");
                    $this->snapshots[$dish->dish_id] = $snapshot;
                }
                foreach ($ingredients as $ingredient) {
                    $cost = $this->ledger->price($ingredient->ingredient_id);
                    if ($cost === null || D::cmp($cost,0)<=0) throw new RuntimeException("Ingredient {$ingredient->ingredient_code} needs a known seed price.");
                    $this->prices[$ingredient->ingredient_id] = D::value($cost,6);
                }
                $this->command?->info('Inventory: loaded catalog and opening lots; simulating the year in memory.');
                $schedule = $this->timeline($dishes);
                $monthDemand = [];
                foreach ($schedule as $event) {
                    if ($event['type'] !== 'order') continue;
                    $month = $event['at']->format('Y-m');
                    foreach ($this->snapshots[$event['dish']->dish_id] as $line) {
                        $monthDemand[$month][$line['ingredient_id']] = D::add($monthDemand[$month][$line['ingredient_id']] ?? 0, D::mul($line['quantity'], $event['servings']));
                    }
                }
                $sample = $ingredients->take(3);
                $month = null;
                foreach ($schedule as $event) {
                    if ($month !== $event['at']->format('Y-m')) { $month = $event['at']->format('Y-m'); $this->command?->info("Inventory: simulating {$month}..."); }
                    $this->at($event['at']);
                    if ($event['type'] === 'receipt') {
                        $this->expireLots($ingredients);
                        $this->receipts($ingredients, $monthDemand[$event['at']->format('Y-m')] ?? [], $event['at']->month === 1 ? 'opening' : 'month', $event['at']->copy()->endOfMonth());
                    } elseif ($event['type'] === 'near-expiry') {
                        $this->receipts($ingredients, $monthDemand[$event['at']->format('Y-m')] ?? [], 'near-expiry', $this->anchor->copy()->addDays(2));
                    } elseif ($event['type'] === 'expired-example') {
                        foreach ($sample as $ingredient) $this->receipt($ingredient, '5', $event['at'], 'Expired seed lot / Lô hết hạn seed');
                    } elseif ($event['type'] === 'manual') {
                        $this->manualIssues($ingredients);
                    } else {
                        $this->order($event['dish'], $event['index'], $event['scenario'], $event['servings']);
                    }
                }
                $this->at($this->anchor);
                $this->manualIssues($ingredients);
                $this->ledger->examples($this->prices,$this->admin->user_id);
                $ingredient = $ingredients->first();
                // A visible low-stock warning without preventing any dish from being ordered.
                $ingredient->update(['minimum_stock' => D::add($this->ledger->availableStockQuantity($ingredient->ingredient_id), 1)]);
                $this->command?->info('Inventory: verifying balances and writing batches...');
                $this->ledger->flush(fn ($table,$done,$total) => $this->command?->info("Inventory: {$table} {$done}/{$total}"));
                $completed = true;
                $recipeIds = collect($this->snapshots)->flatten(1)->pluck('ingredient_id')->unique();
                $this->command?->info("Inventory showcase: {$dishes->count()} dishes, {$ingredients->count()} ingredients, ".collect($schedule)->where('type', 'order')->count().' orders; Jan 1 through today; priced lots, holds, releases, cooking, issues, reversal, counts and reconciliation.');
                $this->command?->info('Ingredients covered by cooking: '.$recipeIds->count().'; remaining catalog ingredients use manual receipts/issues, without invented dish links.');
            });
            if ($completed) $this->command?->info('Inventory showcase committed in '.number_format(microtime(true)-$started,2).' seconds.');
        } finally {
            Date::setTestNow($previousClock);
        }
    }

    /** All stock events are chronological and capped at the real seed instant. */
    private function timeline($dishes): array
    {
        $events = [];
        $addOrder = function ($dish, int $index, string $scenario, int $servings, Carbon $at) use (&$events): void {
            if ($at->gt($this->anchor)) $at = $this->anchor->copy();
            $events[] = compact('dish', 'index', 'scenario', 'servings', 'at') + ['type' => 'order'];
        };
        for ($month = 1; $month <= $this->anchor->month; $month++) {
            $start = $this->anchor->copy()->startOfYear()->month($month)->startOfMonth();
            $events[] = ['type' => 'receipt', 'at' => $start->copy()];
            if ($month === $this->anchor->month) continue;
            foreach ([5, 12, 19, 25] as $offset => $day) {
                $index = (($month - 1) * 4 + $offset) % $dishes->count();
                $addOrder($dishes[$index], $index, 'historical', 1 + (($month + $offset) % 3), $start->copy()->day($day)->setTime(10 + $offset * 2, 0));
            }
            $index = ($month * 3) % $dishes->count();
            $addOrder($dishes[$index], $index, 'released', 1, $start->copy()->day(18)->setTime(12, 0));
            $events[] = ['type' => 'manual', 'at' => $start->copy()->day(27)->setTime(16, 0)];
        }
        if ($this->anchor->day > 1) {
            foreach ($dishes as $index => $dish) {
                $at = $this->anchor->copy()->startOfMonth()->day(1 + $index % ($this->anchor->day - 1))->setTime(10 + ($index % 3) * 3, $index % 60);
                $addOrder($dish, $index, 'historical', 1 + $index % 3, $at);
            }
        }
        if ($this->anchor->dayOfYear > 1) {
            $events[] = ['type' => 'near-expiry', 'at' => $this->anchor->copy()->subDay()->setTime(23, 0)];
            $events[] = ['type' => 'expired-example', 'at' => $this->anchor->copy()->subDay()->setTime(23, 10)];
        }
        foreach (['cooking', 'released', 'held'] as $phase => $scenario) foreach ($dishes as $index => $dish) {
            $addOrder($dish, $index, $scenario, $scenario === 'released' ? 1 : 1 + $index % 2, $this->anchor->copy()->setTime(10 + $phase * 2, $index % 60));
        }
        // Stable sequence resolves simultaneous events (especially a seed early in the day).
        foreach ($events as $index => &$event) $event['sequence'] = $index;
        unset($event);
        usort($events, fn ($a, $b) => $a['at']->timestamp <=> $b['at']->timestamp ?: $a['sequence'] <=> $b['sequence']);
        return $events;
    }

    private function manualIssues($ingredients): void
    {
        foreach ($ingredients->chunk(10) as $chunk) {
            $document = $this->documents->create('issue', $this->admin->user_id, reason: 'internal_use');
            foreach ($chunk as $ingredient) $this->documents->within($document, [], fn () => $this->ledger->issue($ingredient->ingredient_id, '1', $ingredient->quantity_unit, 'internal_use', $this->admin->user_id));
            $this->documents->confirm($document);
        }
    }

    private function expireLots($ingredients): void
    {
        foreach ($ingredients->chunk(10) as $chunk) {
            $document = null;
            foreach ($chunk as $ingredient) {
                $quantity = $this->ledger->expiredQuantity($ingredient->ingredient_id);
                if (D::cmp($quantity, 0) <= 0) continue;
                $document ??= $this->documents->create('issue', $this->admin->user_id, reason: 'waste_expired');
                $this->documents->within($document, [], fn () => $this->ledger->issue($ingredient->ingredient_id, $quantity, $ingredient->quantity_unit, 'waste_expired', $this->admin->user_id));
            }
            if ($document) $this->documents->confirm($document);
        }
    }

    private function at(Carbon $at): void { Date::setTestNow($at); }

    private function receipts($ingredients, array $demand, string $phase, Carbon $expiry): void
    {
        foreach ($ingredients->chunk(10)->values() as $index => $chunk) {
            $document = $this->documents->create('receipt', $this->admin->user_id, requestKey: $phase === 'opening' && $index === 0 ? self::MARKER : null, reason: 'Seed receipt / Phiếu nhập seed');
            foreach ($chunk as $ingredient) {
                $quantity = D::add(D::mul($demand[$ingredient->ingredient_id] ?? 100, $phase === 'opening' ? 2 : 1), 1000);
                $this->documents->within($document, [], fn () => $this->receipt($ingredient, $quantity, $expiry));
            }
            $this->documents->confirm($document);
        }
    }

    private function receipt(Ingredient $ingredient, string $stockQuantity, Carbon $expiry, string $reason = 'Seed receipt / Phiếu nhập seed'): void
    {
        $purchase = D::div($stockQuantity, $ingredient->purchase_to_stock_factor, 9);
        $this->ledger->receivePurchase($ingredient->ingredient_id, $purchase, $ingredient->purchase_unit,
            D::mul($stockQuantity, $this->prices[$ingredient->ingredient_id], 2), $this->admin->user_id,
            expiryDate: $expiry->toDateString(), reason: $reason);
    }

    private function loadMetadata(): void
    {
        $this->counters = $this->billIds = $this->tables = $this->occupied = [];
        foreach (['orders'=>'order_id','booking_tables'=>'booking_id','deliveries'=>'delivery_id'] as $table=>$column) {
            foreach (DB::table($table)->pluck($column) as $code) {
                $prefix=substr($code,0,-3); $suffix=substr($code,-3);
                if (ctype_digit($suffix)) $this->counters[$table][$prefix]=max($this->counters[$table][$prefix] ?? 0,(int)$suffix);
            }
        }
        $this->billIds=array_fill_keys(DB::table('bills')->pluck('bill_id')->all(),true);
        $this->orderStt=(int)DB::table('orders')->selectRaw("COALESCE(MAX(CASE WHEN order_stt ~ '^[0-9]+$' THEN order_stt::bigint ELSE 0 END),0) AS maximum")->value('maximum');
        foreach (RestaurantTable::with('tableType')->where('is_active',true)->orderBy('restaurant_table_id')->get() as $table) $this->tables[]=['id'=>$table->restaurant_table_id,'number'=>$table->table_number,'capacity'=>$table->tableType->capacity];
        foreach (DB::table('booking_tables')->whereNotIn('booking_status',BookingTable::persistedStatuses(['cancelled','rejected','no_show','converted_to_delivery']))->get(['restaurant_table_id','booking_date','start_time','end_time']) as $booking) $this->occupied[$booking->restaurant_table_id][$booking->booking_date][]=[$booking->start_time,$booking->end_time];
    }

    private function relatedId(string $table,string $initial): string
    {
        $prefix=substr($initial,0,-3); $sequence=($this->counters[$table][$prefix] ?? 0)+1;
        if ($sequence>999) throw new RuntimeException('Seed business code range exhausted.');
        $this->counters[$table][$prefix]=$sequence;
        return $prefix.str_pad((string)$sequence,3,'0',STR_PAD_LEFT);
    }

    private function order(Dish $dish,int $index,string $scenario,int $servings): void
    {
        $generator=new OrderCodeGenerator; $date=now()->toDateString(); $at=now()->toDateTimeString();
        $id=$this->relatedId('orders',$generator->generateOrderId($date));
        $booking=($index+($scenario==='historical'?0:1))%2===0;
        $type=$booking?'booking_table':'delivery'; $price=$dish->priceProfile?->price_standard ?? $dish->price;
        $total=D::mul($price,$servings,2); $cooked=!in_array($scenario,['held','released'],true); $historical=$scenario==='historical';
        $this->ledger->add('orders',['order_id'=>$id,'order_stt'=>$generator->generateOrderStt(++$this->orderStt),'user_id'=>$this->customer->user_id,'order_type'=>$type,'guest_count'=>$booking?$servings:null,'subtotal_price'=>$total,'created_at'=>$at,'updated_at'=>$at,'stock_deducted_at'=>$cooked?$at:null]);
        $item=$this->ledger->add('order_items',['order_id'=>$id,'dish_id'=>$dish->dish_id,'quantity'=>$servings,'prepared_quantity'=>$historical?$servings:0,'unit_price'=>$price,'price_tier'=>'standard','ingredient_quantities_snapshot'=>json_encode($this->snapshots[$dish->dish_id],JSON_THROW_ON_ERROR),'created_at'=>$at,'updated_at'=>$at]);
        $ready=now()->copy()->addMinutes(Delivery::preparationMinutesForPortions($servings));
        if ($booking) {
            $bookingDate=$scenario==='held'?$this->anchor->copy()->addDay()->toDateString():$date;
            $starts=in_array($scenario,['held','released'],true)?Carbon::parse($bookingDate.' 18:00:00'):$ready->copy();
            $ends=$starts->copy()->addHour(); $table=null;
            foreach ($this->tables as $candidate) {
                if ($candidate['capacity']<$servings) continue;
                $conflict=false;
                foreach ($this->occupied[$candidate['id']][$bookingDate] ?? [] as [$from,$until]) if ($from<$ends->format('H:i:s') && $until>$starts->format('H:i:s')) {$conflict=true;break;}
                if (!$conflict) {$table=$candidate;break;}
            }
            if (!$table) throw new RuntimeException('No free table for inventory seed order.');
            if ($scenario!=='released') $this->occupied[$table['id']][$bookingDate][]=[$starts->format('H:i:s'),$ends->format('H:i:s')];
            $target=$this->relatedId('booking_tables',$generator->generateBookingId($bookingDate));
            $status=$scenario==='held'?'scheduled':($scenario==='released'?'cancelled':($historical?'completed':'preparing'));
            $this->ledger->add('booking_tables',['booking_id'=>$target,'order_id'=>$id,'restaurant_table_id'=>$table['id'],'table_number'=>$table['number'],'booking_date'=>$bookingDate,'start_time'=>$starts->format('H:i:s'),'end_time'=>$ends->format('H:i:s'),'B_payment_status'=>$scenario==='released'?'refund_pending':'paid','booking_status'=>BookingTable::persistedStatuses([$status])[0],'reviewed_at'=>$at,'preparation_estimated_at'=>$starts->copy()->subMinutes(Delivery::preparationMinutesForPortions($servings))->toDateTimeString(),'preparation_started_at'=>$cooked?$at:null,'ready_at'=>$historical?$ready->toDateTimeString():null,'guest_arrived_at'=>$historical?$ready->toDateTimeString():null,'served_at'=>$historical?$ready->toDateTimeString():null,'guest_left_at'=>$historical?$ready->copy()->addHour()->toDateTimeString():null,'table_ready_at'=>$historical?$ready->copy()->addMinutes(75)->toDateTimeString():null,'created_at'=>$at,'updated_at'=>$at]);
        } else {
            $target=$this->relatedId('deliveries',$generator->generateDeliveryId($date));
            $this->ledger->add('deliveries',['delivery_id'=>$target,'order_id'=>$id,'address'=>'Địa chỉ seed','distance_km'=>1,'estimated_duration_minutes'=>15,'shipping_fee'=>0,'D_payment_status'=>$scenario==='released'?'refund_pending':'paid','delivery_status'=>$scenario==='held'?'scheduled':($scenario==='released'?'cancelled':($historical?'completed':'preparing')),'paid_at'=>$at,'reviewed_at'=>$at,'preparation_started_at'=>$cooked?$at:null,'ready_at'=>$historical?$ready->toDateTimeString():null,'courier_dispatch_published_at'=>$historical?$ready->toDateTimeString():null,'courier_user_id'=>$historical?$this->courier->user_id:null,'courier_assigned_at'=>$historical?$ready->toDateTimeString():null,'handoff_at'=>$historical?$ready->toDateTimeString():null,'delivery_started_at'=>$historical?$ready->toDateTimeString():null,'courier_arrived_at'=>$historical?$ready->copy()->addMinutes(15)->toDateTimeString():null,'delivered_at'=>$historical?$ready->copy()->addMinutes(15)->toDateTimeString():null,'created_at'=>$at,'updated_at'=>$at]);
        }
        $bill=$target;
        while (isset($this->billIds[$bill])) {
            $sequence=(int)substr($bill,-3)+1;
            if ($sequence>999) throw new RuntimeException('Seed invoice code range exhausted.');
            $bill=substr($bill,0,-3).str_pad((string)$sequence,3,'0',STR_PAD_LEFT);
        }
        $this->billIds[$bill]=true;
        $this->ledger->add('bills',['bill_id'=>$bill,'order_id'=>$id,'user_id'=>$this->customer->user_id,'total_price'=>$total,'payment_method'=>'vnpay','payment_confirmed_at'=>$at,'vnp_txn_ref'=>'INVENTORY-SEED-'.$id,'created_at'=>$at]);
        $this->ledger->reserve($id,$item,$this->snapshots[$dish->dish_id],$servings,$this->admin->user_id,$scenario==='held' && $booking?$bookingDate:$date);
        $this->ledger->add('order_workflow_events',['order_id'=>$id,'target_type'=>$booking?'booking':'delivery','target_id'=>$target,'action'=>'accept','from_state'=>'waiting_approval','to_state'=>'scheduled','actor_id'=>$this->admin->user_id,'reason'=>'Inventory seed','created_at'=>$at]);
        if ($scenario==='released') {
            $this->ledger->finish($id,'released',$this->admin->user_id);
            $this->ledger->add('refund_requests',['order_id'=>$id,'user_id'=>$this->customer->user_id,'refund_method'=>'vnpay','source_payment_method'=>'vnpay','status'=>'pending','amount'=>$total,'customer_cancelled'=>true,'request_reason'=>'Seed cancellation / Hủy đơn seed','idempotency_key'=>'inventory-seed:'.$id,'requested_by'=>$this->admin->user_id,'requested_at'=>$at,'created_at'=>$at,'updated_at'=>$at]);
        } elseif ($cooked) {
            $this->ledger->finish($id,'consumed',$this->kitchen->user_id);
            $this->ledger->add('kitchen_order_runs',['order_id'=>$id,'status'=>$historical?'completed':'cooking','demand_at'=>$at,'dispatched_at'=>$at,'dispatched_by'=>$this->admin->user_id,'accepted_at'=>$at,'accepted_by'=>$this->kitchen->user_id,'completed_at'=>$historical?$ready->toDateTimeString():null,'completed_by'=>$historical?$this->kitchen->user_id:null]);
        }
    }
}
