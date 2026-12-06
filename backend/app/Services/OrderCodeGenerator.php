<?php

namespace App\Services;

use Carbon\Carbon;
use App\Models\Bill;
use Illuminate\Support\Facades\DB;

class OrderCodeGenerator
{
    public function generateOrderId(?string $date = null, ?int $sequence = null): string
    {
        $datePart = Carbon::parse($date ?? now())->format('dmy');
        $sequence = max(1, (int) ($sequence ?? 1));

        return $datePart . str_pad($sequence, 3, '0', STR_PAD_LEFT);
    }

    public function generateDeliveryId(?string $date = null, ?int $sequence = null): string
    {
        $datePart = Carbon::parse($date ?? now())->format('dmy');
        $sequence = max(1, (int) ($sequence ?? 1));

        return $datePart . '2' . str_pad($sequence, 3, '0', STR_PAD_LEFT);
    }

    public function generateBookingId(?string $bookingDate = null, ?int $sequence = null): string
    {
        $datePart = Carbon::parse($bookingDate ?? now())->format('dmy');
        $sequence = max(1, (int) ($sequence ?? 1));

        return $datePart . '1' . str_pad($sequence, 3, '0', STR_PAD_LEFT);
    }

    public function generateBillId(string $orderType, string $relatedId): string
    {
        // Booking numbers count orders, while older invoices used the first table's
        // booking ID. These sequences can overlap after a multi-table booking.
        // All callers create the invoice in a transaction; share a lock across
        // checkout and both payment paths before allocating from the invoice IDs.
        DB::select('SELECT pg_advisory_xact_lock(6142027)');
        if (!Bill::whereKey($relatedId)->exists()) return $relatedId;

        $prefix = substr($relatedId, 0, -3);
        $sequence = (int) substr($relatedId, -3);
        do {
            $sequence++;
            if ($sequence > 999) throw new \RuntimeException('Invoice number range exhausted.');
            $candidate = $prefix . str_pad($sequence, 3, '0', STR_PAD_LEFT);
        } while (Bill::whereKey($candidate)->exists());

        return $candidate;
    }

    public function generateOrderStt(?int $sequence = null): string
    {
        $sequence = max(1, (int) ($sequence ?? 1));

        return str_pad($sequence, 3, '0', STR_PAD_LEFT);
    }

    public function generateBookingStt(?string $bookingDate = null, ?int $sequence = null): string
    {
        $datePart = Carbon::parse($bookingDate ?? now())->format('dmy');
        $sequence = max(1, (int) ($sequence ?? 1));

        return $datePart . '1' . str_pad($sequence, 3, '0', STR_PAD_LEFT);
    }
}
