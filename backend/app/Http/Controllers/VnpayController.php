<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\BookingTable;
use App\Models\OrderWorkflowEvent;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\OrderCodeGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VnpayController extends Controller
{
    public function createPaymentUrl(Request $request)
    {
        $request->validate([
            'order_id' => 'required|exists:orders,order_id',
            'use_sale_off' => 'sometimes|boolean',
        ]);

        $orderId = $request->input('order_id');

        // Lấy order để xác nhận có tồn tại và lấy subtotal_price
        $order = Order::with('user')->where('order_id', $orderId)->first();

        if (!$order) {
            return response()->json(['message' => \App\Support\PreferredLanguage::fromRequest($request) === 'en' ? 'Order not found.' : 'Không tìm thấy đơn hàng.'], 404);
        }

        if ($order->user_id !== $request->user()->user_id) {
            return response()->json(['message' => \App\Support\PreferredLanguage::fromRequest($request) === 'en' ? 'You are not authorized to access this order.' : 'Bạn không có quyền truy cập đơn hàng này.'], 403);
        }

        $existingBill = Bill::where('order_id', $orderId)->first();
        if ($existingBill?->payment_confirmed_at) {
            return response()->json([
                'message' => \App\Support\PreferredLanguage::fromRequest($request) === 'en'
                    ? 'This order has already been paid.'
                    : 'Đơn hàng này đã được thanh toán.',
                'code' => 'ORDER_ALREADY_PAID',
            ], 409);
        }
        if ($existingBill && !in_array(strtolower((string) $existingBill->payment_method), ['', 'unpaid', 'vnpay'], true)) {
            return response()->json([
                'message' => \App\Support\PreferredLanguage::fromRequest($request) === 'en'
                    ? 'This order uses an unsupported legacy payment method and cannot be charged again.'
                    : 'Đơn hàng dùng phương thức thanh toán cũ không còn hỗ trợ và không thể thu tiền lần nữa.',
                'code' => 'LEGACY_PAYMENT_METHOD',
            ], 409);
        }

        app(\App\Services\SellableDishService::class)->assertOrderSellable(
            $order, false, \App\Support\PreferredLanguage::fromRequest($request)
        );

        app(\App\Services\SeatingPlanner::class)->assertOrderSelection($order, \App\Support\PreferredLanguage::fromRequest($request));

        // Recheck the estimate at checkout start in case the customer waited after creating the booking.
        if ($order->order_type === 'booking_table') {
            $bookingToPay = $order->booking;
            $prepMinutes = $order->items()->exists() ? \App\Models\Delivery::preparationMinutesForOrder($order) : 0;
            if ($bookingToPay && $bookingToPay->startsAt()->lt(\App\Models\Delivery::earliestBookingArrivalForDateAt(now(), $bookingToPay->booking_date->toDateString(), $prepMinutes))) {
                return response()->json([
                    'message' => \App\Support\PreferredLanguage::fromRequest($request) === 'en'
                        ? "The booking does not leave enough time for its estimated preparation ({$prepMinutes} minutes). Choose a later arrival time."
                        : "Giờ đến chưa đủ thời gian chuẩn bị dự tính ({$prepMinutes} phút). Vui lòng chọn giờ muộn hơn.",
                ], 422);
            }
        }

        // Đơn ship hẹn giờ mà giờ nấu đã quá sát (khách để lâu mới thanh toán) thì chặn,
        // vì link VNPay sống 15 phút, tới lúc IPN về giờ nấu có thể đã qua.
        if ($order->order_type === 'delivery') {
            $order->loadMissing('delivery');
            if ($order->delivery && $order->delivery->isPreferredTimeTooClose(now())) {
                return response()->json([
                    'message' => \App\Support\PreferredLanguage::fromRequest($request) === 'en'
                        ? 'The requested delivery time is too soon for preparation. Please choose a later time.'
                        : 'Thời điểm giao hàng mong muốn đã quá gần, không đủ thời gian chuẩn bị. Vui lòng quay lại chọn lại thời điểm.',
                ], 422);
            }
        }

        // Trừ nháp kho trước khi tạo link VNPay: thiếu thì báo khách, chưa thu tiền.
        $stockCheck = \App\Models\Stock::checkOrder($order);
        if ($stockCheck) {
            return response()->json(\App\Models\Stock::shortagePayload($stockCheck), 422);
        }

        // Luôn tự xác thực sự kiện giảm giá ở server, không tin trực tiếp
        // giá trị use_sale_off từ client.
        $saleOffPercentage = null;
        if ($request->boolean('use_sale_off')) {
            $activeEvent = \App\Models\SaleOffEvent::getActiveEvent();
            if ($activeEvent) {
                $saleOffPercentage = (float) $activeEvent->sale_off_percentage;
            }
        }

        // Lưu tạm % giảm giá vào Order để IPN đọc lại — vì IPN là 1 request
        // hoàn toàn riêng biệt, không còn giữ giá trị use_sale_off của request này.
        $order->pending_sale_off_percentage = $saleOffPercentage;
        $order->save();

        $baseAmount = (float) $order->subtotal_price;
        $finalAmount = $saleOffPercentage !== null
            ? round($baseAmount * (1 - $saleOffPercentage / 100), 2)
            : $baseAmount;

        // ⚠️ KHÔNG tạo Bill ở đây nữa — chỉ lấy amount để validate
        // Bill sẽ được tạo khi VNPay IPN callback thành công
        $amount = (int) round($finalAmount);

        if ($amount < 1000) {
            return response()->json(['message' => \App\Support\PreferredLanguage::fromRequest($request) === 'en'
                ? 'The order amount must be at least 1,000 VND.'
                : 'Tổng tiền đơn hàng phải từ 1.000đ trở lên.'], 422);
        }

        $vnp_TmnCode    = config('vnpay.tmn_code');
        $vnp_HashSecret = config('vnpay.hash_secret');
        $vnp_Url        = config('vnpay.url');
        $vnp_ReturnUrl  = config('vnpay.return_url');

        // Dùng cùng một instant cho TxnRef và CreateDate để refund có thể
        // khôi phục chính xác vnp_TransactionDate theo payment CreateDate gốc.
        $paymentCreatedAt = now();
        // 🔑 Sử dụng order_id + timestamp làm TxnRef (không phải bill_id)
        // Bill ID sẽ được sinh khi IPN thành công
        $vnp_TxnRef     = $orderId . '_' . $paymentCreatedAt->timestamp;
        $vnp_Amount     = $amount * 100;
        $vnp_CreateDate = $paymentCreatedAt->format('YmdHis');
        $vnp_ExpireDate = $paymentCreatedAt->copy()->addMinutes(15)->format('YmdHis');
        $vnp_OrderInfo  = 'Thanh toan don hang ' . $orderId;

        // Lấy IP khách hàng
        $rawIp = $request->header('X-Forwarded-For') ?? $request->ip();
        $ip    = trim(explode(',', $rawIp)[0]);

        $inputData = [
            "vnp_Version"    => "2.1.0",
            "vnp_TmnCode"    => $vnp_TmnCode,
            "vnp_Amount"     => $vnp_Amount,
            "vnp_Command"    => "pay",
            "vnp_CreateDate" => $vnp_CreateDate,
            "vnp_CurrCode"   => "VND",
            "vnp_ExpireDate" => $vnp_ExpireDate,
            "vnp_IpAddr"     => $ip,
            "vnp_Locale"     => "vn",
            "vnp_OrderInfo"  => $vnp_OrderInfo,
            "vnp_OrderType"  => "other",
            "vnp_ReturnUrl"  => $vnp_ReturnUrl,
            "vnp_TxnRef"     => $vnp_TxnRef,
        ];

        $bankCode = $request->input('bankCode');
        if (!empty($bankCode)) {
            $inputData['vnp_BankCode'] = $bankCode;
        }

        ksort($inputData);

        $i        = 0;
        $hashData = "";
        $query    = "";

        foreach ($inputData as $key => $value) {
            if ($value !== '' && $value !== null) {
                if ($i == 1) {
                    $hashData .= '&' . urlencode($key) . "=" . urlencode($value);
                } else {
                    $hashData .= urlencode($key) . "=" . urlencode($value);
                    $i = 1;
                }
                $query .= urlencode($key) . "=" . urlencode($value) . '&';
            }
        }

        $vnpSecureHash = hash_hmac('sha512', $hashData, $vnp_HashSecret);
        $paymentUrl    = $vnp_Url . "?" . $query . 'vnp_SecureHash=' . $vnpSecureHash;

        Log::info('VNPay payment URL created', [
            'order_id' => $orderId,
            'amount' => $amount,
            'txn_ref' => $vnp_TxnRef,
            'transaction_date' => $vnp_CreateDate,
        ]);

        return response()->json(['payment_url' => $paymentUrl]);
    }

    public function vnpayReturn(Request $request)
    {
        Log::info('vnpayReturn called', ['host' => $request->getHost()]);

        $result = $this->verifyAndGetResult($request);
        $vnp_TxnRef = $result['data']['vnp_TxnRef'] ?? '';
        if (str_starts_with($vnp_TxnRef, 'RF')) {
            $checkout = app(\App\Services\SandboxRejectionCheckout::class);
            $id = $result['is_valid_signature'] && $this->matchesMerchant($result['data']) ? $checkout->settle($request, $result['data']) : null;
            return redirect()->away($checkout->cancellationResultUrl($id));
        }
        if (str_starts_with($vnp_TxnRef, 'RJ')) {
            $checkout = app(\App\Services\SandboxRejectionCheckout::class);
            $id = $result['is_valid_signature'] && $this->matchesMerchant($result['data']) ? $checkout->settle($request, $result['data']) : null;
            return redirect()->away($checkout->resultUrl($id));
        }
        $vnp_OrderInfo = (string) ($result['data']['vnp_OrderInfo'] ?? '');
        $isRefund = str_contains(strtolower($vnp_OrderInfo), 'hoan tien');
        $localSettlementRejected = false;

        if ($this->localReturnSettlementEnabled($request) && !$isRefund && $result['is_success']) {
            if (!$result['is_valid_signature'] || !$this->matchesMerchant($result['data'])) {
                $localSettlementRejected = true;
            } else {
                $settlement = $this->settleSuccessfulPayment($result['data'], false);
                $settlementCode = (string) ($settlement->getData(true)['RspCode'] ?? '99');
                $localSettlementRejected = !in_array($settlementCode, ['00', '02'], true);
            }
        }

        $orderId    = $this->extractOrderIdFromTxnRef($vnp_TxnRef);

        if (!$orderId) {
            Log::warning('vnpayReturn invalid TxnRef format', ['txn_ref' => $vnp_TxnRef]);
        }

        // Lấy Bill liên quan (sẽ được IPN tạo nếu thành công)
        $bill = null;
        $billId = null;
        $orderType = 'delivery'; // default

        if ($orderId) {
            $order = Order::where('order_id', $orderId)->first();
            $orderType = $order?->order_type ?? 'delivery';
            $bill = Bill::with('order')->where('order_id', $orderId)->latest()->first();
            $billId = $bill?->bill_id;
            $orderType = $bill?->order?->order_type ?? $orderType;
        }

        $frontendUrl  = config('app.frontend_url', 'http://localhost:5173');
        $status       = $result['is_success'] && !$localSettlementRejected ? 'success' : 'failed';
        $responseCode = $result['data']['vnp_ResponseCode'] ?? '99';
        if ($isRefund) {
            // A redirect from the legacy checkout URL is never evidence of a refund in this demo.
            $status = 'pending';
        }

        Log::info('vnpayReturn redirect', [
            'bill_id'       => $billId,
            'order_id'      => $orderId,
            'status'        => $status,
            'response_code' => $responseCode,
            'is_refund'     => $isRefund,
        ]);

        // ALWAYS include order_id in redirect when available so frontend can poll
        $orderIdParam = $orderId ? "&order_id={$orderId}" : '';

        if ($isRefund) {
            // A legacy redirect cannot confirm a refund; show the persisted request lifecycle instead.
            return redirect()->away("{$frontendUrl}/profile/refunds");
        }

        return redirect()->away(
            "{$frontendUrl}/payment-result?bill_id={$billId}&status={$status}&code={$responseCode}&order_type={$orderType}{$orderIdParam}"
        );
    }

    /**
     * VNPAY gọi server-to-server để xác nhận giao dịch.
     * Đây là NGUỒN DUY NHẤT được tin tưởng để cập nhật trạng thái thanh toán.
     * 
     * ✅ NEW FLOW:
     * - Nếu Bill chưa tồn tại, tạo Bill mới (khi VNPay thành công)
     * - Sau đó cập nhật payment_method + status
     */
    public function vnpayIpn(Request $request)
    {
        $result = $this->verifyAndGetResult($request);
        if (!$result['is_valid_signature'] || !$this->matchesMerchant($result['data'])) {
            Log::warning('VNPay IPN rejected by signature or merchant check', [
                'txn_ref' => $result['data']['vnp_TxnRef'] ?? null,
            ]);
            return response()->json(['RspCode' => '97', 'Message' => 'Invalid signature or merchant']);
        }

        $data = $result['data'];
        if (str_starts_with((string) ($data['vnp_TxnRef'] ?? ''), 'RF')) {
            $id = app(\App\Services\SandboxRejectionCheckout::class)->settle($request, $data);
            return response()->json(['RspCode'=>$id ? '00' : '04', 'Message'=>$id ? 'Sandbox cancellation checkout recorded' : 'Checkout not found or amount mismatch']);
        }
        if (str_starts_with((string) ($data['vnp_TxnRef'] ?? ''), 'RJ')) {
            $id = app(\App\Services\SandboxRejectionCheckout::class)->settle($request, $data);
            return response()->json(['RspCode'=>$id ? '00' : '04', 'Message'=>$id ? 'Sandbox rejection checkout recorded' : 'Checkout not found or amount mismatch']);
        }
        if (($data['vnp_ResponseCode'] ?? '') !== '00' || ($data['vnp_TransactionStatus'] ?? '') !== '00') {
            return response()->json(['RspCode' => '00', 'Message' => 'Payment was not successful']);
        }

        if (str_contains(strtolower((string) ($data['vnp_OrderInfo'] ?? '')), 'hoan tien')) {
            // This demo never treats a callback as confirmation of a real refund.
            Log::warning('VNPay refund callback acknowledged; refund remains demo-pending', [
                'txn_ref' => $data['vnp_TxnRef'] ?? null,
            ]);
            return response()->json(['RspCode' => '00', 'Message' => 'Refund remains pending demo confirmation']);
        }

        return $this->settleSuccessfulPayment($data, true);
    }

    private function localReturnSettlementEnabled(Request $request): bool
    {
        return config('app.env') === 'local'
            && (bool) config('vnpay.local_return_settlement')
            && in_array($request->getHost(), ['localhost', '127.0.0.1'], true);
    }

    private function matchesMerchant(array $data): bool
    {
        $expected = trim((string) config('vnpay.tmn_code'));
        $received = trim((string) ($data['vnp_TmnCode'] ?? ''));
        return $expected !== '' && $received !== '' && hash_equals($expected, $received);
    }

    /** Shared, idempotent settlement used by IPN and explicitly enabled local browser returns. */
    private function settleSuccessfulPayment(array $data, bool $allowOrphanTransfer)
    {
        if (($data['vnp_ResponseCode'] ?? '') !== '00' || ($data['vnp_TransactionStatus'] ?? '') !== '00') {
            return response()->json(['RspCode' => '00', 'Message' => 'Payment was not successful']);
        }
        if (!$this->matchesMerchant($data)) {
            return response()->json(['RspCode' => '97', 'Message' => 'Merchant mismatch']);
        }

        $txnRef = (string) ($data['vnp_TxnRef'] ?? '');
        $orderId = $this->extractOrderIdFromTxnRef($txnRef);
        if (!$orderId || ($data['vnp_OrderInfo'] ?? '') !== 'Thanh toan don hang ' . $orderId) {
            return response()->json(['RspCode' => '01', 'Message' => 'Payment reference mismatch']);
        }
        if (!preg_match('/^' . preg_quote($orderId, '/') . '_(\d{10})$/', $txnRef, $matches)) {
            return response()->json(['RspCode' => '01', 'Message' => 'Payment attempt format is invalid']);
        }
        $attemptTimestamp = (int) $matches[1];
        if ($attemptTimestamp > now()->timestamp + 120 || $attemptTimestamp < now()->timestamp - 17 * 60) {
            return response()->json(['RspCode' => '01', 'Message' => 'Payment attempt has expired']);
        }

        $rawAmount = (string) ($data['vnp_Amount'] ?? '');
        if (!preg_match('/^\d+$/', $rawAmount) || ((int) $rawAmount % 100) !== 0) {
            return response()->json(['RspCode' => '04', 'Message' => 'Invalid payment amount']);
        }
        $vndAmount = intdiv((int) $rawAmount, 100);
        $order = Order::where('order_id', $orderId)->first();
        if (!$order) {
            return response()->json(['RspCode' => '01', 'Message' => 'Order not found']);
        }
        $saleOffPercentage = $order->pending_sale_off_percentage !== null
            ? (float) $order->pending_sale_off_percentage
            : null;
        $expectedAmount = $saleOffPercentage !== null
            ? round((float) $order->subtotal_price * (1 - $saleOffPercentage / 100), 2)
            : (float) $order->subtotal_price;
        if ($vndAmount !== (int) round($expectedAmount)) {
            return response()->json(['RspCode' => '04', 'Message' => 'Payment amount mismatch']);
        }

        try {
            return DB::transaction(function () use ($orderId, $vndAmount, $data, $txnRef) {
                $order = Order::where('order_id', $orderId)->lockForUpdate()->first();
                if (!$order) return response()->json(['RspCode' => '01', 'Message' => 'Order not found']);
                $order->load('user', 'delivery', 'booking');

                if ($order->order_type === 'delivery') {
                    $record = \App\Models\Delivery::where('order_id', $orderId)->lockForUpdate()->first();
                    $order->setRelation('delivery', $record);
                } else {
                    $record = BookingTable::where('order_id', $orderId)->lockForUpdate()->first();
                    $order->setRelation('booking', $record);
                }
                [$record, $paidField] = $this->resolveOrderRecord($order);
                if (!$record) return response()->json(['RspCode' => '01', 'Message' => 'Order record not found']);
                if (in_array($record->{$paidField}, ['paid', 'refund_pending', 'refunded'], true)) {
                    return response()->json(['RspCode' => '02', 'Message' => 'Order already confirmed']);
                }

                $bill = Bill::where('order_id', $orderId)->lockForUpdate()->first();
                if (!$bill) $bill = $this->createBillForOrder($order, $vndAmount, $txnRef);
                // The bill may have been created before the VNPay callback. Always
                // persist the exact confirmed attempt reference used for refunds.
                $bill->vnp_txn_ref = $txnRef;
                $bill->save();
                $processed = $this->processPaymentConfirmation(
                    $bill->bill_id,
                    $vndAmount,
                    (string) ($data['vnp_TransactionNo'] ?? ''),
                    (string) ($data['vnp_PayDate'] ?? '')
                );
                if (!$processed) throw new \RuntimeException('Payment confirmation could not be applied.');

                Log::info('VNPay payment settlement completed', ['bill_id' => $bill->bill_id, 'order_id' => $orderId]);
                return response()->json(['RspCode' => '00', 'Message' => 'Confirm Success']);
            });
        } catch (\Throwable $e) {
            Log::error('VNPay payment settlement failed', ['order_id' => $orderId, 'error' => $e->getMessage()]);
            return response()->json(['RspCode' => '99', 'Message' => 'Unknown error']);
        }
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    private function processPaymentConfirmation($billId, $vnpAmount, string $transactionNo, string $payDate): bool
    {
        $bill = Bill::with('order.user')->where('bill_id', $billId)->lockForUpdate()->first();
        if (!$bill || !$bill->order) {
            return false;
        }

        $order = $bill->order;
        $saleOffPercentage = $order->pending_sale_off_percentage !== null
            ? (float) $order->pending_sale_off_percentage
            : null;

        // Số tiền đúng ra phải thu — dựa trên subtotal gốc, có áp giảm giá sự kiện hay không
        $expectedAmount = $saleOffPercentage !== null
            ? round((float) $order->subtotal_price * (1 - $saleOffPercentage / 100), 2)
            : (float) $order->subtotal_price;

        // VNPAY receives an integer VND amount: compare against the same rounding
        // rule used when creating the payment URL, and reject both under- and overpayment.
        $expectedVnpAmount = (int) round($expectedAmount);
        if (abs((float) $vnpAmount - round((float) $vnpAmount)) > 0.001
            || (int) round((float) $vnpAmount) !== $expectedVnpAmount) {
            return false;
        }

        if ($transactionNo !== '') $bill->vnp_transaction_no = $transactionNo;
        if ($payDate !== '') {
            try { $bill->vnp_paid_at = \Carbon\Carbon::createFromFormat('YmdHis', $payDate); }
            catch (\Throwable) { /* Keep provider data optional if it is malformed. */ }
        }
        $bill->save();

        if ($saleOffPercentage !== null) {
            $bill->sale_off_percentage = $saleOffPercentage;
            $bill->sale_off_total_price = $expectedAmount;
        }

        // Cập nhật lại total_price nếu có giảm giá từ VNPay (hoặc từ sự kiện sale-off)
        if (abs((float) $bill->total_price - (float) $vnpAmount) > 0.01) {
            $bill->total_price = $vnpAmount;
        }

        if ($order->order_type === 'delivery' && $order->delivery?->preferred_delivery_time) {
            $delivery = $order->delivery;
            $prep = \App\Models\Delivery::preparationMinutesForOrder($order);
            if (\App\Models\Delivery::isPreferredArrivalTooEarly(
                $delivery->preferred_delivery_time,
                (int) ($delivery->estimated_duration_minutes ?? 0),
                now(),
                $prep
            )) {
                Log::warning('VNPay payment arrived too late for the requested delivery estimate', ['order_id' => $order->order_id]);
                $this->markRefundPending($order, $bill, 'Requested delivery window elapsed before payment confirmation.');
                return true;
            }
        }

        [$record, $paidField, $statusField, $nextStatus] = $this->resolveOrderRecord($bill->order);

        if (!$record || $record->{$paidField} === 'paid') {
            return true; // Consider it success if already paid
        }

        try {
            if ($order->order_type === 'booking_table') {
                $booking = $order->booking;
                if ($booking && $order->items()->exists()) {
                    $prep = \App\Models\Delivery::preparationMinutesForOrder($order);
                    $arrival = $booking->startsAt();
                    if ($arrival->lt(\App\Models\Delivery::earliestBookingArrivalForDateAt(now(), $booking->booking_date->toDateString(), $prep))) {
                        Log::warning('VNPay payment arrived too late for booking preorder preparation', ['order_id' => $order->order_id]);
                        $this->markRefundPending($order, $bill, 'Preordered dishes cannot be prepared before the selected arrival time.');
                        return true;
                    }
                }
            }

            try {
                app(\App\Services\SellableDishService::class)->assertOrderSellable($order, true, 'vi');
            } catch (\Illuminate\Validation\ValidationException $e) {
                Log::warning('VNPay payment arrived after the dish lost its published recipe.', ['order_id' => $order->order_id]);
                $this->markRefundPending($order, $bill, 'The dish recipe is no longer published.');
                return true;
            }

            // Payment records a request awaiting approval. Only Admin acceptance reserves ingredients.
            if ($shortage = \App\Models\Stock::checkOrder($order)) {
                throw new \App\Exceptions\StockUnavailableException($shortage['out_of_stock']);
            }
            if ($order->order_type === 'delivery' && $order->delivery) {
                $order->delivery->setRelation('order', $order);
                $order->delivery->applyCookingSchedule(now());
            }
            $record->{$paidField}   = 'paid';
            $record->{$statusField} = $nextStatus;
            $record->save();

            // Đơn đặt nhiều bàn: $record chỉ là 1 dòng (hasOne), phải cập nhật mọi dòng bàn của đơn
            if ($order->order_type === 'booking_table') {
                \App\Models\BookingTable::where('order_id', $order->order_id)->update([
                    'B_payment_status' => 'paid',
                    'booking_status'   => 'Waiting_approval',
                    'preparation_estimated_at' => $order->items()->exists()
                        ? $order->booking?->startsAt()->subMinutes(\App\Models\Delivery::preparationMinutesForOrder($order))
                        : null,
                ]);
            }

            $bill->payment_method = 'vnpay';
            $bill->save();

            // Dọn cờ tạm sau khi đã ghi nhận xong vào Bill
            $order->pending_sale_off_percentage = null;
            $order->save();

            $this->recordPaymentStats($bill, $bill->order);
            $bill->payment_confirmed_at = now();
            $bill->save();

            if ($order->order_type === 'delivery' && $order->delivery) {
                $delivery = $order->delivery;
                $scheduled = (bool) $delivery->preferred_delivery_time;
                foreach (User::where('role', 'admin')->get() as $admin) {
                    $english = $admin->preferred_language === 'en';
                    UserNotification::firstOrCreate(
                        ['event_key' => 'delivery-paid-review:' . $delivery->delivery_id . ':' . $admin->user_id],
                        [
                            'user_id' => $admin->user_id,
                            'type' => 'delivery_review_ready',
                            'title' => $english ? 'Delivery order awaits review' : 'Đơn đặt ship đang chờ duyệt',
                            'message' => $scheduled
                                ? ($english ? "Delivery invoice {$bill->bill_id} has been paid and is waiting for review. Its estimated kitchen time is {$delivery->preparation_estimated_at?->format('H:i d/m/Y')}."
                                    : "Đơn đặt ship {$bill->bill_id} đã thanh toán và đang chờ duyệt. Giờ nấu dự kiến là {$delivery->preparation_estimated_at?->format('H:i d/m/Y')}.")
                                : ($english ? "Delivery invoice {$bill->bill_id} has been paid and can be reviewed now."
                                    : "Có đơn đặt ship {$bill->bill_id} có thể duyệt ngay."),
                        ]
                    );
                }
            }

            return true;
        } catch (\App\Exceptions\StockUnavailableException $e) {
            Log::critical('VNPay stock reservation failed after charge.', ['bill_id' => $billId, 'order_id' => $order->order_id, 'issues' => $e->issues]);
            $this->markRefundPending($order, $bill, 'Insufficient approved ingredient stock after payment.');
            return true;
        } catch (\Throwable $e) {
            Log::error('VNPay payment update failed', [
                'bill_id' => $billId,
                'error'   => $e->getMessage(),
            ]);
            return false;
        }
    }

    private function markRefundPending(Order $order, Bill $bill, string $reason): void
    {
        if ($order->order_type === 'booking_table') {
            \App\Models\BookingTable::where('order_id', $order->order_id)->update([
                'booking_status' => 'Rejected',
                'B_payment_status' => 'refund_pending',
            ]);
        } else {
            \App\Models\Delivery::where('order_id', $order->order_id)->update([
                'delivery_status' => 'cancelled',
                'D_payment_status' => 'refund_pending',
                'rejection_reason' => $reason,
            ]);
        }
        $bill->payment_method = 'vnpay';
        $bill->save();
        if ($order->user_id) {
            $english = $order->user?->preferred_language === 'en';
            $reasonKey = match ($reason) {
                'Requested delivery window elapsed before payment confirmation.' => 'delivery_time_expired',
                'Preordered dishes cannot be prepared before the selected arrival time.' => 'booking_prep_deadline',
                'The dish recipe is no longer published.' => 'recipe_not_published',
                'The recipe cannot be reserved from approved inventory.' => 'recipe_unavailable',
                default => 'ingredient_shortage',
            };
            $reasonLabels = [
                'delivery_time_expired' => ['vi' => 'Giờ giao đã chọn không còn đủ thời gian chuẩn bị sau khi thanh toán được xác nhận.', 'en' => 'The selected delivery window no longer allows enough preparation time after payment confirmation.'],
                'booking_prep_deadline' => ['vi' => 'Món đặt trước không còn đủ thời gian chuẩn bị trước giờ khách đến.', 'en' => 'There is no longer enough time to prepare the preorder before the guest arrival time.'],
                'recipe_not_published' => ['vi' => 'Món không còn phiên bản công thức được duyệt và công bố để bán.', 'en' => 'The dish no longer has an approved published recipe version for sale.'],
                'recipe_unavailable' => ['vi' => 'Công thức chưa thể giữ nguyên liệu đã duyệt.', 'en' => 'The approved recipe ingredients could not be reserved.'],
                'ingredient_shortage' => ['vi' => 'Nguyên liệu đã duyệt không đủ sau khi thanh toán.', 'en' => 'Approved ingredient stock was insufficient after payment.'],
            ];
            RefundRequest::firstOrCreate(
                ['idempotency_key' => 'payment-failure-refund:' . $order->order_id],
                [
                    'order_id' => $order->order_id,
                    'user_id' => $order->user_id,
                    'refund_method' => 'vnpay',
                    'status' => 'pending',
                    'amount' => round((float) ($bill->sale_off_total_price ?? $bill->total_price), 2),
                    'customer_cancelled' => false,
                    'source_payment_method' => 'vnpay',
                    'request_reason' => $reasonLabels[$reasonKey][$english ? 'en' : 'vi'],
                    'requested_by' => $order->user_id,
                    'requested_at' => now(),
                ],
            );
        }
    }

    /**
     * Verify chữ ký VNPAY — build hashData theo đúng chuẩn code mẫu (urlencode thủ công).
     */
    private function verifyAndGetResult(Request $request): array
    {
        $vnp_HashSecret = trim((string) config('vnpay.hash_secret'));

        // Chỉ lấy các param bắt đầu bằng "vnp_" — giống code mẫu IPN VNPAY
        // Tránh trường hợp URL có thêm param lạ làm sai hash
        $inputData = [];
        foreach ($request->query() as $key => $value) {
            if (str_starts_with($key, 'vnp_')) {
                $inputData[$key] = $value;
            }
        }

        $vnp_SecureHash = $inputData['vnp_SecureHash'] ?? '';
        unset($inputData['vnp_SecureHash'], $inputData['vnp_SecureHashType']);

        // ---- Build hashData theo đúng chuẩn code mẫu VNPAY ----
        ksort($inputData);

        $i        = 0;
        $hashData = "";

        foreach ($inputData as $key => $value) {
            if ($value !== '' && $value !== null) {
                if ($i == 1) {
                    $hashData .= '&' . urlencode($key) . "=" . urlencode($value);
                } else {
                    $hashData .= urlencode($key) . "=" . urlencode($value);
                    $i = 1;
                }
            }
        }
        // --------------------------------------------------------

        $secureHash = $vnp_HashSecret === '' ? '' : hash_hmac('sha512', $hashData, $vnp_HashSecret);
        $isValidSignature = $secureHash !== '' && $vnp_SecureHash !== '' && hash_equals($secureHash, $vnp_SecureHash);

        // Theo code mẫu IPN VNPAY: phải check CẢ HAI ResponseCode VÀ TransactionStatus đều là '00'
        $isSuccess = $isValidSignature
            && (($inputData['vnp_ResponseCode']     ?? '') === '00')
            && (($inputData['vnp_TransactionStatus'] ?? '') === '00');

        return [
            'is_valid_signature' => $isValidSignature,
            'is_success'         => $isSuccess,
            'data'               => $inputData,
        ];
    }

    /**
     * Trích xuất order_id từ vnp_TxnRef (format: "{orderId}_{timestamp}").
     * Trả về null nếu format không hợp lệ.
     */
    private function extractOrderIdFromTxnRef(string $vnpTxnRef): ?string
    {
        if ($vnpTxnRef === '') {
            return null;
        }

        // Format: "{orderId}_{timestamp}"
        $lastUnderscore = strrpos($vnpTxnRef, '_');
        if ($lastUnderscore === false) {
            return null;
        }

        $orderId = substr($vnpTxnRef, 0, $lastUnderscore);

        if (empty($orderId)) {
            return null;
        }

        return $orderId;
    }

    /**
     * Trích xuất bill_id từ vnp_TxnRef (format: "{billId}_{timestamp}").
     * Trả về null nếu format không hợp lệ — tránh update nhầm record
     * khi có request giả mạo hoặc dữ liệu bất thường.
     * 
     * ⚠️ DEPRECATED: Dùng extractOrderIdFromTxnRef thay vì.
     */
    private function extractBillId(string $vnpTxnRef): ?string
    {
        if ($vnpTxnRef === '') {
            return null;
        }

        // Format: "{billId}_{timestamp}" — billId là string alphanumeric (dmy + seq)
        $lastUnderscore = strrpos($vnpTxnRef, '_');
        if ($lastUnderscore === false) {
            return null;
        }

        $billId = substr($vnpTxnRef, 0, $lastUnderscore);

        if (empty($billId)) {
            return null;
        }

        return $billId;
    }

    /**
     * 🔑 Tạo Bill mới từ Order khi VNPay callback thành công.
     * Gọi trigger fn_apply_administrator_free_bill để có giá cuối cùng.
     * 
     * @param Order $order
     * @param float $vnpAmount - Số tiền thanh toán từ VNPay
     * @param string $vnp_TxnRef - Transaction reference để lưu
     * @return Bill
     */
    private function createBillForOrder($order, $vnpAmount, $vnp_TxnRef): Bill
    {
        $generator = new OrderCodeGenerator();
        $relatedId = $order->order_id;
        if ($order->isDelivery()) {
            $relatedId = $order->delivery?->delivery_id ?? $relatedId;
        } elseif ($order->booking) {
            $relatedId = $order->booking?->booking_id ?? $relatedId;
        }
        $billId = $generator->generateBillId($order->order_type, $relatedId);

        $bill = Bill::create([
            'bill_id'        => $billId,
            'order_id'       => $order->order_id,
            'user_id'        => $order->user_id,
            'total_price'    => $order->subtotal_price, // trigger sẽ ghi đè nếu là admin
            'payment_method' => null, // cập nhật ở processPaymentConfirmation
            'vnp_txn_ref'    => $vnp_TxnRef,
        ]);

        return $bill->fresh(); // lấy giá trị sau trigger
    }
    
    private function recordPaymentStats(Bill $bill, $order): void
    {
        $amountPaid = (float) $bill->total_price;      
        $user = $order->user;

        if (!$user) {
            Log::warning('VNPay IPN: order has no user, skip customer statistics', [
                'bill_id' => $bill->bill_id,
            ]);
            return;
        }

        $stats = $user->getOrCreateStatistics();
        $stats->incrementTotalOrders();
        $stats->addSpent($amountPaid);

        if ($order->order_type === 'booking_table') {
            $stats->booking_orders += 1;
        } else {
            $stats->delivery_orders += 1;
        }

        $stats->save();
    }

    /**
     * Trả về [record, paidField, statusField, nextStatus] tuỳ delivery hay booking.
     */
    private function resolveOrderRecord($order): array
    {
        if ($order->isDelivery()) {
            return [
                $order->delivery,
                'D_payment_status',
                'delivery_status',
                'waiting_approval',
            ];
        }

        return [
            $order->booking,
            'B_payment_status',
            'booking_status',
            'waiting_approval',
        ];
    }
}
