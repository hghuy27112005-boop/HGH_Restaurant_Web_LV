<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\RefundRequest;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class VnpayRefundService
{
    /** Submit a full refund and trust only a valid signed VNPAY response. */
    public function requestFullRefund(Bill $bill, RefundRequest $refund, User $actor, string $ip): array
    {
        $merchant = trim((string) config('vnpay.tmn_code'));
        $secret = trim((string) config('vnpay.hash_secret'));
        $apiUrl = trim((string) config('vnpay.api_url'));
        $txnRef = trim((string) $bill->vnp_txn_ref);
        $providerTransactionNo = trim((string) $bill->vnp_transaction_no);
        $paidAt = $bill->vnp_paid_at;
        $amount = (int) round((float) $refund->amount);

        if ($merchant === '' || $secret === '' || $apiUrl === '' || !$paidAt
            || !preg_match('/^\d{1,15}$/', $providerTransactionNo)
            || !preg_match('/^[A-Za-z0-9_-]{1,100}$/', $txnRef)
            || $amount < 1 || $amount > (int) round((float) ($bill->sale_off_total_price ?? $bill->total_price))) {
            return ['confirmed' => false, 'unavailable' => true, 'code' => 'vnpay_refund_configuration_incomplete'];
        }

        $requestDate = now()->format('YmdHis');
        $requestId = 'RF' . $refund->refund_request_id . '-' . $refund->requested_at->format('Ymd');
        $amountMinor = (string) ($amount * 100);
        $transactionDate = $paidAt->format('YmdHis');
        $createBy = Str::limit(trim((string) ($actor->username ?: $actor->getKey())), 245, '');
        $serverIp = trim((string) config('vnpay.api_ip')) ?: trim($ip) ?: trim((string) ($_SERVER['SERVER_ADDR'] ?? ''));
        if ($serverIp === '' && app()->environment('local', 'testing')) $serverIp = '127.0.0.1';
        if ($serverIp === '') return ['confirmed' => false, 'unavailable' => true, 'code' => 'vnpay_refund_server_ip_missing'];

        $fields = [
            'vnp_RequestId' => $requestId,
            'vnp_Version' => (string) config('vnpay.version', '2.1.0'),
            'vnp_Command' => 'refund',
            'vnp_TmnCode' => $merchant,
            'vnp_TransactionType' => '02',
            'vnp_TxnRef' => $txnRef,
            'vnp_Amount' => $amountMinor,
            'vnp_TransactionNo' => $providerTransactionNo,
            'vnp_TransactionDate' => $transactionDate,
            'vnp_CreateBy' => $createBy,
            'vnp_CreateDate' => $requestDate,
            'vnp_IpAddr' => $serverIp,
            'vnp_OrderInfo' => 'Refund order ' . $refund->order_id,
        ];
        $fields['vnp_SecureHash'] = hash_hmac('sha512', implode('|', [
            $fields['vnp_RequestId'], $fields['vnp_Version'], $fields['vnp_Command'], $fields['vnp_TmnCode'],
            $fields['vnp_TransactionType'], $fields['vnp_TxnRef'], $fields['vnp_Amount'], $fields['vnp_TransactionNo'],
            $fields['vnp_TransactionDate'], $fields['vnp_CreateBy'], $fields['vnp_CreateDate'], $fields['vnp_IpAddr'],
            $fields['vnp_OrderInfo'],
        ]), $secret);

        try {
            $response = Http::acceptJson()->asJson()->timeout(15)->post($apiUrl, $fields);
        } catch (ConnectionException $exception) {
            return ['confirmed' => false, 'unavailable' => true, 'code' => 'vnpay_refund_response_unavailable'];
        }

        $payload = $response->json();
        if (!$response->successful() || !is_array($payload) || !$this->hasValidResponseSignature($payload, $secret)
            || (string) ($payload['vnp_Command'] ?? '') !== 'refund'
            || !hash_equals($merchant, trim((string) ($payload['vnp_TmnCode'] ?? '')))
            || !hash_equals($txnRef, trim((string) ($payload['vnp_TxnRef'] ?? '')))
            || (string) ($payload['vnp_Amount'] ?? '') !== $amountMinor
            || (string) ($payload['vnp_TransactionType'] ?? '') !== '02') {
            return ['confirmed' => false, 'unavailable' => true, 'code' => 'vnpay_refund_response_unverified'];
        }

        $code = (string) ($payload['vnp_ResponseCode'] ?? '');
        $transactionStatus = (string) ($payload['vnp_TransactionStatus'] ?? '');
        if ($code === '00' && in_array($transactionStatus, ['00', '05', '06'], true)) {
            return [
                'confirmed' => true,
                'provider_reference' => (string) ($payload['vnp_TransactionNo'] ?? ''),
                'provider_response_id' => (string) ($payload['vnp_ResponseId'] ?? ''),
                'transaction_status' => $transactionStatus,
            ];
        }

        if (in_array($code, ['02', '03', '91', '95', '97'], true) || $transactionStatus === '09') {
            return [
                'confirmed' => false,
                'rejected' => true,
                'failure_reason' => Str::limit(trim((string) ($payload['vnp_Message'] ?? 'VNPAY rejected the refund request.')), 500, ''),
                'provider_response_id' => (string) ($payload['vnp_ResponseId'] ?? ''),
            ];
        }

        // Duplicate (94), timeout-like and in-progress responses need reconciliation;
        // they do not prove that the refund reached the customer's bank.
        return ['confirmed' => false, 'unavailable' => true, 'code' => 'vnpay_refund_not_final'];
    }

    private function hasValidResponseSignature(array $payload, string $secret): bool
    {
        $received = strtolower(trim((string) ($payload['vnp_SecureHash'] ?? '')));
        if ($received === '') return false;

        $fields = [
            'vnp_ResponseId', 'vnp_Command', 'vnp_ResponseCode', 'vnp_Message', 'vnp_TmnCode',
            'vnp_TxnRef', 'vnp_Amount', 'vnp_BankCode', 'vnp_PayDate', 'vnp_TransactionNo',
            'vnp_TransactionType', 'vnp_TransactionStatus', 'vnp_OrderInfo', 'vnp_PromotionCode', 'vnp_PromotionAmount',
        ];
        $values = array_map(fn (string $field) => (string) ($payload[$field] ?? ''), $fields);
        $expected = strtolower(hash_hmac('sha512', implode('|', $values), $secret));
        return hash_equals($expected, $received);
    }
}
