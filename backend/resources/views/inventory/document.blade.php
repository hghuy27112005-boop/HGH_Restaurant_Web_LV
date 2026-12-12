<!DOCTYPE html><html lang="{{ $english ? 'en' : 'vi' }}"><head><meta charset="utf-8"><style>
@page { margin: 28px 30px; } body { font-family: DejaVu Serif, serif; font-size: 10px; color: #000; }
h1 { font-size: 18px; margin: 22px 0 3px; text-align: center; } .center { text-align:center; } .right { text-align:right; }
table { border-collapse: collapse; width:100%; } .items th,.items td { border:1px solid #000; padding:5px 3px; overflow-wrap:break-word; font-size:8px; }
.items thead { display:table-header-group; } tr { page-break-inside:avoid; } .signature td { text-align:center; vertical-align:top; padding:8px 3px; } .footer { page-break-inside:avoid; } .note { font-size:10px; margin-top:38px; text-align:justify; }
</style></head><body>
@php
$receipt = $document->kind === 'receipt';
$label = fn ($vi, $en) => $english ? $en : $vi;
$number = fn ($n, $scale = 3) => $n === null ? '' : ($scale > 0 ? rtrim(rtrim(\App\Support\StockDecimal::format($n, $scale, $english), '0'), $english ? '.' : ',') : \App\Support\StockDecimal::format($n, $scale, $english));
$quantityNumber = fn ($n) => $n === null ? '' : rtrim(rtrim(\App\Support\StockDecimal::value($n, 9), '0'), '.');
$currency = $english ? 'VND' : 'đ';
$unitLabel = fn ($unit) => ['bottle' => $label('chai', 'bottle'), 'bag' => $label('bịch', 'bag'), 'carton' => $label('thùng', 'carton')][$unit] ?? $unit;
@endphp
<div class="right"><b>{{ $label('Mẫu số', 'Form No.') }} {{ $receipt ? '01' : '02' }} - VT</b><br>
<i>{{ $receipt ? '(Kèm theo Thông tư số 99/2025/TT-BTC' : '(Ban hành theo Thông tư số 200/2014/TT-BTC' }}<br>
{{ $receipt ? 'ngày 27 tháng 10 năm 2025 của Bộ trưởng Bộ Tài chính)' : 'Ngày 22/12/2014 của Bộ Tài chính)' }}</i></div>
<h1>{{ $receipt ? $label('PHIẾU NHẬP KHO', 'STOCK RECEIPT') : $label('PHIẾU XUẤT KHO', 'STOCK ISSUE') }}</h1>
<div class="center"><i>{{ $document->document_date->format('d/m/Y') }}</i><br>{{ $label('Số', 'No.') }}: {{ $document->code }}</div>
<br>
<table class="items"><thead><tr>
<th rowspan="2" style="width:4%">{{ $label('STT', 'No.') }}</th>
<th rowspan="2" style="width:19%">{{ $label('Tên nguyên liệu', 'Ingredient name') }}</th>
<th rowspan="2" style="width:10%">{{ $label('Mã nguyên liệu', 'Ingredient code') }}</th>
<th rowspan="2" style="width:14%">{{ $receipt ? $label('Mã lô nhập', 'Receipt lot code') : $label('Mã lô xuất', 'Source lot code') }}</th>
@if($receipt)<th rowspan="2" style="width:10%">{{ $label('Hạn sử dụng', 'Expiry date') }}</th>@endif
<th rowspan="2" style="width:7%">{{ $label('Đơn vị mua', 'Purchase unit') }}</th>
<th colspan="2">{{ $label('Số lượng', 'Quantity') }}</th>
<th rowspan="2" style="width:11%">{{ $label('Đơn giá', 'Unit price') }} ({{ $currency }})</th><th rowspan="2" style="width:11%">{{ $label('Thành tiền', 'Amount') }} ({{ $currency }})</th></tr>
<tr><th>{{ $label('Theo chứng từ', 'Per document') }}</th><th>{{ $receipt ? $label('Thực nhập', 'Received') : $label('Thực xuất', 'Issued') }}</th></tr>
</thead><tbody>
@foreach($document->items as $item)<tr>
<td class="center">{{ $loop->iteration }}</td><td>{{ $english ? $item->name_en : $item->name_vi }}</td><td>{{ $item->ingredient_code }}</td><td>{{ $item->batch_code ?: '#'.$item->inventory_lot_id }}</td>
@if($receipt)<td>{{ $item->expiry_date }}</td>@endif
<td class="center">{{ ['bottle' => $label('Chai', 'Bottle'), 'bag' => $label('Bịch', 'Bag'), 'carton' => $label('Thùng', 'Carton')][$item->unit] ?? $item->unit }}</td>
<td class="right">{{ $item->document_quantity === null ? '' : $quantityNumber($item->document_quantity).' '.$unitLabel($item->unit) }}</td><td class="right">{{ $quantityNumber($item->actual_quantity).' '.$unitLabel($item->unit) }}</td><td class="right">{{ $item->unit_price === null ? $label('Chưa rõ', 'Unknown') : $number($item->unit_price, 6).' '.$currency.'/'.$unitLabel($item->unit) }}</td><td class="right">{{ $item->amount === null ? $label('Chưa rõ', 'Unknown') : $number($item->amount, 2).' '.$currency }}</td></tr>@endforeach
<tr><td colspan="{{ $receipt ? 9 : 8 }}" class="center"><b>{{ $label('Tổng cộng', 'Grand total') }}</b></td><td class="right">{{ $document->cost_complete ? $number($document->total, 2).' '.$currency : $label('Chưa đủ giá vốn', 'Incomplete cost') }}</td></tr></tbody></table>
@if(!$receipt)<p>{{ $label('Lý do xuất kho', 'Issue reason') }}: {{ $document->order_id ? $label('Chế biến theo đơn ', 'Cooking for order ').$document->order_id : (['waste_damage' => $label('Hư hỏng', 'Damage'), 'waste_expired' => $label('Hết hạn', 'Expired'), 'internal_use' => $label('Dùng nội bộ', 'Internal use'), 'supplier_return' => $label('Trả nhà cung cấp', 'Supplier return')][$document->reason] ?? $document->reason) }}</p>@endif
<div class="footer"><p>- {{ $label('Tổng số tiền (viết bằng chữ)', 'Total amount in words') }}: {{ $document->cost_complete ? ($english ? \App\Support\StockMoneyWords::english($document->total) : \App\Support\StockMoneyWords::vietnamese($document->total)) : $label('Chưa đủ dữ liệu giá vốn.', 'Cost data is incomplete.') }}</p>
<p>- {{ $label('Số chứng từ gốc kèm theo', 'Original supporting documents') }}: ........................................................</p>
<div class="right"><i>{{ $label('Ngày… tháng… năm…', 'Date……………………') }}</i></div>
<table class="signature"><tr><td><b>{{ $label('Người lập phiếu', 'Prepared by') }}</b><br><i>{{ $label('(Ký, họ tên)', '(Signature, full name)') }}</i><br><br>Admin</td>
<td><b>{{ $receipt ? $label('Người giao hàng', 'Delivered by') : $label('Người nhận hàng', 'Received by') }}</b><br><i>{{ $label('(Ký, họ tên)', '(Signature, full name)') }}</i></td>
<td><b>{{ $label('Thủ kho', 'Storekeeper') }}</b><br><i>{{ $label('(Ký, họ tên)', '(Signature, full name)') }}</i></td>
<td><b>{{ $label('Kế toán trưởng', 'Chief accountant') }}</b><br>{{ $label('(Hoặc bộ phận có nhu cầu nhập)', '(Or requesting department)') }}<br><i>{{ $label('(Ký, họ tên)', '(Signature, full name)') }}</i></td>
@if(!$receipt)<td><b>{{ $label('Giám đốc', 'Director') }}</b><br><i>{{ $label('(Ký, họ tên)', '(Signature, full name)') }}</i></td>@endif</tr></table>
@if($receipt)<p class="note"><b>Ghi chú:</b> Tùy theo đặc điểm hoạt động sản xuất kinh doanh và yêu cầu quản lý của đơn vị mình, doanh nghiệp được xây dựng, thiết kế biểu mẫu chứng từ kế toán.</p>@endif
</div></body></html>
