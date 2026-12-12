<?php

namespace Database\Seeders\Support;

use App\Models\Ingredient;
use App\Services\InventoryLotCode;
use App\Support\StockDecimal as D;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Seed-only simulation. Production ledger services and their safeguards are not bypassed by app requests. */
final class InventorySeedLedger
{
    private const KEYS = ['ingredient_stocks'=>'ingredient_stock_id','ingredient_stock_lots'=>'inventory_lot_id','ingredient_stock_transactions'=>'ingredient_transaction_id','ingredient_stock_reservations'=>'reservation_id','ingredient_reservation_allocations'=>'allocation_id','stock_documents'=>'id','stock_document_items'=>'id','order_items'=>'order_item_id','order_workflow_events'=>'workflow_event_id','refund_requests'=>'refund_request_id'];
    private array $rows = [];
    private array $pools = [];
    private array $stocks = [];
    private array $initial = [];
    private array $lots = [];
    private array $lotIds = [];
    private array $originalLots = [];
    private array $held = [];
    private array $daily = [];
    private array $reservations = [];
    private array $allocationIds = [];
    private ?int $context = null;
    private array $ingredients;

    public function __construct($ingredients)
    {
        $this->ingredients = $ingredients->keyBy('ingredient_id')->all();
        $ids = array_keys($this->ingredients);
        if (DB::table('ingredient_stock_reservations')->whereIn('ingredient_id',$ids)->where('status','active')->exists()) throw new RuntimeException('Seed walkthrough requires opening stock without active reservations.');
        foreach (DB::table('ingredient_stocks')->whereIn('ingredient_id',$ids)->orderBy('ingredient_stock_id')->lockForUpdate()->get() as $row) $this->stocks[$row->ingredient_id] = (array)$row;
        foreach (DB::table('ingredient_stock_lots')->whereIn('ingredient_stock_id',array_column($this->stocks,'ingredient_stock_id'))->orderBy('inventory_lot_id')->lockForUpdate()->get() as $row) {
            $lot = (array)$row;
            $this->lots[$row->inventory_lot_id] = $lot;
            $this->originalLots[$row->inventory_lot_id] = $lot;
            $this->lotIds[$row->ingredient_stock_id][] = $row->inventory_lot_id;
        }
        foreach ($this->ingredients as $id=>$ingredient) {
            $this->stocks[$id] ??= ['ingredient_stock_id'=>$this->id('ingredient_stocks'),'ingredient_id'=>$id,'unit_code'=>$ingredient->quantity_unit,'ingredient_key'=>$ingredient->ingredient_key,'ingredient_name'=>$ingredient->ingredient_name,'quantity_left'=>'0.000','created_at'=>now()->toDateTimeString(),'updated_at'=>now()->toDateTimeString()];
            $this->initial[$id] = $this->stocks[$id]['quantity_left'];
        }
        $balances=DB::table('ingredient_stock_transactions')->whereIn('ingredient_stock_id',array_column($this->stocks,'ingredient_stock_id'))->where('transaction_type','!=','inventory_reconciliation')->selectRaw('ingredient_stock_id, SUM(quantity_after-quantity_before) AS balance')->groupBy('ingredient_stock_id')->pluck('balance','ingredient_stock_id');
        foreach ($this->stocks as $stock) if (D::cmp($stock['quantity_left'],$balances[$stock['ingredient_stock_id']] ?? 0)!==0) throw new RuntimeException('Opening seed ledger differs from stock.');
        foreach ($this->lots as $lot) if (D::cmp($lot['quantity_remaining'],0)>0 && $lot['cost_per_stock_unit']===null) throw new RuntimeException('Opening seed lots require recorded costs.');
        $this->verify();
    }

    /** Reserve technical PKs from PostgreSQL sequences in blocks, never from a guessed MAX(id). */
    public function id(string $table): int
    {
        if (empty($this->pools[$table])) {
            $key = self::KEYS[$table] ?? throw new RuntimeException('Unsupported seed identity table');
            $this->pools[$table] = array_reverse(array_map(fn($row)=>(int)$row->id,DB::select('SELECT nextval(pg_get_serial_sequence(?, ?)) AS id FROM generate_series(1, 256)',[$table,$key])));
        }
        return array_pop($this->pools[$table]);
    }

    public function add(string $table, array $row): int|string
    {
        $key = self::KEYS[$table] ?? match($table) {'orders'=>'order_id','booking_tables'=>'booking_id','deliveries'=>'delivery_id','bills'=>'bill_id','kitchen_order_runs'=>'order_id',default=>throw new RuntimeException('Unsupported seed table')};
        $row[$key] ??= $this->id($table);
        $this->rows[$table][$row[$key]] = $row;
        return $row[$key];
    }

    public function price(int $ingredientId): ?string
    {
        foreach (array_reverse($this->lotIds[$this->stocks[$ingredientId]['ingredient_stock_id']] ?? []) as $id) if ($this->lots[$id]['cost_per_stock_unit'] !== null) return $this->lots[$id]['cost_per_stock_unit'];
        return $this->ingredients[$ingredientId]->cost_per_unit;
    }

    public function onHand(int $ingredientId): string { return $this->stocks[$ingredientId]['quantity_left']; }
    public function availableStockQuantity(int $id): string
    {
        $total = '0.000';
        foreach ($this->eligible($id) as $lotId) $total = D::add($total,$this->free($lotId));
        return $total;
    }
    public function expiredQuantity(int $id): string
    {
        $total = '0.000';
        foreach ($this->eligible($id, expiredOnly:true) as $lotId) $total = D::add($total,$this->free($lotId));
        return $total;
    }
    private function free(int $id): string { return D::max(0,D::sub($this->lots[$id]['quantity_remaining'],$this->held[$id] ?? 0)); }
    private function reduceLot(int $id, $quantity): void
    {
        $this->lots[$id]['quantity_remaining']=D::sub($this->lots[$id]['quantity_remaining'],$quantity);
        $this->lots[$id]['updated_at']=now()->toDateTimeString();
    }
    private function eligible(int $id, bool $expiredOnly=false, bool $includeExpired=false, ?string $until=null): array
    {
        $cutoff = $until ?? now()->toDateString();
        $ids = array_filter($this->lotIds[$this->stocks[$id]['ingredient_stock_id']] ?? [],function($lotId) use($expiredOnly,$includeExpired,$cutoff) {
            $lot = $this->lots[$lotId];
            $expired = $lot['expiry_date'] !== null && $lot['expiry_date'] < $cutoff;
            return D::cmp($this->free($lotId),0)>0 && ($expiredOnly ? $expired : ($includeExpired || !$expired));
        });
        usort($ids,function($a,$b) {
            $a=$this->lots[$a]; $b=$this->lots[$b];
            return strcmp($a['expiry_date'] ?? '9999-12-31',$b['expiry_date'] ?? '9999-12-31') ?: strcmp($a['received_at'],$b['received_at']) ?: $a['inventory_lot_id'] <=> $b['inventory_lot_id'];
        });
        return $ids;
    }

    public function create(string $kind, ?int $actor, ?string $orderId=null, ?string $requestKey=null, ?string $reason=null): int
    {
        $id=$this->id('stock_documents'); $at=now()->toDateTimeString();
        $this->add('stock_documents',['id'=>$id,'code'=>($kind==='receipt'?'PN-':'PX-').now()->format('Ymd').'-'.str_pad((string)$id,4,'0',STR_PAD_LEFT),'kind'=>$kind,'status'=>'confirmed','request_key'=>$requestKey ?? (string)Str::uuid(),'order_id'=>$orderId,'created_by'=>$actor,'document_date'=>$at,'reason'=>$reason,'reverses_document_id'=>null,'draft_items'=>null,'total'=>'0.00','cost_complete'=>true,'confirmed_at'=>$at,'created_at'=>$at,'updated_at'=>$at]);
        return $id;
    }
    public function within(int $document, array $line, callable $callback): mixed
    {
        $previous=$this->context; $this->context=$document;
        try { return $callback(); } finally { $this->context=$previous; }
    }
    public function confirm(int $document): void {} // Rows are inserted only after totals and invariants are verified.

    public function receivePurchase(int $id, $purchaseQuantity, string $unit, $purchaseCost, ?int $actor, ?string $referenceCode=null, ?string $batchCode=null, ?string $expiryDate=null, string $reason='Seed receipt / Phiếu nhập seed'): void
    {
        $ingredient=$this->ingredients[$id];
        if ($unit!==$ingredient->purchase_unit || !$expiryDate || D::cmp($purchaseQuantity,0)<=0 || D::cmp($purchaseCost,0)<0) throw new RuntimeException('Invalid seed purchase');
        $quantity=D::mul($purchaseQuantity,$ingredient->purchase_to_stock_factor,13);
        if (D::cmp($quantity,D::value($quantity))!==0) throw new RuntimeException('Seed purchase cannot be represented in stock units.');
        $quantity=D::value($quantity); $lotId=$this->id('ingredient_stock_lots'); $at=now()->toDateTimeString();
        $prefix='LN-'.now()->format('Ymd').'-';
        if (!isset($this->daily[$prefix])) {
            InventoryLotCode::lockDay();
            $this->daily[$prefix]=0;
            foreach (DB::table('ingredient_stock_lots')->where('batch_code','like',$prefix.'%')->pluck('batch_code') as $code) {
                $suffix=substr($code,strlen($prefix)); if (ctype_digit($suffix)) $this->daily[$prefix]=max($this->daily[$prefix],(int)$suffix);
            }
        }
        $this->lots[$lotId]=['inventory_lot_id'=>$lotId,'ingredient_stock_id'=>$this->stocks[$id]['ingredient_stock_id'],'lot_type'=>'purchase','batch_code'=>$prefix.str_pad((string)++$this->daily[$prefix],4,'0',STR_PAD_LEFT),'received_at'=>$at,'expiry_date'=>$expiryDate,'purchase_quantity'=>D::value($purchaseQuantity,9),'purchase_unit'=>$unit,'purchase_to_stock_factor'=>$ingredient->purchase_to_stock_factor,'purchase_cost'=>D::value($purchaseCost,2),'quantity_received'=>$quantity,'quantity_remaining'=>$quantity,'cost_per_stock_unit'=>D::div($purchaseCost,$quantity),'created_by'=>$actor,'created_at'=>$at,'updated_at'=>$at];
        $this->lotIds[$this->stocks[$id]['ingredient_stock_id']][]=$lotId;
        $document=$this->context ?? $this->create('receipt',$actor,reason:$reason);
        $tx=$this->movement($id,$lotId,'receipt',$quantity,$actor,$reason,$referenceCode);
        $this->documentLine($document,$tx,null,true);
    }

    private function movement(int $id, int $lot, string $type, $delta, ?int $actor, string $reason, ?string $reference=null, ?string $order=null, ?int $reverses=null): int
    {
        $before=$this->onHand($id); $after=D::add($before,$delta);
        if (D::cmp($after,0)<0) throw new RuntimeException('Seed movement would make stock negative.');
        $this->stocks[$id]['quantity_left']=$after;
        $this->stocks[$id]['updated_at']=now()->toDateTimeString();
        return $this->add('ingredient_stock_transactions',['order_id'=>$order,'ingredient_stock_id'=>$this->stocks[$id]['ingredient_stock_id'],'inventory_lot_id'=>$lot,'actor_user_id'=>$actor,'transaction_type'=>$type,'unit_code'=>$this->ingredients[$id]->quantity_unit,'quantity'=>D::value(D::abs($delta)),'cost_per_stock_unit'=>$this->lots[$lot]['cost_per_stock_unit'],'quantity_before'=>$before,'quantity_after'=>$after,'reason'=>$reason,'reference_code'=>$reference,'reverses_transaction_id'=>$reverses,'ingredient_name'=>$this->ingredients[$id]->ingredient_name_vi ?: $this->ingredients[$id]->ingredient_name,'quantity_deducted'=>D::value(D::max(0,D::sub(0,$delta))),'created_at'=>now()->toDateTimeString()]);
    }
    private function documentLine(int $document,int $tx,?int $item=null,bool $receipt=false): void
    {
        $movement=$this->rows['ingredient_stock_transactions'][$tx]; $lot=$this->lots[$movement['inventory_lot_id']];
        $ingredientId=null;
        foreach ($this->stocks as $id=>$stock) if ($stock['ingredient_stock_id']===$movement['ingredient_stock_id']) {$ingredientId=$id;break;}
        $ingredient=$this->ingredients[$ingredientId];
        $quantity=$receipt ? $lot['purchase_quantity'] : $movement['quantity'];
        $price=$receipt ? D::div($lot['purchase_cost'],$quantity) : $movement['cost_per_stock_unit'];
        $amount=$receipt ? $lot['purchase_cost'] : ($price===null?null:D::mul($quantity,$price,2));
        $this->add('stock_document_items',['document_id'=>$document,'transaction_id'=>$tx,'ingredient_id'=>$ingredientId,'inventory_lot_id'=>$lot['inventory_lot_id'],'order_item_id'=>$item,'name_vi'=>$ingredient->ingredient_name_vi ?? '', 'name_en'=>$ingredient->ingredient_name ?? '', 'ingredient_code'=>$ingredient->ingredient_code,'batch_code'=>$lot['batch_code'],'unit'=>$receipt?$lot['purchase_unit']:$movement['unit_code'],'document_quantity'=>null,'actual_quantity'=>D::value($quantity,9),'stock_quantity'=>$movement['quantity'],'unit_price'=>$price,'amount'=>$amount,'expiry_date'=>$lot['expiry_date'],'note'=>null]);
        $this->rows['stock_documents'][$document]['total']=D::add($this->rows['stock_documents'][$document]['total'],$amount ?? 0,2);
        if ($amount===null) $this->rows['stock_documents'][$document]['cost_complete']=false;
    }

    public function issue(int $id,$quantity,string $unit,string $reason,?int $actor): void
    {
        if ($unit!==$this->ingredients[$id]->quantity_unit || D::cmp($quantity,0)<=0) throw new RuntimeException('Invalid seed issue.');
        $document=$this->context ?? $this->create('issue',$actor,reason:$reason);
        $left=D::value($quantity);
        foreach ($this->eligible($id,expiredOnly:$reason==='waste_expired') as $lotId) {
            $take=D::min($left,$this->free($lotId));
            $this->reduceLot($lotId,$take);
            $tx=$this->movement($id,$lotId,'issue',D::sub(0,$take),$actor,$reason);
            $this->documentLine($document,$tx);
            $left=D::sub($left,$take); if (D::cmp($left,0)===0) return;
        }
        throw new RuntimeException('Insufficient unreserved seed stock.');
    }

    public function reserve(string $order,int $item,array $snapshot,int $servings,?int $actor,string $until): void
    {
        $at=now()->toDateTimeString();
        foreach ($snapshot as $line) {
            $id=(int)$line['ingredient_id']; $quantity=D::mul($line['quantity'],$servings); $left=$quantity; $cursor=$this->availableStockQuantity($id);
            $r=$this->add('ingredient_stock_reservations',['order_id'=>$order,'ingredient_id'=>$id,'unit_code'=>$line['unit'],'quantity'=>$quantity,'status'=>'active','reserved_by'=>$actor,'release_reason'=>null,'released_by'=>null,'consumed_by'=>null,'released_at'=>null,'consumed_at'=>null,'created_at'=>$at,'updated_at'=>$at]);
            $this->reservations[$order][]=$r;
            foreach ($this->eligible($id,until:$until) as $lot) {
                $take=D::min($left,$this->free($lot)); $after=D::sub($cursor,$take);
                $allocationId=$this->add('ingredient_reservation_allocations',['reservation_id'=>$r,'inventory_lot_id'=>$lot,'order_item_id'=>$item,'quantity'=>D::value($take),'cost_per_stock_unit_snapshot'=>$this->lots[$lot]['cost_per_stock_unit'],'held_available_before'=>$cursor,'held_available_after'=>$after,'released_available_before'=>null,'released_available_after'=>null,'status'=>'active','released_at'=>null,'consumed_at'=>null,'created_at'=>$at,'updated_at'=>$at]);
                $this->allocationIds[$r][]=$allocationId;
                $this->held[$lot]=D::add($this->held[$lot] ?? 0,$take); $cursor=$after; $left=D::sub($left,$take);
                if (D::cmp($left,0)===0) break;
            }
            if (D::cmp($left,0)!==0) throw new RuntimeException('Insufficient seed stock for an order reservation.');
        }
    }

    public function finish(string $order, string $status, ?int $actor): void
    {
        $rIds=$this->reservations[$order] ?? []; $at=now()->toDateTimeString(); $document=null;
        if ($status==='consumed') $document=$this->create('issue',$actor,$order,reason:'Order cooking started');
        foreach ($rIds as $reservationId) foreach ($this->allocationIds[$reservationId] ?? [] as $key) {
            $allocation=$this->rows['ingredient_reservation_allocations'][$key];
            $r=$this->rows['ingredient_stock_reservations'][$allocation['reservation_id']]; $id=$r['ingredient_id']; $lot=$allocation['inventory_lot_id']; $qty=$allocation['quantity'];
            if ($status==='released') $this->rows['ingredient_reservation_allocations'][$key]['released_available_before']=$this->availableStockQuantity($id);
            $this->held[$lot]=D::sub($this->held[$lot],$qty);
            if ($status==='consumed') {
                if ($this->lots[$lot]['expiry_date']!==null && $this->lots[$lot]['expiry_date']<now()->toDateString()) throw new RuntimeException('Cannot cook expired seed allocations.');
                $this->reduceLot($lot,$qty);
                $tx=$this->movement($id,$lot,'consumption',D::sub(0,$qty),$actor,'Order cooking started',$order,$order);
                $this->documentLine($document,$tx,$allocation['order_item_id']);
            } else $this->rows['ingredient_reservation_allocations'][$key]['released_available_after']=$this->availableStockQuantity($id);
            $this->rows['ingredient_reservation_allocations'][$key]['status']=$status;
            $this->rows['ingredient_reservation_allocations'][$key][$status==='consumed'?'consumed_at':'released_at']=$at;
            $this->rows['ingredient_reservation_allocations'][$key]['updated_at']=$at;
        }
        foreach ($rIds as $key) {
            $r=&$this->rows['ingredient_stock_reservations'][$key]; $r['status']=$status; $r['updated_at']=$at;
            if ($status==='released') { $r['release_reason']='customer_cancellation_approved'; $r['released_by']=$actor; $r['released_at']=$at; }
            else { $r['consumed_by']=$actor; $r['consumed_at']=$at; }
            unset($r);
        }
    }

    public function examples(array $prices, int $actor): void
    {
        foreach (array_slice(array_keys($this->ingredients),0,3) as $id) {
            if (D::cmp($this->expiredQuantity($id),1)>=0) $this->issue($id,1,$this->ingredients[$id]->quantity_unit,'waste_expired',$actor);
            $lot=$this->id('ingredient_stock_lots'); $at=now()->toDateTimeString();
            $this->lots[$lot]=['inventory_lot_id'=>$lot,'ingredient_stock_id'=>$this->stocks[$id]['ingredient_stock_id'],'lot_type'=>'count_adjustment','batch_code'=>null,'received_at'=>$at,'expiry_date'=>null,'purchase_quantity'=>'2.000000000','purchase_unit'=>$this->ingredients[$id]->quantity_unit,'purchase_to_stock_factor'=>'1.0000','purchase_cost'=>D::mul(2,$prices[$id],2),'quantity_received'=>'2.000','quantity_remaining'=>'2.000','cost_per_stock_unit'=>$prices[$id],'created_by'=>$actor,'created_at'=>$at,'updated_at'=>$at];
            $this->lotIds[$this->stocks[$id]['ingredient_stock_id']][]=$lot;
            $this->movement($id,$lot,'inventory_adjustment',2,$actor,'Seed surplus count / Kiểm kê dư seed');
            $left='1.000';
            foreach ($this->eligible($id,includeExpired:true) as $source) {
                $part=D::min($left,$this->free($source)); $this->reduceLot($source,$part);
                $this->movement($id,$source,'inventory_adjustment',D::sub(0,$part),$actor,'Seed shortage count / Kiểm kê thiếu seed');
                $left=D::sub($left,$part); if (D::cmp($left,0)===0) break;
            }
            if (D::cmp($left,0)!==0) throw new RuntimeException('Insufficient seed count stock.');
        }
        $original=$this->create('receipt',$actor,reason:'Seed receipt / Phiếu nhập seed');
        $originalTx=[];
        foreach (array_slice(array_keys($this->ingredients),0,2) as $id) {
            $this->within($original,[],fn()=>$this->receivePurchase($id,D::div(2,$this->ingredients[$id]->purchase_to_stock_factor,9),$this->ingredients[$id]->purchase_unit,D::mul(2,$prices[$id],2),$actor,expiryDate:now()->addDays(30)->toDateString()));
            $originalTx[]=array_key_last($this->rows['ingredient_stock_transactions']);
        }
        $correction=$this->create('issue',$actor,reason:'Seed correction / Sửa sai seed');
        $this->rows['stock_documents'][$correction]['reverses_document_id']=$original;
        foreach ($originalTx as $txId) {
            $tx=$this->rows['ingredient_stock_transactions'][$txId]; $lot=$tx['inventory_lot_id'];
            $id=array_search($tx['ingredient_stock_id'],array_column($this->stocks,'ingredient_stock_id', 'ingredient_id'),true);
            $this->reduceLot($lot,$tx['quantity']);
            $reverse=$this->movement($id,$lot,'reversal',D::sub(0,$tx['quantity']),$actor,'Seed correction / Sửa sai seed',reverses:$txId);
            $this->documentLine($correction,$reverse);
        }
        // An explicitly synthetic cache correction: no change to physical lot balances.
        $id=array_key_first($this->ingredients); $balance=$this->onHand($id);
        $this->add('ingredient_stock_transactions',['order_id'=>null,'ingredient_stock_id'=>$this->stocks[$id]['ingredient_stock_id'],'inventory_lot_id'=>null,'actor_user_id'=>$actor,'transaction_type'=>'inventory_reconciliation','unit_code'=>$this->ingredients[$id]->quantity_unit,'quantity'=>'1.000','cost_per_stock_unit'=>null,'quantity_before'=>D::add($balance,1),'quantity_after'=>$balance,'reason'=>'Seed balance reconciliation / Đối chiếu số dư seed','reference_code'=>null,'reverses_transaction_id'=>null,'ingredient_name'=>$this->ingredients[$id]->ingredient_name_vi,'quantity_deducted'=>'1.000','created_at'=>now()->toDateTimeString()]);
    }

    public function verify(): void
    {
        foreach ($this->stocks as $id=>$stock) {
            $total='0.000'; foreach ($this->lotIds[$stock['ingredient_stock_id']] ?? [] as $lot) {
                if (D::cmp($this->lots[$lot]['quantity_remaining'],0)<0 || D::cmp($this->free($lot),0)<0) throw new RuntimeException('Invalid seed lot balance.');
                $total=D::add($total,$this->lots[$lot]['quantity_remaining']);
                if (D::cmp($this->held[$lot] ?? 0,$this->lots[$lot]['quantity_remaining'])>0) throw new RuntimeException('Seed holds exceed a lot balance.');
            }
            if (D::cmp($total,$stock['quantity_left'])!==0) throw new RuntimeException('Seed lot sum differs from stock.');
            $expected=$this->initial[$id];
            foreach ($this->rows['ingredient_stock_transactions'] ?? [] as $tx) if ($tx['ingredient_stock_id']===$stock['ingredient_stock_id'] && $tx['transaction_type']!=='inventory_reconciliation') {
                if (D::cmp($expected,$tx['quantity_before'])!==0) throw new RuntimeException('Seed ledger continuity failed.');
                $expected=$tx['quantity_after'];
            }
            if (D::cmp($expected,$total)!==0) throw new RuntimeException('Seed ledger closing differs from lots.');
        }
        foreach ($this->rows['ingredient_stock_reservations'] ?? [] as $id=>$reservation) {
            $sum='0.000'; foreach ($this->allocationIds[$id] ?? [] as $allocationId) {
                $allocation=$this->rows['ingredient_reservation_allocations'][$allocationId];
                if ($allocation['status']!==$reservation['status']) throw new RuntimeException('Seed reservation status mismatch.');
                $sum=D::add($sum,$allocation['quantity']);
            }
            if (D::cmp($sum,$reservation['quantity'])!==0) throw new RuntimeException('Seed reservation allocation is incomplete.');
        }
    }

    public function flush(?callable $progress=null): void
    {
        $this->verify();
        // Only newly generated audit rows are inserted. Existing audit history is never updated.
        $this->rows['ingredient_stock_lots']=array_diff_key($this->lots,$this->originalLots);
        $existingIds=DB::table('ingredient_stocks')->whereIn('ingredient_id',array_keys($this->ingredients))->pluck('ingredient_stock_id')->all();
        $this->rows['ingredient_stocks']=array_filter($this->stocks,fn($row)=>!in_array($row['ingredient_stock_id'],$existingIds,true));
        foreach (['orders','order_items','booking_tables','deliveries','bills','kitchen_order_runs','order_workflow_events','refund_requests','ingredient_stocks','ingredient_stock_lots','ingredient_stock_reservations','ingredient_reservation_allocations','ingredient_stock_transactions','stock_documents','stock_document_items'] as $table) {
            $rows=array_values($this->rows[$table] ?? []);
            foreach (array_chunk($rows,250) as $index=>$chunk) { DB::table($table)->insert($chunk); $progress && $progress($table,min(($index+1)*250,count($rows)),count($rows)); }
        }
        $stockRows=array_values($this->stocks);
        foreach (array_chunk($stockRows,250) as $chunk) DB::table('ingredient_stocks')->upsert($chunk,['ingredient_stock_id'],['quantity_left','updated_at']);
        foreach (array_chunk(array_values(array_intersect_key($this->lots,$this->originalLots)),250) as $chunk) DB::table('ingredient_stock_lots')->upsert($chunk,['inventory_lot_id'],['quantity_remaining','updated_at']);
    }
}
