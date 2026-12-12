<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Ingredient;
use App\Models\StockDocument;
use App\Models\StockDocumentItem;
use App\Services\InventoryLedgerService;
use App\Services\InventoryLotCode;
use App\Services\StockDocumentService;
use App\Support\InventoryCatalog;
use App\Support\InventoryValidation;
use App\Support\StockDecimal as D;
use App\Support\StockDocumentDisplay;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockDocumentController extends Controller
{
    private function stockQuantity($quantity, $factor): string
    {
        $converted = D::mul($quantity, $factor, 13);
        if (D::cmp($converted, 0) <= 0 || D::cmp($converted, D::value($converted)) !== 0) {
            throw ValidationException::withMessages(['quantity' => InventoryCatalog::text('Lượng quy đổi phải lớn hơn 0 và biểu diễn được tới 0,001 g/ml.', 'Converted quantity must be positive and representable to 0.001 g/ml.')]);
        }

        return D::value($converted);
    }

    public function lotCodes(Request $request)
    {
        $this->admin($request);

        return DB::transaction(function () {
            $first = InventoryLotCode::next();
            $prefix = substr($first, 0, strrpos($first, '-') + 1);
            $number = (int) substr($first, strlen($prefix));

            return response()->json(['codes' => array_map(fn ($offset) => $prefix.str_pad((string) ($number + $offset), 4, '0', STR_PAD_LEFT), range(0, 99))]);
        });
    }

    public function preview(Request $request, InventoryLedgerService $ledger)
    {
        $this->admin($request);
        $data = InventoryValidation::validate($request, ['reason' => 'required|in:waste_damage,waste_expired,internal_use,supplier_return', 'items' => 'required|array|min:1|max:100', 'items.*.ingredient_id' => 'required|integer|exists:ingredients,ingredient_id', 'items.*.quantity' => 'required|numeric|decimal:0,9|gt:0|max:999999999', 'items.*.quantity_basis' => 'nullable|in:stock,purchase']);
        $used = [];
        $rows = [];
        $total = '0.00';
        $complete = true;
        foreach ($data['items'] as $line) {
            $ingredient = Ingredient::findOrFail($line['ingredient_id']);
            $purchase = ($line['quantity_basis'] ?? null) === 'purchase';
            $factor = $purchase ? $ingredient->purchase_to_stock_factor : '1';
            if (! $factor || D::cmp($factor, 0) <= 0) {
                throw ValidationException::withMessages(['items' => InventoryCatalog::text('Cần khai báo đơn vị mua và hệ số quy đổi hợp lệ.', 'A valid purchase unit and conversion factor are required.')]);
            }
            $row = $ledger->previewIssue((int) $line['ingredient_id'], $this->stockQuantity($line['quantity'], $factor), $data['reason'], $used);
            $row['shortage'] = $purchase ? D::div($row['shortage'], $factor, 9) : D::value($row['shortage']);
            $row['unit'] = $purchase ? $ingredient->purchase_unit : $ingredient->quantity_unit;
            foreach ($row['allocations'] as &$allocation) {
                $allocation['stock_quantity'] = $allocation['quantity'];
                $allocation['quantity'] = $purchase ? D::div($allocation['quantity'], $factor, 9) : $allocation['quantity'];
                $allocation['unit_price'] = $allocation['unit_price'] === null ? null : D::mul($allocation['unit_price'], $factor, 6);
                $allocation['unit'] = $row['unit'];
            }
            unset($allocation);
            $rows[] = $row;
            $complete = $complete && $row['amount'] !== null;
            $total = D::add($total, $row['amount'] ?? 0, 2);
        }

        return response()->json(['items' => $rows, 'total' => $complete ? $total : null]);
    }

    private function admin(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403);
    }

    public function index(Request $request)
    {
        $this->admin($request);
        $filters = InventoryValidation::validate($request, ['kind' => 'nullable|in:receipt,issue', 'code_date' => ['nullable', 'regex:/^[0-9]{0,8}$/D'], 'code_sequence' => ['nullable', 'regex:/^[0-9]{0,12}$/D'], 'suggest' => 'nullable|boolean']);
        $query = StockDocument::with('items')->orderByDesc('id');
        if ($request->filled('kind')) {
            $query->where('kind', $request->input('kind'));
            $date = $filters['code_date'] ?? '';
            $sequenceInput = $filters['code_sequence'] ?? '';
            $sequence = ltrim($sequenceInput, '0');
            $prefix = $filters['kind'] === 'receipt' ? 'PN-' : 'PX-';
            // Only server-generated, anchored code patterns; user input is digits, never regex.
            $sequencePattern = $sequenceInput === '' ? '[0-9]{4,}' : ($sequence === '' ? $sequenceInput.'[0-9]*' : '0*'.$sequence.'[0-9]*');
            if ($sequenceInput !== '' && !$request->boolean('suggest')) {
                $sequencePattern = '0*'.($sequence === '' ? '0' : $sequence);
            }
            $pattern = '^'.$prefix.$date.'[0-9]{'.(8 - strlen($date)).'}-'.$sequencePattern.'$';
            $query->whereRaw('code ~ ?', [$pattern]);
        } elseif ($request->filled('code_date') || $request->filled('code_sequence') || $request->boolean('suggest')) {
            throw ValidationException::withMessages(['kind' => InventoryCatalog::text('Hãy chọn loại phiếu trước khi tìm mã phiếu.', 'Select a document type before searching its code.')]);
        }
        if ($request->boolean('suggest')) {
            return response()->json(['codes' => $query->limit(20)->pluck('code')]);
        }
        if ($request->filled('search')) {
            $term = '%'.trim($request->input('search')).'%';
            $query->where(fn ($q) => $q->where('code', 'ilike', $term)->orWhere('order_id', 'ilike', $term)
                ->orWhereHas('items', fn ($items) => $items->where('ingredient_code', 'ilike', $term)->orWhere('name_vi', 'ilike', $term)->orWhere('name_en', 'ilike', $term)->orWhere('batch_code', 'ilike', $term)));
        }

        return response()->json($query->paginate(20)->through(function ($document) {
            $document->setAttribute('display_items', StockDocumentDisplay::items($document));
            $document->setAttribute('document_date_display', $document->document_date?->copy()->timezone(config('app.timezone'))->format('d/m/Y H:i:s'));
            if ($document->status === 'draft') {
                $document->draft_items = array_map(function ($line) use ($document) {
                    $purchase = ($line['quantity_basis'] ?? null) === 'purchase' || ($document->kind === 'receipt' && ! isset($line['quantity_basis']));
                    if ($purchase) {
                        $line['quantity_basis'] = 'purchase';

                        return $line;
                    }
                    $ingredient = Ingredient::find($line['ingredient_id']);
                    $factor = $ingredient?->purchase_to_stock_factor;
                    if (! $factor || D::cmp($factor, 0) <= 0) {
                        return $line;
                    }
                    $line['quantity'] = D::div($line['quantity'], $factor, 9);
                    if (isset($line['document_quantity'])) {
                        $line['document_quantity'] = D::div($line['document_quantity'], $factor, 9);
                    }
                    if (isset($line['unit_price'])) {
                        $line['unit_price'] = D::mul($line['unit_price'], $factor, 6);
                    }
                    $line['quantity_basis'] = 'purchase';

                    return $line;
                }, $document->draft_items ?? []);
            }

            return $document;
        }));
    }

    public function store(Request $request, StockDocumentService $documents)
    {
        $this->admin($request);
        $data = InventoryValidation::validate($request, [
            'kind' => 'required|in:receipt,issue', 'request_key' => 'required|uuid', 'confirm' => 'required|boolean',
            'reason' => 'nullable|string|max:500', 'items' => 'required|array|min:1|max:100',
            'items.*.ingredient_id' => 'required|integer|exists:ingredients,ingredient_id',
            'items.*.quantity' => 'required|numeric|decimal:0,9|gt:0|max:999999999',
            'items.*.quantity_basis' => 'nullable|in:stock,purchase',
            'items.*.document_quantity' => 'nullable|numeric|decimal:0,9|min:0',
            'items.*.unit_price' => 'nullable|numeric|decimal:0,6|min:0|max:999999999',
            'items.*.expiry_date' => 'nullable|date', 'items.*.batch_code' => 'prohibited',
            'items.*.ingredient_code' => 'prohibited', 'items.*.unit' => 'prohibited',
            'items.*.amount' => 'prohibited', 'items.*.serial' => 'prohibited',
            'items.*.note' => 'nullable|string|max:500',
        ]);
        $document = DB::transaction(function () use ($data, $request, $documents) {
            // Serialize duplicate clicks, including requests arriving before the first insert.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$data['request_key']]);
            $existing = StockDocument::where('request_key', $data['request_key'])->first();
            if ($existing) {
                if ($existing->status === 'draft') {
                    abort_unless($existing->kind === $data['kind'], 409);
                    $existing->update(['draft_items' => $data['items'], 'reason' => $data['reason'] ?? null]);
                    if ($data['confirm']) {
                        $this->execute($existing);
                    }
                }

                return $existing->fresh('items');
            }
            $document = $documents->create($data['kind'], $request->user()->user_id, requestKey: $data['request_key'], reason: $data['reason'] ?? null);
            $document->update(['draft_items' => $data['items']]);
            if ($data['confirm']) {
                $this->execute($document);
            }

            return $document->fresh('items');
        });

        return response()->json(['data' => $document], 201);
    }

    public function transition(Request $request, int $id)
    {
        $this->admin($request);
        $data = InventoryValidation::validate($request, ['action' => 'required|in:confirm,cancel,reverse', 'reason' => 'required_if:action,reverse|string|max:500']);

        return DB::transaction(function () use ($id, $data, $request) {
            $document = StockDocument::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($data['action'] === 'reverse') {
                if ($document->status !== 'confirmed') {
                    throw ValidationException::withMessages(['document' => InventoryCatalog::text('Chỉ phiếu đã xác nhận mới được sửa sai bằng phiếu đối ứng.', 'Only confirmed documents can be corrected with a reversing document.')]);
                }
                if ($document->order_id) {
                    throw ValidationException::withMessages(['document' => InventoryCatalog::text('Phiếu '.$document->code.' ghi nhận nguyên liệu đã xuất nấu cho đơn '.$document->order_id.'. Không thể đảo riêng phiếu này vì sẽ cộng trả nguyên liệu đã dùng. Cần xử lý theo luồng đơn hàng.', 'Document '.$document->code.' records ingredients consumed for order '.$document->order_id.'. It cannot be reversed independently because that would restore already-used ingredients. Handle this through the order workflow.')]);
                }
                if ($document->reverses_document_id) {
                    throw ValidationException::withMessages(['document' => InventoryCatalog::text('Đây là phiếu đối ứng của một phiếu khác, không thể tiếp tục đảo bằng chức năng này.', 'This is already a reversing document and cannot be reversed again with this action.')]);
                }
                if (StockDocument::where('reverses_document_id', $id)->exists()) {
                    throw ValidationException::withMessages(['document' => InventoryCatalog::text('Phiếu đã được sửa sai bằng phiếu đối ứng.', 'This document already has a correction.')]);
                }
                $service = app(StockDocumentService::class);
                $correction = $service->create($document->kind === 'receipt' ? 'issue' : 'receipt', $request->user()->user_id, reason: $data['reason']);
                $correction->update(['reverses_document_id' => $id]);
                foreach ($document->items()->orderBy('ingredient_id')->get() as $line) {
                    $service->within($correction, [], fn () => app(InventoryLedgerService::class)->reverseTransaction($line->transaction_id, $data['reason'], $request->user()->user_id, true));
                }
                $service->confirm($correction);

                return response()->json(['data' => $correction->fresh('items')]);
            }
            if ($document->status === 'confirmed' && $data['action'] === 'confirm') {
                return response()->json(['data' => $document->load('items')]);
            }
            abort_unless($document->status === 'draft', 409);
            if ($data['action'] === 'cancel') {
                $document->update(['status' => 'cancelled']);
            } else {
                $this->execute($document);
            }

            return response()->json(['data' => $document->fresh('items')]);
        });
    }

    private function execute(StockDocument $document): void
    {
        if (! $document->draft_items) {
            throw ValidationException::withMessages(['items' => InventoryCatalog::text('Cần ít nhất một dòng nguyên liệu.', 'At least one ingredient line is required.')]);
        }
        if ($document->kind === 'receipt') {
            InventoryLotCode::lockDay();
        }
        $service = app(StockDocumentService::class);
        $ledger = app(InventoryLedgerService::class);
        $lines = collect($document->draft_items)->sortBy('ingredient_id');
        foreach ($lines as $line) {
            $ingredient = Ingredient::whereKey($line['ingredient_id'])->lockForUpdate()->firstOrFail();
            if ($ingredient->is_discontinued) {
                throw ValidationException::withMessages(['ingredient' => InventoryCatalog::text('Nguyên liệu đã ngừng dùng.', 'Ingredient is discontinued.')]);
            }
            if ($document->kind === 'receipt') {
                if (empty($line['expiry_date']) || $line['expiry_date'] < today()->toDateString() || ! isset($line['unit_price'])) {
                    throw ValidationException::withMessages(['items' => InventoryCatalog::text('Cần đơn giá và hạn dùng còn hiệu lực.', 'Unit price and a valid expiry date are required.')]);
                }
                $standard = ($line['quantity_basis'] ?? null) === 'stock';
                $service->within($document, $line, fn () => $ledger->receivePurchase($ingredient->ingredient_id, $line['quantity'], $standard ? $ingredient->quantity_unit : ($ingredient->purchase_unit ?? ''), D::mul($line['quantity'], $line['unit_price'], 2), $document->created_by, $document->code, null, $line['expiry_date'], standardUnit: $standard));
            } else {
                if (! in_array($document->reason, ['waste_damage', 'waste_expired', 'internal_use', 'supplier_return'])) {
                    throw ValidationException::withMessages(['reason' => InventoryCatalog::text('Chọn lý do xuất kho.', 'Select an issue reason.')]);
                }
                $purchase = ($line['quantity_basis'] ?? null) === 'purchase';
                $factor = $purchase ? $ingredient->purchase_to_stock_factor : '1';
                if (! $factor || D::cmp($factor, 0) <= 0) {
                    throw ValidationException::withMessages(['items' => InventoryCatalog::text('Cần khai báo đơn vị mua và hệ số quy đổi hợp lệ.', 'A valid purchase unit and conversion factor are required.')]);
                }
                $context = [...$line, 'issue_factor' => $factor, 'issue_unit' => $purchase ? $ingredient->purchase_unit : $ingredient->quantity_unit];
                $service->within($document, $context, fn () => $ledger->issue($ingredient->ingredient_id, $this->stockQuantity($line['quantity'], $factor), $ingredient->quantity_unit, $document->reason, $document->created_by, $document->code));
            }
        }
        $service->confirm($document);
    }

    public function pdf(Request $request, int $id)
    {
        $this->admin($request);
        $document = StockDocument::with('items')->findOrFail($id);
        abort_unless($document->status === 'confirmed', 409);
        $document->setRelation('items', collect(StockDocumentDisplay::items($document))->map(fn ($line) => new StockDocumentItem($line)));

        return Pdf::loadView('inventory.document', ['document' => $document, 'english' => $request->query('language') === 'en'])
            ->setPaper('a4')->download($document->code.'.pdf');
    }
}
