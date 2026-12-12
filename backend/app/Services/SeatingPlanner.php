<?php

namespace App\Services;

use App\Models\RestaurantTable;
use App\Models\BookingTable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SeatingPlanner
{
    public static function hasRedundantTable(array $capacities, int $guests): bool
    {
        return count($capacities) > 1 && array_sum($capacities) - min($capacities) >= $guests;
    }

    public function assertOrderSelection(\App\Models\Order $order, string $lang): void
    {
        if ($order->order_type === 'booking_table' && $order->guest_count !== null) {
            $bookings = $order->bookings()->get();
            $first = $bookings->first();
            $this->assertEfficientSelection($bookings->pluck('table_number')->all(), [
                'guest_count' => $order->guest_count, 'together' => $order->seating_together,
                'date' => $first?->booking_date?->format('Y-m-d'), 'start_time' => substr((string) $first?->start_time, 0, 5),
                'end_time' => substr((string) $first?->end_time, 0, 5), 'order_id' => $order->order_id,
            ], $lang);
        }
    }

    public function occupied(string $date, string $start, string $end, ?string $exclude = null): array
    {
        $base = fn () => DB::table('booking_tables')->whereDate('booking_date', $date)
            ->whereNotIn('booking_status', BookingTable::persistedStatuses([
                'cancelled', 'converted_to_delivery', 'compensated', 'completed', 'guest_left', 'no_show', 'rejected',
            ]))->when($exclude, fn ($query) => $query->where('order_id', '!=', $exclude))
            ->where('start_time', '<', $end)->where('end_time', '>', $start);
        $stableNumbers = $base()->whereNotNull('booking_tables.restaurant_table_id')
            ->join('restaurant_tables as rt', 'rt.restaurant_table_id', '=', 'booking_tables.restaurant_table_id')
            ->where('rt.is_active', true)->pluck('rt.table_number');
        $legacyNumbers = $base()->whereNull('booking_tables.restaurant_table_id')
            ->whereIn('booking_tables.table_number', RestaurantTable::where('is_active', true)->select('table_number'))
            ->pluck('booking_tables.table_number');
        return $stableNumbers->merge($legacyNumbers)->map(fn ($number) => (int) $number)->unique()->values()->all();
    }

    public function sameArea(Collection $tables): bool
    {
        if ($tables->contains(fn ($table) => $table->floor === null || !$table->zone_code)) return false;
        return $tables->map(fn ($table) => $table->floor . ':' . $table->zone_code)->unique()->count() === 1;
    }

    public function assertSelection(array $numbers, int $guests, bool $together, string $lang = 'vi', bool $lock = false, ?int $requiredFloor = null): Collection
    {
        $query = RestaurantTable::where('is_active', true)->with('tableType')->whereIn('table_number', $numbers)->orderBy('table_number');
        if ($lock) $query->lockForUpdate();
        $tables = $query->get();
        $valid = count($numbers) >= 1 && count($numbers) <= 3 && count(array_unique($numbers)) === count($numbers)
            && $tables->count() === count($numbers) && $guests >= 1 && $guests <= 40
            && $tables->sum(fn ($table) => $table->tableType?->capacity ?? 0) >= $guests
            && ($requiredFloor === null || $tables->every(fn ($table) => $table->floor === $requiredFloor))
            && (!$together || $this->sameArea($tables));
        if (!$valid) throw ValidationException::withMessages(['tables' => $lang === 'en'
            ? 'Choose up to 3 tables with enough seats. To sit together, choose tables in the same floor and area.'
            : 'Chọn tối đa 3 bàn đủ chỗ. Để ngồi gần nhau, các bàn phải cùng tầng và khu.']);
        if (self::hasRedundantTable($tables->map(fn ($table) => (int) $table->tableType?->capacity)->all(), $guests)) {
            throw ValidationException::withMessages(['tables' => $lang === 'en'
                ? 'You have selected unnecessary tables. Removing at least one table still leaves enough seats for your group. Reduce the table count to continue.'
                : 'Bạn đang chọn thừa bàn. Bỏ ít nhất một bàn vẫn đủ chỗ cho cả nhóm. Vui lòng giảm số bàn để tiếp tục.']);
        }
        return $tables;
    }

    public function reviewSelection(array $numbers, array $preferences, array $occupied): array
    {
        $reason = null;
        try {
            $selected = $this->assertSelection($numbers, $preferences['guest_count'], $preferences['together'], 'en', false,
                ($preferences['floor_mode'] ?? '') === 'required' ? ($preferences['floor'] ?? null) : null);
        } catch (ValidationException $exception) {
            $selected = RestaurantTable::where('is_active', true)->with('tableType')->whereIn('table_number', $numbers)->get();
            $reason = str_contains($exception->errors()['tables'][0], 'unnecessary tables') ? 'redundant' : 'invalid';
        }
        if (array_intersect($numbers, $occupied)) $reason = 'unavailable';
        $capacity = $selected->sum(fn ($table) => $table->tableType?->capacity ?? 0);
        if ($reason === null) {
            // Preserve the chosen floor and avoid splitting a group that is already together.
            $comparison = $preferences;
            if ($selected->pluck('floor')->unique()->count() === 1 && $selected->first()?->floor !== null) {
                $comparison['floor'] = $selected->first()->floor; $comparison['floor_mode'] = 'required';
            }
            if ($this->sameArea($selected)) $comparison['together'] = true;
            // A valid manual choice is the customer's decision. Suggestions can inform
            // them of alternatives, but must not invalidate a legal single-table choice.
            $alternatives = $this->suggest($comparison, $occupied, ['max_tables' => count($numbers), 'exclude_tables' => $numbers]);
        } else {
            $alternatives = $this->suggest($preferences, $occupied);
        }
        return ['allowed' => $reason === null, 'reason' => $reason, 'alternatives' => $alternatives, 'capacity' => $capacity];
    }

    public function assertEfficientSelection(array $numbers, array $context, string $lang, bool $lock = false): void
    {
        $requiredFloor = $context['required_floor'] ?? null;
        $this->assertSelection($numbers, $context['guest_count'], $context['together'], $lang, $lock, $requiredFloor);
        $preferences = $context + ['floor' => $requiredFloor, 'floor_mode' => $requiredFloor === null ? 'prefer' : 'required', 'priority' => 'fit'];
        $occupied = $this->occupied($context['date'], $context['start_time'], $context['end_time'], $context['order_id'] ?? null);
        $review = $this->reviewSelection($numbers, $preferences, $occupied);
        if (!$review['allowed']) throw ValidationException::withMessages(['tables' => $lang === 'en'
            ? 'Available tables can seat your group with fewer unused seats. Please review and choose a suitable arrangement.'
            : 'Có bàn trống phù hợp hơn với số khách của bạn. Vui lòng xem và chọn lại phương án bàn.']);
    }

    public function suggest(array $preferences, array $occupied, array $limits = []): array
    {
        $tables = RestaurantTable::where('is_active', true)->with('tableType')->whereNotIn('table_number', $occupied)
            ->whereNotNull('floor')->whereNotNull('zone_code')->orderBy('table_number')->get();
        if (($preferences['floor_mode'] ?? 'prefer') === 'required' && isset($preferences['floor'])) {
            $tables = $tables->where('floor', $preferences['floor'])->values();
        }
        $guests = $preferences['guest_count'];
        $rows = $tables->map(fn ($table) => ['number' => $table->table_number, 'capacity' => (int) $table->tableType?->capacity, 'type_id' => (int) $table->table_type_id,
            'floor' => $table->floor, 'zone' => $table->zone_code, 'area_key' => $table->floor . ':' . $table->zone_code])->values()->all();
        $candidates = [];
        $count = count($rows);
        $evaluate = function (array $indices) use (&$candidates, $rows, $guests, $preferences, $limits) {
            if (count($indices) > ($limits['max_tables'] ?? 3)) return;
            $capacity = 0; $floorMatches = true; $typeMismatch = 0; $nearby = true; $numbers = []; $signature = [];
            $areaKey = $rows[$indices[0]]['area_key'];
            foreach ($indices as $index) {
                $table = $rows[$index];
                $capacity += $table['capacity'];
                $numbers[] = $table['number'];
                $signature[] = $table['floor'] . ':' . $table['zone'] . ':' . $table['capacity'];
                if ($table['area_key'] !== $areaKey) $nearby = false;
                if (isset($preferences['floor']) && $table['floor'] !== $preferences['floor']) $floorMatches = false;
                if (isset($preferences['preferred_type_id']) && $table['type_id'] !== $preferences['preferred_type_id']) $typeMismatch++;
                elseif (!isset($preferences['preferred_type_id']) && isset($preferences['preferred_capacity']) && $table['capacity'] !== $preferences['preferred_capacity']) $typeMismatch++;
            }
            if ($capacity < $guests || ($preferences['together'] && !$nearby)
                || $capacity >= ($limits['below_capacity'] ?? PHP_INT_MAX)
                || self::hasRedundantTable(array_map(fn ($index) => $rows[$index]['capacity'], $indices), $guests)) return;
            $waste = $capacity - $guests;
            $score = [count($indices), $waste, ($typeMismatch === 0 ? 0 : 1), ($floorMatches ? 0 : 1), ($nearby ? 0 : 1)];
            $selectedNumbers = array_map('intval', $numbers);
            $excludedNumbers = array_map('intval', $limits['exclude_tables'] ?? []);
            sort($selectedNumbers); sort($excludedNumbers);
            if ($excludedNumbers && $selectedNumbers === $excludedNumbers) return;
            sort($signature);
            $candidates[] = ['tables' => $numbers, 'capacity' => $capacity,
                'nearby' => $nearby, 'floor_match' => $floorMatches, 'type_match' => $typeMismatch === 0,
                '_floor' => count(array_unique(array_map(fn ($index) => $rows[$index]['floor'], $indices))) === 1 ? (string) $rows[$indices[0]]['floor'] : '*',
                '_score' => $score, '_signature' => implode('|', $signature)];
        };
        for ($a = 0; $a < $count; $a++) {
            $evaluate([$a]);
            for ($b = $a + 1; $b < $count; $b++) {
                if ($preferences['together'] && $rows[$a]['area_key'] !== $rows[$b]['area_key']) continue;
                $evaluate([$a, $b]);
                for ($c = $b + 1; $c < $count; $c++) {
                    if ($preferences['together'] && $rows[$a]['area_key'] !== $rows[$c]['area_key']) continue;
                    $evaluate([$a, $b, $c]);
                }
            }
        }
        if ($candidates) {
            // Table count is the first ranking rule across every eligible floor/area.
            $fewestTables = min(array_map(fn ($candidate) => count($candidate['tables']), $candidates));
            $candidates = array_values(array_filter($candidates, fn ($candidate) => count($candidate['tables']) === $fewestTables));
        }
        usort($candidates, fn ($a, $b) => ($a['_score'] <=> $b['_score']) ?: ($a['tables'] <=> $b['tables']));
        $result = []; $signatures = [];
        foreach ($candidates as $candidate) {
            if (isset($signatures[$candidate['_signature']])) continue;
            $signatures[$candidate['_signature']] = true;
            unset($candidate['_score'], $candidate['_signature'], $candidate['_floor']);
            $result[] = $candidate;
            if (count($result) === 3) break;
        }
        return $result;
    }
}
