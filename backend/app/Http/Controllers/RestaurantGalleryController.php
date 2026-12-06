<?php

namespace App\Http\Controllers;

use App\Models\RestaurantPhoto;
use App\Models\RestaurantTable;
use App\Models\TableType;
use App\Models\RestaurantTableZone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;

class RestaurantGalleryController extends Controller
{
    private const COMPLETED_BOOKING_STATUSES = ['completed', 'cancelled', 'rejected', 'converted_to_delivery', 'compensated', 'no_show', 'guest_left'];

    public function spacePhotos()
    {
        $photos = RestaurantPhoto::orderBy('sort_order')->orderBy('id')->get()->map(fn ($photo) => $this->photoData($photo));
        return response()->json([
            'photos' => $photos->whereNull('table_number')->whereNull('table_capacity')->whereNull('restaurant_table_id')->values(),
        ]);
    }

    public function index()
    {
        $this->repairOutOfBoundsZonePositions();
        $photos = RestaurantPhoto::orderBy('sort_order')->orderBy('id')->get()->map(fn ($photo) => $this->photoData($photo));
        $unfinishedBookings = request()->user()?->role === 'admin'
            ? DB::table('booking_tables')->whereNotIn('booking_status', self::COMPLETED_BOOKING_STATUSES)->get(['restaurant_table_id', 'table_number'])
            : collect();
        $bookedTableIds = array_fill_keys($unfinishedBookings->whereNotNull('restaurant_table_id')->pluck('restaurant_table_id')->map(fn ($id) => (string) $id)->all(), true);
        $bookedLegacyNumbers = array_fill_keys($unfinishedBookings->whereNull('restaurant_table_id')->pluck('table_number')->map(fn ($number) => (string) $number)->all(), true);
        $types = TableType::orderBy('capacity')->orderBy('table_type_id')->get();
        $typePhotos = collect();
        foreach ($types as $type) {
            $matching = $photos->filter(fn ($photo) => $photo['table_number'] === null && $photo['restaurant_table_id'] === null && ($photo['table_type_id'] === $type->table_type_id || ($photo['table_type_id'] === null && $photo['table_capacity'] === $type->capacity)))->values();
            $typePhotos['type_' . $type->table_type_id] = $matching;
            $typePhotos[(string) $type->capacity] ??= $matching;
        }
        $zones = RestaurantTableZone::orderBy('floor')->orderBy('zone_code')->get()->groupBy('floor')->map(fn ($rows) => $rows->map(fn ($zone) => [
            'zone_code' => $zone->zone_code, 'row_count' => $zone->row_count, 'column_count' => $zone->column_count,
        ])->values());
        return response()->json([
            'photos' => $photos->whereNull('table_number')->whereNull('table_capacity')->whereNull('restaurant_table_id')->values(),
            'zones' => $zones,
            'types' => $types->map(fn ($type) => [
                'id' => $type->table_type_id, 'name_vi' => $type->table_type_name,
                'name_en' => $type->table_type_name_en ?: $type->table_type_name,
                'capacity' => $type->capacity, 'table_count' => $type->restaurantTables()->count(),
                'photo' => $photos->first(fn ($photo) => $photo['table_number'] === null && $photo['restaurant_table_id'] === null && ($photo['table_type_id'] === $type->table_type_id || ($photo['table_type_id'] === null && $photo['table_capacity'] === $type->capacity))),
            ]),
            'type_photos' => $typePhotos,
            'tables' => RestaurantTable::where('is_active', true)->with('tableType')->orderBy('table_number')->get()->map(fn ($table) => [
                'restaurant_table_id' => $table->restaurant_table_id,
                'table_number' => $table->table_number,
                'table_type_id' => $table->table_type_id,
                'capacity' => $table->tableType?->capacity,
                'type_name_vi' => $table->tableType?->table_type_name,
                'type_name_en' => $table->tableType?->table_type_name_en ?: $table->tableType?->table_type_name,
                'floor' => $table->floor, 'zone_code' => $table->zone_code, 'map_x' => $table->map_x, 'map_y' => $table->map_y,
                'area_vi' => $table->area_vi,
                'area_en' => $table->area_en,
                'description_vi' => $table->description_vi,
                'description_en' => $table->description_en,
                'has_unfinished_booking' => isset($bookedTableIds[(string) $table->restaurant_table_id]) || isset($bookedLegacyNumbers[(string) $table->table_number]),
                'photos' => $photos->filter(fn ($photo) => $photo['restaurant_table_id'] === $table->restaurant_table_id || ($photo['restaurant_table_id'] === null && $photo['table_number'] === $table->table_number))->values(),
                'type_photos' => $photos->filter(fn ($photo) => $photo['table_number'] === null && $photo['restaurant_table_id'] === null && ($photo['table_type_id'] === $table->table_type_id || ($photo['table_type_id'] === null && $photo['table_capacity'] === $table->tableType?->capacity)))->values(),
            ]),
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    /** Repair legacy floor-relative row coordinates now that every zone owns its own grid. */
    private function repairOutOfBoundsZonePositions(): void
    {
        $zones = RestaurantTableZone::orderBy('floor')->orderBy('zone_code')->get();
        foreach ($zones as $zone) {
            DB::transaction(function () use ($zone) {
                $tables = RestaurantTable::where('is_active', true)
                    ->where('floor', $zone->floor)->where('zone_code', $zone->zone_code)
                    ->orderBy('table_number')->lockForUpdate()->get();
                $occupied = [];
                foreach ($tables as $table) {
                    if ($table->map_x === null || $table->map_y === null) continue;
                    if ($table->map_x < $zone->column_count && $table->map_y < $zone->row_count) {
                        $occupied[$table->map_x . ':' . $table->map_y] = true;
                    }
                }
                foreach ($tables as $table) {
                    if ($table->map_x === null || $table->map_y === null
                        || ($table->map_x < $zone->column_count && $table->map_y < $zone->row_count)) continue;
                    $targetX = $table->map_x % $zone->column_count;
                    $targetY = $table->map_y % $zone->row_count;
                    if (isset($occupied[$targetX . ':' . $targetY])) {
                        $slot = null;
                        for ($row = 0; $row < $zone->row_count && $slot === null; $row++) {
                            for ($column = 0; $column < $zone->column_count; $column++) {
                                if (!isset($occupied[$column . ':' . $row])) { $slot = [$column, $row]; break; }
                            }
                        }
                        if ($slot === null) continue;
                        [$targetX, $targetY] = $slot;
                    }
                    $table->forceFill(['map_x' => $targetX, 'map_y' => $targetY])->save();
                    $occupied[$targetX . ':' . $targetY] = true;
                }
            });
        }
    }

    private function typeRules(bool $withImage): array
    {
        return [
            'table_type_name' => 'required|string|max:50|unique:table_types,table_type_name',
            'table_type_name_en' => 'required|string|max:50',
            'capacity' => 'required|integer|min:1|max:500',
            'caption_vi' => 'required|string|max:255',
            'caption_en' => 'required|string|max:255',
            'image' => ($withImage ? 'required|' : 'sometimes|required|') . $this->imageRules(),
        ];
    }

    public function storeType(Request $request)
    {
        $data = $request->validate($this->typeRules(true));
        $path = $request->file('image')->store('restaurant-gallery', 'public');
        try {
            $type = DB::transaction(function () use ($data, $path) {
                $type = TableType::create(collect($data)->only(['table_type_name', 'table_type_name_en', 'capacity'])->all());
                RestaurantPhoto::create([
                    'table_type_id' => $type->table_type_id, 'table_capacity' => $type->capacity, 'path' => $path,
                    'caption_vi' => $data['caption_vi'], 'caption_en' => $data['caption_en'],
                    'is_illustration' => true, 'sort_order' => 0,
                ]);
                return $type;
            });
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($path);
            throw $exception;
        }
        return response()->json($this->typeData($type), 201);
    }

    public function updateType(Request $request, TableType $type)
    {
        $rules = $this->typeRules(false);
        $rules['table_type_name'] = 'required|string|max:50|unique:table_types,table_type_name,' . $type->table_type_id . ',table_type_id';
        $data = $request->validate($rules);
        $path = $request->hasFile('image') ? $request->file('image')->store('restaurant-gallery', 'public') : null;
        $oldPath = null;
        try {
            DB::transaction(function () use ($type, $data, $path, &$oldPath) {
                $current = TableType::whereKey($type->getKey())->lockForUpdate()->firstOrFail();
                $previousCapacity = $current->capacity;
                $current->update(collect($data)->only(['table_type_name', 'table_type_name_en', 'capacity'])->all());
        $photo = RestaurantPhoto::whereNull('table_number')->whereNull('restaurant_table_id')->where(function ($query) use ($current, $previousCapacity) {
                    $query->where('table_type_id', $current->table_type_id)->orWhere(fn ($legacy) => $legacy->whereNull('table_type_id')->where('table_capacity', $previousCapacity));
                })->lockForUpdate()->first();
                if ($photo) {
                    if ($path) { $oldPath = $photo->path; $photo->path = $path; }
                    $photo->table_type_id = $current->table_type_id;
                    $photo->table_capacity = $current->capacity;
                    $photo->caption_vi = $data['caption_vi'];
                    $photo->caption_en = $data['caption_en'];
                    $photo->save();
                } else {
                    if (!$path) throw \Illuminate\Validation\ValidationException::withMessages(['image' => 'Upload an image for this table type.']);
                    RestaurantPhoto::create(['table_type_id' => $current->table_type_id, 'table_capacity' => $current->capacity, 'path' => $path,
                        'caption_vi' => $data['caption_vi'], 'caption_en' => $data['caption_en'], 'is_illustration' => true, 'sort_order' => 0]);
                }
            });
        } catch (\Throwable $exception) {
            if ($path) Storage::disk('public')->delete($path);
            throw $exception;
        }
        if ($path && $oldPath && $oldPath !== $path && !str_starts_with($oldPath, 'tables/')) Storage::disk('public')->delete($oldPath);
        return response()->json($this->typeData($type->fresh()));
    }

    public function destroyType(TableType $type)
    {
        if ($type->restaurantTables()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['type' => \App\Support\PreferredLanguage::fromRequest(request()) === 'en'
                ? 'This type is assigned to tables. Reassign or remove those tables first.'
                : 'Loại bàn này đang được gán cho bàn hiện có. Hãy chuyển hoặc xóa các bàn đó trước.']);
        }
        $paths = DB::transaction(function () use ($type) {
            $photos = RestaurantPhoto::whereNull('table_number')->whereNull('restaurant_table_id')->where(function ($query) use ($type) {
                $query->where('table_type_id', $type->table_type_id)->orWhere(fn ($legacy) => $legacy->whereNull('table_type_id')->where('table_capacity', $type->capacity));
            })->get();
            $paths = [];
            foreach ($photos as $photo) {
                $paths[] = $photo->path;
                $photo->delete();
            }
            $type->delete();
            return $paths;
        });
        foreach ($paths as $path) if (!str_starts_with($path, 'tables/')) Storage::disk('public')->delete($path);
        return response()->noContent();
    }

    private function typeData(TableType $type): array
    {
        $photo = RestaurantPhoto::whereNull('table_number')->whereNull('restaurant_table_id')->where(function ($query) use ($type) {
            $query->where('table_type_id', $type->table_type_id)->orWhere(fn ($legacy) => $legacy->whereNull('table_type_id')->where('table_capacity', $type->capacity));
        })->first();
        return ['id' => $type->table_type_id, 'name_vi' => $type->table_type_name,
            'name_en' => $type->table_type_name_en ?: $type->table_type_name,
            'capacity' => $type->capacity, 'table_count' => $type->restaurantTables()->count(),
            'photo' => $photo ? $this->photoData($photo) : null];
    }

    public function storeTable(Request $request)
    {
        $english = \App\Support\PreferredLanguage::fromRequest($request) === 'en';
        $data = $request->validate([
            'table_type_id' => 'required|integer|exists:table_types,table_type_id',
            'floor' => 'required|integer|between:0,3', 'zone_code' => 'required|regex:/^[A-Z0-9-]{1,20}$/',
            'map_x' => 'sometimes|integer|between:0,9', 'map_y' => 'sometimes|integer|between:0,9',
        ]);
        if (array_key_exists('map_x', $data) xor array_key_exists('map_y', $data)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['map_x' => $english ? 'A position needs both a column and a row.' : 'Vị trí cần có đủ cả hàng và cột.']);
        }
        $zone = RestaurantTableZone::firstOrCreate(['floor' => $data['floor'], 'zone_code' => $data['zone_code']], ['row_count' => 1, 'column_count' => 3]);
        if (!array_key_exists('map_x', $data)) {
            $occupied = RestaurantTable::where('is_active', true)->where('floor', $data['floor'])->where('zone_code', $data['zone_code'])->get(['map_x', 'map_y'])
                ->map(fn ($table) => $table->map_x . ':' . $table->map_y)->all();
            $positionFound = false;
            for ($y = 0; $y < $zone->row_count && !$positionFound; $y++) for ($x = 0; $x < $zone->column_count; $x++) {
                if (!in_array("{$x}:{$y}", $occupied, true)) { $data['map_x'] = $x; $data['map_y'] = $y; $positionFound = true; break; }
            }
            if (!$positionFound) throw \Illuminate\Validation\ValidationException::withMessages(['zone_code' => $english ? 'This zone has no empty slot. Add a row or column in Edit tables first.' : 'Khu này đã hết ô trống. Hãy thêm hàng hoặc cột trong mục Chỉnh sửa bàn trước.']);
        }
        $position = ['floor' => $data['floor'], 'zone_code' => $data['zone_code'], 'map_x' => $data['map_x'], 'map_y' => $data['map_y']];
        if (RestaurantTable::where('is_active', true)->where($position)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['map_x' => $english ? 'Another table already uses this floor plan position.' : 'Vị trí này trên sơ đồ đã có bàn khác.']);
        }
        $usedNumbers = RestaurantTable::where('is_active', true)->pluck('table_number')->map(fn ($number) => (int) $number)->all();
        $number = 1;
        while (in_array($number, $usedNumbers, true)) $number++;
        $table = RestaurantTable::create(['table_number' => $number, 'is_active' => true, 'table_type_id' => $data['table_type_id']] + $position);
        return response()->json(['table_number' => $table->table_number, 'restaurant_table_id' => $table->restaurant_table_id], 201);
    }

    public function updateTable(Request $request, int $table)
    {
        $data = $request->validate([
            'table_type_id' => 'sometimes|required|integer|exists:table_types,table_type_id',
            'floor' => 'sometimes|nullable|integer|between:0,3',
            'zone_code' => 'sometimes|nullable|regex:/^[A-Z0-9-]{1,20}$/',
            'map_x' => 'sometimes|nullable|integer|between:0,9', 'map_y' => 'sometimes|nullable|integer|between:0,9',
            'area_vi' => 'sometimes|nullable|string|max:255|required_with:area_en',
            'area_en' => 'sometimes|nullable|string|max:255|required_with:area_vi',
            'description_vi' => 'sometimes|nullable|string|max:2000|required_with:description_en',
            'description_en' => 'sometimes|nullable|string|max:2000|required_with:description_vi',
        ]);
        return DB::transaction(function () use ($request, $table, $data) {
            $table = RestaurantTable::where('table_number', $table)->where('is_active', true)->lockForUpdate()->firstOrFail();
            $positionFields = ['floor', 'zone_code', 'map_x', 'map_y'];
            $position = array_merge($table->only($positionFields), array_intersect_key($data, array_flip($positionFields)));
            $positionChanged = collect($positionFields)->contains(fn ($field) => array_key_exists($field, $data)
                && (string) ($table->{$field} ?? '') !== (string) ($data[$field] ?? ''));
            if ($positionChanged && $this->hasUnfinishedBookings(collect([$table]))) {
                return response()->json([], 409);
            }
            $destinationZone = RestaurantTableZone::firstOrCreate(['floor' => $position['floor'], 'zone_code' => $position['zone_code']], ['row_count' => 1, 'column_count' => 3]);
            if ($position['map_x'] >= $destinationZone->column_count || $position['map_y'] >= $destinationZone->row_count) {
                throw \Illuminate\Validation\ValidationException::withMessages(['map_x' => \App\Support\PreferredLanguage::fromRequest($request) === 'en' ? 'The destination slot is outside this zone.' : 'Vị trí đích nằm ngoài sơ đồ của khu này.']);
            }
            if (!in_array(null, $position, true) && RestaurantTable::where('is_active', true)->where($position)->where('restaurant_table_id', '!=', $table->restaurant_table_id)->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['map_x' => \App\Support\PreferredLanguage::fromRequest($request) === 'en'
                    ? 'Another table already uses this floor plan position.' : 'Vị trí này trên sơ đồ đã có bàn khác.']);
            }
            $table->forceFill($data)->save();
            return response()->json(['saved' => true]);
        });
    }

    public function updateZone(Request $request, int $floor, string $zone)
    {
        $data = $request->validate([
            'row_count' => 'sometimes|required|integer|between:1,10', 'column_count' => 'sometimes|required|integer|between:1,10',
            'remove_row' => 'sometimes|integer|min:0|max:9', 'remove_column' => 'sometimes|integer|min:0|max:9',
        ]);
        if (isset($data['remove_row']) && isset($data['remove_column'])) throw \Illuminate\Validation\ValidationException::withMessages(['layout' => 'Remove one row or one column at a time.']);
        $zoneRow = RestaurantTableZone::firstOrCreate(['floor' => $floor, 'zone_code' => $zone], ['row_count' => 1, 'column_count' => 3]);
        $result = DB::transaction(function () use ($floor, $zone, $data, $zoneRow, $request) {
            $tables = RestaurantTable::where('is_active', true)->where('floor', $floor)->where('zone_code', $zone);
            if (array_key_exists('remove_row', $data)) {
                $index = $data['remove_row'];
                if ($zoneRow->row_count <= 1 || $index >= $zoneRow->row_count || (clone $tables)->where('map_y', $index)->exists()) throw \Illuminate\Validation\ValidationException::withMessages(['remove_row' => \App\Support\PreferredLanguage::fromRequest($request) === 'en' ? 'Only an empty row can be removed, and each zone must keep one row.' : 'Chỉ xóa được hàng đang trống và mỗi khu phải giữ lại ít nhất một hàng.']);
                $shiftedTables = (clone $tables)->where('map_y', '>', $index)->orderBy('restaurant_table_id')->lockForUpdate()->get();
                if ($this->hasUnfinishedBookings($shiftedTables)) return response()->json([], 409);
                (clone $tables)->where('map_y', '>', $index)->decrement('map_y');
                $zoneRow->row_count--;
            }
            if (array_key_exists('remove_column', $data)) {
                $index = $data['remove_column'];
                if ($zoneRow->column_count <= 1 || $index >= $zoneRow->column_count || (clone $tables)->where('map_x', $index)->exists()) throw \Illuminate\Validation\ValidationException::withMessages(['remove_column' => \App\Support\PreferredLanguage::fromRequest($request) === 'en' ? 'Only an empty column can be removed, and each zone must keep one column.' : 'Chỉ xóa được cột đang trống và mỗi khu phải giữ lại ít nhất một cột.']);
                $shiftedTables = (clone $tables)->where('map_x', '>', $index)->orderBy('restaurant_table_id')->lockForUpdate()->get();
                if ($this->hasUnfinishedBookings($shiftedTables)) return response()->json([], 409);
                (clone $tables)->where('map_x', '>', $index)->decrement('map_x');
                $zoneRow->column_count--;
            }
            $rows = $data['row_count'] ?? $zoneRow->row_count;
            $columns = $data['column_count'] ?? $zoneRow->column_count;
            if ((clone $tables)->where(fn ($query) => $query->where('map_y', '>=', $rows)->orWhere('map_x', '>=', $columns))->exists()) throw \Illuminate\Validation\ValidationException::withMessages(['row_count' => \App\Support\PreferredLanguage::fromRequest($request) === 'en' ? 'Move tables out of the rows or columns you want to remove first.' : 'Hãy di chuyển bàn ra khỏi hàng hoặc cột muốn bỏ trước.']);
            $zoneRow->row_count = $rows;
            $zoneRow->column_count = $columns;
            $zoneRow->save();
            return null;
        });
        if ($result instanceof \Illuminate\Http\JsonResponse) return $result;
        return response()->json(['saved' => true, 'zone' => $zoneRow]);
    }

    public function deactivateTables(Request $request)
    {
        $data = $request->validate(['table_numbers' => 'required|array|min:1', 'table_numbers.*' => 'required|integer|distinct']);
        return DB::transaction(function () use ($request, $data) {
            $tables = RestaurantTable::where('is_active', true)->whereIn('table_number', $data['table_numbers'])->lockForUpdate()->get();
            if ($tables->count() !== count($data['table_numbers'])) throw \Illuminate\Validation\ValidationException::withMessages(['table_numbers' => \App\Support\PreferredLanguage::fromRequest($request) === 'en' ? 'One or more tables are no longer active.' : 'Một hoặc nhiều bàn không còn hoạt động.']);
            if ($this->hasUnfinishedBookings($tables)) return response()->json([], 409);
            foreach ($tables as $table) {
                RestaurantPhoto::where(function ($query) use ($table) {
                    $query->where('restaurant_table_id', $table->restaurant_table_id)
                        ->orWhere(fn ($legacy) => $legacy->whereNull('restaurant_table_id')->where('table_number', $table->table_number));
                })->update(['restaurant_table_id' => $table->restaurant_table_id, 'table_number' => null, 'updated_at' => now()]);
                $table->forceFill(['is_active' => false, 'table_number' => null])->save();
            }
            return response()->json(['hidden' => $tables->count()]);
        });
    }

    private function hasUnfinishedBookings(\Illuminate\Support\Collection $tables): bool
    {
        $tableIds = $tables->pluck('restaurant_table_id');
        $numbers = $tables->pluck('table_number');
        return DB::table('booking_tables')->where(function ($statuses) {
            $statuses->whereNull('booking_status')->orWhereNotIn('booking_status', self::COMPLETED_BOOKING_STATUSES);
        })
            ->where(function ($query) use ($tableIds, $numbers) {
                $query->whereIn('restaurant_table_id', $tableIds)
                    ->orWhere(fn ($legacy) => $legacy->whereNull('restaurant_table_id')->whereIn('table_number', $numbers));
            })->lockForUpdate()->first() !== null;
    }

    private function photoRules(): array
    {
        return [
            'caption_vi' => 'required|string|max:255',
            'caption_en' => 'required|string|max:255',
            'sort_order' => 'required|integer|min:0|max:9999',
        ];
    }

    private function imageRules(): string
    {
        return 'image|mimes:jpg,jpeg,png,webp|max:5120|dimensions:max_width=10000,max_height=10000';
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->photoRules() + [
            'table_number' => 'nullable|integer|exists:restaurant_tables,table_number|prohibits:table_capacity',
            'table_capacity' => 'nullable|integer|exists:table_types,capacity|prohibits:table_number',
            'image' => 'required|' . $this->imageRules(),
        ]);
        unset($data['image']);
        $data['is_illustration'] = true;
        if (isset($data['table_capacity'])) $data['table_type_id'] = TableType::where('capacity', $data['table_capacity'])->value('table_type_id');
        if (isset($data['table_number'])) {
            $table = RestaurantTable::where('table_number', $data['table_number'])->where('is_active', true)->firstOrFail();
            $data['restaurant_table_id'] = $table->restaurant_table_id;
        }
        $path = $request->file('image')->store('restaurant-gallery', 'public');
        try {
            $photo = RestaurantPhoto::create($data + ['path' => $path]);
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($path);
            throw $exception;
        }
        return response()->json($this->photoData($photo), 201);
    }

    public function update(Request $request, RestaurantPhoto $photo)
    {
        $data = $request->validate($this->photoRules() + ['image' => 'sometimes|required|' . $this->imageRules()]);
        unset($data['image']);
        $data['is_illustration'] = true;
        $path = $request->hasFile('image') ? $request->file('image')->store('restaurant-gallery', 'public') : null;
        $oldPath = null;
        try {
            DB::transaction(function () use ($photo, $data, $path, &$oldPath) {
                $current = RestaurantPhoto::whereKey($photo->getKey())->lockForUpdate()->firstOrFail();
                $oldPath = $current->path;
                $current->update($data + ($path ? ['path' => $path] : []));
            });
        } catch (\Throwable $exception) {
            if ($path) Storage::disk('public')->delete($path);
            throw $exception;
        }
        if ($path && $oldPath !== $path && !str_starts_with($oldPath, 'tables/')) Storage::disk('public')->delete($oldPath);
        $photo->refresh();
        return response()->json($this->photoData($photo));
    }

    public function destroy(RestaurantPhoto $photo)
    {
        $path = $photo->path;
        $photo->delete();
        if (!str_starts_with($path, 'tables/')) Storage::disk('public')->delete($path);
        return response()->noContent();
    }

    public function image(RestaurantPhoto $photo)
    {
        if ($tableAsset = $this->publicTableAssetNumber($photo)) {
            $path = public_path("tables/HGH_Restaurant_pic{$tableAsset}.png");
            abort_unless(is_file($path), 404);
            return response()->file($path, ['X-Content-Type-Options' => 'nosniff']);
        }

        abort_unless(Storage::disk('public')->exists($photo->path), 404);
        return response()->file(Storage::disk('public')->path($photo->path), ['X-Content-Type-Options' => 'nosniff']);
    }

    private function publicTableAssetNumber(RestaurantPhoto $photo): ?int
    {
        if ($photo->table_number !== null) return null;
        if ($photo->table_type_id !== null && preg_match('/^tables\/HGH_Restaurant_pic([1-6])\.png$/', $photo->path, $matches)) return (int) $matches[1];
        if ($photo->table_capacity === null) return null;

        $number = [2 => 3, 5 => 4, 10 => 5, 15 => 6][$photo->table_capacity] ?? null;
        if ($number === null) return null;

        $expectedPath = "tables/HGH_Restaurant_pic{$number}.png";
        if ($photo->path === $expectedPath) return $number;

        // Continue serving the new tables/ assets for databases seeded before this path change.
        $legacySeedPrefix = "restaurant-gallery/seed/HGH_Restaurant_pic{$number}-";
        if (str_starts_with($photo->path, $legacySeedPrefix)) return $number;

        $storedPath = Storage::disk('public')->path($photo->path);
        $tablePath = public_path($expectedPath);
        if (is_file($storedPath) && is_file($tablePath)
            && hash_file('sha256', $storedPath) === hash_file('sha256', $tablePath)) {
            return $number;
        }

        return null;
    }

    private function photoData(RestaurantPhoto $photo): array
    {
        $tableAssetNumber = $this->publicTableAssetNumber($photo);
        $tableAssetPath = $tableAssetNumber ? public_path("tables/HGH_Restaurant_pic{$tableAssetNumber}.png") : null;
        $assetHash = $tableAssetPath && is_file($tableAssetPath) ? hash_file('sha256', $tableAssetPath) : null;

        return [
            'id' => $photo->id,
            'table_number' => $photo->table_number,
            'restaurant_table_id' => $photo->restaurant_table_id,
            'table_type_id' => $photo->table_type_id,
            'table_capacity' => $photo->table_capacity,
            'caption_vi' => $photo->caption_vi,
            'caption_en' => $photo->caption_en,
            // The gallery currently uses illustrative imagery, including older uploads.
            'is_illustration' => true,
            'sort_order' => $photo->sort_order,
            'url' => route('restaurant-gallery.image', $photo) . '?v=' . substr($assetHash ?: hash('sha256', $photo->path), 0, 12),
        ];
    }
}
