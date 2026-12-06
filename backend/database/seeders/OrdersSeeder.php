<?php

namespace Database\Seeders;

use App\Models\Dish;
use App\Models\Delivery;
use App\Services\OrderCodeGenerator;
use App\Services\SellableDishService;
use App\Services\TieredRecipeService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Seed dữ liệu đơn minh họa cho dashboard/lịch sử; đây không phải mẫu tiến trình nghiệp vụ
 * và tuyệt đối không dùng làm hàng đợi vận hành. Seeder bulk-insert payment/status giả lập,
 * bỏ qua duyệt đơn, refund request và inventory ledger; có thể tạo cả trạng thái tương lai.
 * - Ship: giờ chuẩn bị dự tính dùng 20 + 10 × tổng phần; giờ đến dự tính gồm thêm thời lượng giao.
 * - Booking có món: giờ chuẩn bị dự tính = giờ khách đến - thời lượng chuẩn bị.
 * Số dư/giữ chỗ/tiêu thụ kho thật chỉ được tạo qua nghiệp vụ ledger.
 */
class OrdersSeeder extends Seeder
{
    private const IMMEDIATE_WINDOW = 10;
    private const OPEN_MINUTE = 450;    // 7:30
    private const CLOSE_MINUTE = 1320;  // 22:00

    public function run(): void
    {
        ini_set('memory_limit', '1024M');

        // ===== Cấu hình =====
        $startYear = now()->year - 1;
        $startMonth = 1;
        $minPerMonth = 350;
        $maxPerMonth = 450;
        $preferredRate = 35;          // % đơn ship có hẹn giờ
        $shipCancelRate = 6;          // % đơn ship hẹn giờ (đã qua) bị khách hủy trước giờ nấu

        $now = now()->copy()->startOfSecond();
        $todayKey = $now->toDateString();
        $latestCreated = $now->copy()->subMinutes(20);
        $generator = new OrderCodeGenerator();
        $fmt = fn (?Carbon $c) => $c?->format('Y-m-d H:i:s');

        // ===== 1) Người dùng =====
        // User đã do DatabaseSeeder tạo sẵn (admin + 5 tài khoản demo + 100 user seed);
        // đơn hàng được chia đều cho mọi tài khoản không phải admin.
        $users = DB::table('users')->where('role', '<>', 'admin')->orderBy('user_id')->pluck('user_id')->toArray();

        if (count($users) < 1) {
            $this->command->error('No non-admin users available to seed orders.');
            return;
        }

        $activeDishes = Dish::where('is_active', true)->orderBy('dish_id')->get()->keyBy('dish_id');
        if ($activeDishes->isEmpty()) {
            $this->command->error('No dishes found. Run dish seeder first.');
            return;
        }

        $seatingTables = \App\Models\RestaurantTable::where('is_active', true)->with('tableType')->get()->keyBy('table_number');
        $tableNumbers = $seatingTables->keys()->all();
        $seatingAreas = $seatingTables->filter(fn ($table) => $table->floor !== null && $table->zone_code)
            ->groupBy(fn ($table) => $table->floor . ':' . $table->zone_code, preserveKeys: true);
        if (empty($tableNumbers)) {
            $this->command->error('No restaurant tables found.');
            return;
        }

        // ===== 2) Nguyên liệu của từng món =====
        $pricing = app(TieredRecipeService::class);
        $sellable = app(SellableDishService::class);
        $dishes = collect();
        $dishSnapshots = [];
        foreach ($activeDishes as $dish) {
            // Seed historical orders only for dishes that the customer workflow can
            // currently sell and whose complete standard recipe can be snapshotted.
            if (!$sellable->isSellable((int) $dish->dish_id)) {
                continue;
            }

            try {
                $snapshot = $pricing->orderQuantitySnapshot($dish, 'standard', null, (int) $users[0]);
            } catch (ValidationException $exception) {
                $this->command->warn("Skipping order examples for '{$dish->dish_name}': its standard recipe is not completely measured in g/ml.");
                continue;
            }

            $isMeasured = is_array($snapshot) && $snapshot !== [] && collect($snapshot)->every(fn ($row) => in_array($row['unit'] ?? null, ['g', 'ml'], true)
                && (int) ($row['ingredient_id'] ?? 0) > 0 && is_numeric($row['quantity'] ?? null) && (float) $row['quantity'] > 0);
            if (!$isMeasured) {
                $this->command->warn("Skipping order examples for '{$dish->dish_name}': it has no complete measured g/ml recipe snapshot.");
                continue;
            }

            $dishes->put($dish->dish_id, $dish);
            $dishSnapshots[$dish->dish_id] = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        if ($dishes->isEmpty()) {
            $this->command->warn('No example orders were generated: publish at least one active dish with a complete g/ml recipe, then run OrdersSeeder again.');
            return;
        }
        $dishIds = $dishes->keys()->all();

        // ===== 3) Hàm hỗ trợ =====
        $pick = function (array $weights) {
            $r = mt_rand(1, array_sum($weights));
            foreach ($weights as $value => $w) {
                $r -= $w;
                if ($r <= 0) {
                    return $value;
                }
            }
            return array_key_first($weights);
        };

        $createdHourWeights = [7 => 2, 8 => 3, 9 => 3, 10 => 4, 11 => 8, 12 => 9, 13 => 5, 14 => 3, 15 => 3, 16 => 4, 17 => 7, 18 => 9, 19 => 9, 20 => 6, 21 => 3];
        $startHourWeights = [7 => 2, 8 => 2, 9 => 2, 10 => 4, 11 => 12, 12 => 16, 13 => 8, 14 => 2, 15 => 2, 16 => 4, 17 => 10, 18 => 16, 19 => 16, 20 => 6, 21 => 1];
        $slotWeights = [];
        for ($m = 420; $m <= 1290; $m += 15) {
            $slotWeights[$m] = $startHourWeights[intdiv($m, 60)];
        }
        $durationWeights = [30 => 2, 45 => 1, 60 => 4, 75 => 1, 90 => 3];
        $leadWeights = [0 => 20, 1 => 25, 2 => 8, 3 => 8, 4 => 5, 5 => 5, 6 => 4, 7 => 5, 10 => 5, 14 => 5, 21 => 3, 30 => 2];

        $pickSlot = function (int $minMinute) use ($slotWeights, $pick) {
            $pool = array_filter($slotWeights, fn ($w, $m) => $m >= $minMinute, ARRAY_FILTER_USE_BOTH);
            return $pool ? $pick($pool) : null;
        };
        $pickDuration = function (int $startMinute) use ($durationWeights, $pick) {
            $pool = array_filter($durationWeights, fn ($w, $d) => $startMinute + $d <= 1320, ARRAY_FILTER_USE_BOTH);
            return $pool ? $pick($pool) : null;
        };

        $pickCreatedAt = function (int $year, int $month, int $maxDay, callable $valid) use ($pick, $createdHourWeights, $latestCreated) {
            for ($try = 0; $try < 60; $try++) {
                $c = Carbon::create($year, $month, rand(1, $maxDay), $pick($createdHourWeights), rand(0, 59), rand(0, 59));
                if ($c->gt($latestCreated)) {
                    continue;
                }
                if ($valid($c)) {
                    return $c;
                }
            }
            return null;
        };

        // Thời gian từ lúc tạo đơn tới lúc thanh toán xong
        $paidAtFor = fn (Carbon $c) => $c->copy()->addSeconds(rand(120, 720));

        $buildItems = function (int $maxDishes, int $maxQty) use ($dishIds) {
            $picked = (array) array_rand(array_flip($dishIds), rand(1, min($maxDishes, count($dishIds))));
            $items = [];
            foreach ($picked as $dishId) {
                $items[] = ['dish_id' => $dishId, 'qty' => rand(1, $maxQty)];
            }
            return $items;
        };

        $preparationMinutesForItems = fn (array $items): int => Delivery::preparationMinutesForPortions(
            array_sum(array_map(fn (array $item) => (int) ($item['qty'] ?? 0), $items))
        );

        // Giờ hàng tới sớm nhất tính từ mốc đã thanh toán: prep động + giao, làm tròn lên 5'.
        $earliestMinute = function (Carbon $paidAt, int $duration, int $prepMinutes): int {
            $byClock = $paidAt->hour * 60 + $paidAt->minute + ($paidAt->second > 0 ? 1 : 0) + $prepMinutes + $duration;
            $byOpening = self::OPEN_MINUTE + $prepMinutes + $duration;
            return (int) (ceil(max($byClock, $byOpening) / 5) * 5);
        };

        // ===== 4) Sinh đơn nháp =====
        $drafts = [];
        $occupied = [];
        $skipped = 0;

        $monthList = [];
        $y = $startYear;
        $m = $startMonth;
        while ($y < $now->year || ($y == $now->year && $m <= $now->month)) {
            $monthList[] = [$y, $m];
            $m++;
            if ($m > 12) {
                $m = 1;
                $y++;
            }
        }

        foreach ($monthList as [$year, $month]) {
            $daysInMonth = Carbon::create($year, $month, 1)->daysInMonth;
            $isCurrentMonth = ($year == $now->year && $month == $now->month);
            $maxDay = $isCurrentMonth ? $now->day : $daysInMonth;

            // ---------- ĐẶT BÀN ----------
            $bookingCount = rand($minPerMonth, $maxPerMonth);
            $this->command->info("Generating {$bookingCount} bookings for {$year}-{$month}");

            for ($n = 0; $n < $bookingCount; $n++) {
                $method = 'vnpay';
                $draft = null;

                for ($attempt = 0; $attempt < 30 && $draft === null; $attempt++) {
                    $items = $buildItems(5, 4);
                    $prepMinutes = $preparationMinutesForItems($items);
                    $createdAt = $pickCreatedAt($year, $month, $maxDay, fn () => true);
                    if ($createdAt === null) {
                        continue;
                    }
                    $paidAt = $paidAtFor($createdAt);

                    $lead = $pick($leadWeights);
                    $startAt = null;

                    // Một phần đơn trong ngày đặt sát giờ: đủ lead động rồi mới tới giờ khách.
                    if ($lead === 0 && rand(1, 100) <= 12) {
                        $candidate = $paidAt->copy()->addMinutes($prepMinutes + 1 + rand(0, 9))->startOfMinute();
                        $cm = $candidate->hour * 60 + $candidate->minute;
                        if ($candidate->isSameDay($createdAt) && $cm >= 420 && $cm <= 1290) {
                            $startAt = $candidate;
                        }
                    }

                    if ($startAt === null) {
                        $minMinute = $lead === 0
                            ? (int) (ceil(($paidAt->hour * 60 + $paidAt->minute + $prepMinutes + 1) / 15) * 15)
                            : 420;
                        $slot = $pickSlot($minMinute);
                        if ($slot === null) {
                            continue;
                        }
                        $startAt = $createdAt->copy()->startOfDay()->addDays($lead)->addMinutes($slot);
                    }

                    $startMinute = $startAt->hour * 60 + $startAt->minute;
                    $duration = $pickDuration($startMinute);
                    if ($duration === null) {
                        continue;
                    }
                    $endMinute = $startMinute + $duration;
                    $dateKey = $startAt->toDateString();

                    $want = min(count($tableNumbers), $pick([1 => 70, 2 => 22, 3 => 8]));
                    $pool = $tableNumbers;
                    $areas = $seatingAreas->filter(fn ($area) => $area->count() >= $want)->values();
                    if ($areas->isNotEmpty() && rand(1, 100) <= 80) $pool = $areas->random()->keys()->all();
                    $tables = (array) array_rand(array_flip($pool), $want);
                    $selected = $seatingTables->only($tables);
                    // Capacities are multiples of 5: spare 0–4 seats cannot be
                    // replaced with a lower-capacity arrangement that still fits.
                    $guests = max(1, $selected->sum(fn ($table) => $table->tableType->capacity) - rand(0, 4));
                    $together = app(\App\Services\SeatingPlanner::class)->sameArea($selected);
                    $conflict = false;
                    foreach ($tables as $t) {
                        foreach ($occupied[$t][$dateKey] ?? [] as [$rs, $re]) {
                            if (!($endMinute < $rs || $startMinute > $re)) {
                                $conflict = true;
                                break 2;
                            }
                        }
                    }
                    if ($conflict) {
                        continue;
                    }

                    foreach ($tables as $t) {
                        $occupied[$t][$dateKey][] = [$startMinute, $endMinute];
                    }

                    $cookAt = $startAt->copy()->subMinutes($prepMinutes);
                    $jobAt = $cookAt->copy()->addSeconds(rand(0, 59));
                    $endAt = $startAt->copy()->startOfDay()->addMinutes($endMinute);

                    if ($now->gte($startAt)) {
                        $status = 'completed';
                        $updatedAt = $startAt;
                    } elseif ($now->gte($jobAt)) {
                        $status = 'preparing';
                        $updatedAt = $jobAt;
                    } else {
                        $status = 'scheduled';
                        $updatedAt = $paidAt;
                    }

                    $draft = [
                        'type' => 'booking_table',
                        'user_id' => $users[array_rand($users)],
                        'created_at' => $createdAt,
                        'paid_at' => $paidAt,
                        'method' => $method,
                        'items' => array_values($items),
                        'cancelled' => false,
                        'booking' => [
                            'guest_count' => $guests,
                            'together' => $together,
                            'tables' => $tables,
                            'date' => $dateKey,
                            'start' => $startAt->format('H:i:s'),
                            'end' => $endAt->format('H:i:s'),
                            'preparation_estimated_at' => $cookAt,
                            'status' => $status,
                            'updated_at' => $updatedAt,
                        ],
                    ];
                }

                if ($draft === null) {
                    $skipped++;
                    continue;
                }
                $drafts[] = $draft;
            }

            // ---------- ĐẶT SHIP ----------
            $deliveryCount = rand($minPerMonth, $maxPerMonth);
            $this->command->info("Generating {$deliveryCount} deliveries for {$year}-{$month}");

            for ($n = 0; $n < $deliveryCount; $n++) {
                $method = 'vnpay';
                $wantPreferred = rand(1, 100) <= $preferredRate;
                $duration = rand(5, 20);   // phút giao dự kiến (địa chỉ seed không tính được khoảng cách thật)
                $draft = null;

                for ($attempt = 0; $attempt < 30 && $draft === null; $attempt++) {
                    $items = $buildItems(6, 5);
                    $prepMinutes = $preparationMinutesForItems($items);
                    $preferred = $wantPreferred && $attempt < 20;

                    $createdAt = $pickCreatedAt($year, $month, $maxDay, function (Carbon $c) use ($preferred, $duration, $prepMinutes, $earliestMinute) {
                        if ($preferred) {
                            return $c->hour * 60 + $c->minute + 12 + $prepMinutes + $duration <= self::CLOSE_MINUTE
                                && self::OPEN_MINUTE + $prepMinutes + $duration <= self::CLOSE_MINUTE;
                        }
                        // Chờ thanh toán tối đa 12', sau đó prep động + giao phải xong trước 22:00.
                        return $c->hour * 60 + $c->minute + 12 + $prepMinutes + $duration <= self::CLOSE_MINUTE;
                    });
                    if ($createdAt === null) {
                        continue;
                    }
                    $paidAt = $paidAtFor($createdAt);

                    if ($preferred) {
                        $arrivalMinute = rand(intdiv($earliestMinute($paidAt, $duration, $prepMinutes), 5), 264) * 5;
                        $arrival = $createdAt->copy()->startOfDay()->addMinutes($arrivalMinute);
                        $cookAt = $arrival->copy()->subMinutes($duration + $prepMinutes);
                        $shipAt = $cookAt->copy()->addMinutes($prepMinutes);
                        $preferredTime = sprintf('%02d:%02d:00', intdiv($arrivalMinute, 60), $arrivalMinute % 60);
                    } else {
                        $cookAt = $paidAt->copy();
                        $open = $cookAt->copy()->setTime(7, 30, 0);
                        if ($cookAt->lt($open)) {
                            $cookAt = $open;
                        }
                        $shipAt = $cookAt->copy()->addMinutes($prepMinutes);
                        $arrival = $shipAt->copy()->addMinutes($duration);
                        $preferredTime = null;
                        if ($arrival->hour * 60 + $arrival->minute > self::CLOSE_MINUTE) {
                            continue;
                        }
                    }

                    $stockDate = $cookAt->toDateString();
                    $jobAt = $cookAt->copy()->addSeconds(rand(0, 59));
                    if ($jobAt->lte($paidAt)) {
                        $jobAt = $paidAt->copy()->startOfMinute()->addMinute()->addSeconds(rand(0, 5));
                    }
                    $shipJobAt = $shipAt->copy()->addSeconds(rand(0, 59));
                    $doneAt = $arrival->copy()->addSeconds(rand(0, 59));

                    if ($now->gte($doneAt)) {
                        $status = 'completed';
                        $updatedAt = $doneAt;
                    } elseif ($now->gte($shipJobAt)) {
                        $status = 'shipping';
                        $updatedAt = $shipJobAt;
                    } elseif ($now->gte($jobAt)) {
                        $status = 'preparing';
                        $updatedAt = $jobAt;
                    } else {
                        $status = 'scheduled';
                        $updatedAt = $paidAt;
                    }

                    // Chỉ đơn hẹn giờ (còn thời gian trước khi nấu) mới có thể bị khách hủy
                    $cancelled = false;
                    if ($status === 'completed' && $preferred && rand(1, 100) <= $shipCancelRate) {
                        $window = $cookAt->getTimestamp() - $paidAt->getTimestamp() - 300;
                        if ($window > 120) {
                            $cancelled = true;
                            $status = 'cancelled';
                            $updatedAt = $paidAt->copy()->addSeconds(120 + rand(0, $window - 120));
                        }
                    }

                    $distance = round($duration * rand(30, 60) / 100, 2);
                    $draft = [
                        'type' => 'delivery',
                        'user_id' => $users[array_rand($users)],
                        'created_at' => $createdAt,
                        'paid_at' => $paidAt,
                        'method' => $method,
                        'items' => array_values($items),
                        'cancelled' => $cancelled,
                        'delivery' => [
                            'status' => $status,
                            'duration' => $duration,
                            'distance' => $distance,
                            'fee' => max(10000, (int) (ceil($distance) * 3000)),
                            'lat' => round(10.03 + rand(-400, 400) / 10000, 7),
                            'lng' => round(105.78 + rand(-400, 400) / 10000, 7),
                            'preferred' => $preferredTime,
                            'cook_at' => $cookAt,
                            'ship_at' => $shipAt,
                            'arrival' => $arrival,
                            'done_at' => $doneAt,
                            'updated_at' => $updatedAt,
                        ],
                    ];
                }

                if ($draft === null) {
                    $skipped++;
                    continue;
                }
                $drafts[] = $draft;
            }
        }

        // ===== 5) Gán mã theo thứ tự thời gian tạo đơn rồi dựng các dòng dữ liệu =====
        // Sự kiện giảm giá: đơn nào có thời điểm tạo đơn nằm trong sự kiện thì được giảm
        // (toggle giảm giá sự kiện mặc định bật sẵn nên coi như khách luôn dùng).
        $saleOffEvents = DB::table('sale_off_events')
            ->orderBy('start_time')
            ->get(['sale_off_percentage', 'start_time', 'end_time'])
            ->map(fn ($e) => [
                'percent' => (float) $e->sale_off_percentage,
                'start' => substr((string) $e->start_time, 0, 19),
                'end' => substr((string) $e->end_time, 0, 19),
            ])
            ->all();
        $saleOffAt = function (Carbon $at) use ($saleOffEvents): ?float {
            $key = $at->format('Y-m-d H:i:s');
            foreach ($saleOffEvents as $e) {
                if ($key >= $e['start'] && $key <= $e['end']) {
                    return $e['percent'];
                }
            }
            return null;
        };
        $saleOffCount = 0;

        usort($drafts, fn ($a, $b) => $a['created_at']->getTimestamp() <=> $b['created_at']->getTimestamp());

        // Chia đơn đều cho các user: xếp vòng tròn theo thứ tự thời gian, mỗi vòng xáo trộn lại
        $userQueue = [];
        foreach ($drafts as $k => $draftRow) {
            if (empty($userQueue)) {
                $userQueue = $users;
                shuffle($userQueue);
            }
            $drafts[$k]['user_id'] = array_pop($userQueue);
        }
        unset($draftRow);

        $orderSeq = [];
        $deliverySeq = [];
        $bookingOrderSeq = [];
        $bookingTableSeq = [];

        $orderRows = [];
        $itemRows = [];
        $billRows = [];
        $deliveryRows = [];
        $bookingRows = [];

        foreach ($drafts as $d) {
            $createdAt = $d['created_at'];
            $createdKey = $createdAt->toDateString();

            $orderSeq[$createdKey] = ($orderSeq[$createdKey] ?? 0) + 1;
            $orderId = $generator->generateOrderId($createdKey, $orderSeq[$createdKey]);
            $orderStt = $generator->generateOrderStt($orderSeq[$createdKey]);

            $subtotal = 0;
            foreach ($d['items'] as $it) {
                $price = (float) $dishes[$it['dish_id']]->price;
                $subtotal += $price * $it['qty'];
                $itemRows[] = [
                    'order_id' => $orderId,
                    'dish_id' => $it['dish_id'],
                    'quantity' => $it['qty'],
                    'unit_price' => $price,
                    'price_tier' => 'standard',
                    'ingredient_quantities_snapshot' => $dishSnapshots[$it['dish_id']],
                    'created_at' => $fmt($createdAt),
                    'updated_at' => $fmt($createdAt),
                ];
            }

            $orderRows[] = [
                'order_id' => $orderId,
                'order_stt' => $orderStt,
                'user_id' => $d['user_id'],
                'order_type' => $d['type'],
                'guest_count' => $d['type'] === 'booking_table' ? $d['booking']['guest_count'] : null,
                'seating_together' => $d['type'] === 'booking_table' && $d['booking']['together'],
                'subtotal_price' => $subtotal,
                'stock_deducted_at' => null,
                'created_at' => $fmt($createdAt),
                'updated_at' => $fmt($createdAt),
            ];

            $salePercent = $saleOffAt($createdAt);
            $saleOffTotal = $salePercent !== null ? round($subtotal * (1 - $salePercent / 100), 2) : null;
            if ($salePercent !== null) {
                $saleOffCount++;
            }
            // All seeded operational-looking payments use VNPay only.
            $billTotal = (int) round($saleOffTotal ?? $subtotal);
            $txnRef = $orderId . '_' . $d['paid_at']->getTimestamp();

            if ($d['type'] === 'booking_table') {
                $b = $d['booking'];
                $bookingOrderSeq[$b['date']] = ($bookingOrderSeq[$b['date']] ?? 0) + 1;
                $bookingStt = $generator->generateBookingStt($b['date'], $bookingOrderSeq[$b['date']]);

                foreach ($b['tables'] as $tableNumber) {
                    $bookingTableSeq[$b['date']] = ($bookingTableSeq[$b['date']] ?? 0) + 1;
                    $bookingRows[] = [
                        'booking_id' => $generator->generateBookingId($b['date'], $bookingTableSeq[$b['date']]),
                        'booking_stt' => $bookingStt,
                        'order_id' => $orderId,
                        'table_number' => $tableNumber,
                        'restaurant_table_id' => $seatingTables->get($tableNumber)->restaurant_table_id,
                        'booking_date' => $b['date'],
                        'start_time' => $b['start'],
                        'end_time' => $b['end'],
                            'preparation_estimated_at' => $fmt($b['preparation_estimated_at']),
                        'B_payment_status' => 'paid',
                        'booking_status' => $b['status'],
                        'created_at' => $fmt($createdAt),
                        'updated_at' => $fmt($b['updated_at']),
                    ];
                }

                $billId = $bookingStt;
            } else {
                $dl = $d['delivery'];
                $deliverySeq[$createdKey] = ($deliverySeq[$createdKey] ?? 0) + 1;
                $deliveryId = $generator->generateDeliveryId($createdKey, $deliverySeq[$createdKey]);
                $started = in_array($dl['status'], ['shipping', 'completed'], true);

                $deliveryRows[] = [
                    'delivery_id' => $deliveryId,
                    'order_id' => $orderId,
                    'address' => 'Auto seed address ' . rand(100, 999),
                    'distance_km' => $dl['distance'],
                    'estimated_duration_minutes' => $dl['duration'],
                    'preferred_delivery_time' => $dl['preferred'],
                    'shipping_fee' => $dl['fee'],
                    'destination_lat' => $dl['lat'],
                    'destination_lng' => $dl['lng'],
                    'D_payment_status' => $d['cancelled'] ? 'refunded' : 'paid',
                    'delivery_status' => $dl['status'],
                    'paid_at' => $fmt($d['paid_at']),
                    'preparation_estimated_at' => $fmt($dl['cook_at']),
                    'cooking_at' => $fmt($dl['cook_at']),
                    'ship_at' => $fmt($dl['ship_at']),
                    'delivery_started_at' => $started ? $fmt($dl['ship_at']) : null,
                    'estimated_completion_at' => $fmt($dl['arrival']),
                    'delivered_at' => $dl['status'] === 'completed' ? $fmt($dl['done_at']) : null,
                    'created_at' => $fmt($createdAt),
                    'updated_at' => $fmt($dl['updated_at']),
                ];

                $billId = $deliveryId;
            }

            $billRows[] = [
                'bill_id' => $billId,
                'order_id' => $orderId,
                'total_price' => $billTotal,
                'sale_off_percentage' => $salePercent,
                'sale_off_total_price' => $saleOffTotal,
                'user_id' => $d['user_id'],
                'vnp_txn_ref' => $txnRef,
                'payment_method' => $d['method'],
                'payment_confirmed_at' => $fmt($d['paid_at']),
                'created_at' => $fmt($d['paid_at']),
            ];
        }
        unset($drafts, $d);

        $insert = function (string $table, array $rows, int $size = 500): void {
            foreach (array_chunk($rows, $size) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        };

        $this->command->info('Inserting ' . count($orderRows) . ' illustrative orders (no inventory movements)...');
        $insert('orders', $orderRows);
        $insert('order_items', $itemRows);
        $insert('bills', $billRows);
        $insert('deliveries', $deliveryRows, 300);
        $insert('booking_tables', $bookingRows);
        unset($orderRows, $itemRows, $billRows, $deliveryRows, $bookingRows);

        $this->command->info('Seeding orders completed. Skipped orders: ' . $skipped);
        $this->command->info('Orders with sale-off discount: ' . $saleOffCount);
    }
}
