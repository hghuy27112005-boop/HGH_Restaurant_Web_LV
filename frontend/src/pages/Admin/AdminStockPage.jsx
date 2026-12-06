import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import axiosInstance from '../../services/api';
import { AdminPageShell } from '../../components/AdminUI';
import { Card, Modal } from '../../components/Shared';

const emptyForm = { ingredient_id: '', purchase_quantity: '', purchase_unit: '', purchase_cost: '', batch_code: '', expiry_date: '', quantity: '', counted_quantity: '', reason: '', reference_code: '' };

export default function AdminStockPage() {
    const { t, i18n } = useTranslation();
    const en = i18n.resolvedLanguage?.startsWith('en');
    const [rows, setRows] = useState([]);
    const [history, setHistory] = useState([]);
    const [view, setView] = useState('stock');
    const [action, setAction] = useState('receive');
    const [actionOpen, setActionOpen] = useState(false);
    const [approvalIngredient, setApprovalIngredient] = useState(null);
    const [form, setForm] = useState(emptyForm);
    const [approval, setApproval] = useState({});
    const [reverseReasons, setReverseReasons] = useState({});
    const [sortConfig, setSortConfig] = useState({ key: 'serial', direction: 'asc' });
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    const copy = en ? {
        title: 'Inventory', stock: 'Balances', history: 'Ledger', receive: 'Receive stock', issue: 'Issue stock', count: 'Count adjustment',
        ingredient: 'Ingredient', choose: 'Select ingredient', quantity: 'Purchase quantity', purchaseUnit: 'Purchase unit', cost: 'Purchase total',
        reason: 'Reason', reference: 'Reference code', actor: 'Operator ID', save: 'Record transaction', onHand: 'Physical on hand', reserved: 'Reserved for orders', available: 'Available',
        status: 'Approval', pending: 'Pending approval', approved: 'Approved', rejected: 'Rejected', approve: 'Approve ingredient', nameVi: 'Vietnamese name', nameEn: 'English name', kind: 'Type', solid: 'Solid', liquid: 'Liquid',
        unit: 'Standard unit', factor: 'Stock units per purchase unit', basis: 'Recipe basis', input: 'Raw input weight', edible: 'Edible weight', yield: 'Yield percentage',
        countQuantity: 'Physical counted quantity', issueQuantity: 'Quantity to issue', damage: 'Damaged', expired: 'Expired', internal: 'Internal use', supplier: 'Return to supplier',
        noRows: 'No ingredients in the catalog yet.', noHistory: 'No inventory transactions yet.', failed: 'Could not complete the inventory action.', date: 'Recorded at', movement: 'Movement', before: 'Before', after: 'After',
        reverse: 'Reverse', correctionReason: 'Correction reason', approvalRequired: 'Confirm both names, solid/liquid type, purchase unit, conversion factor, and recipe basis first.',
        batch: 'Batch / lot code', expiry: 'Expiry date', received: 'Received', remaining: 'Remaining in lot', noLots: 'No receipt lots recorded.',
        receipt: 'Receipt', consumption: 'Order consumption', inventory_adjustment: 'Count adjustment', inventory_reconciliation: 'Lot balance reconciliation', reversal: 'Reversal',
        lineCost: 'Recorded cost', orderRef: 'Order',
        lotCost: 'Cost per stock unit',
        purchaseSpec: 'Purchase', purchaseCost: 'Receipt total',
        number: 'No.', stockUnit: 'Stock unit', purchaseConversion: 'Purchase / conversion', latestPurchase: 'Latest purchase price', lotCount: 'Lots', actions: 'Actions', sortAscending: 'Sort ascending', sortDescending: 'Sort descending', approvalAction: 'Approve', listHeading: 'Ingredient balances', noApprovedIngredients: 'Approve an ingredient before recording stock movements.',
        approvalGuide: 'Pending ingredients already exist in the catalog but cannot be moved or used in published recipes. Confirm both names, solid → g or liquid → ml, purchase unit and standard-unit conversion factor, and recipe basis. Enter yield only for edible-weight basis. Approval configures the ingredient; it does not add stock.',
        movementGuide: 'Receipt adds purchase quantity × conversion factor (shown below) and creates a lot; total cost is required, while batch and expiry are optional. Issue requires a reason. Count uses the physical counted balance and a reason; the system records the difference.',
        balanceGuide: 'On hand is the lot balance; reserved is held for orders; available excludes reservations and expired lots. A reconciliation warning means the lot totals disagree, so perform a physical count before another movement.',
    } : {
        title: 'Kho nguyên liệu', stock: 'Số dư', history: 'Sổ giao dịch', receive: 'Nhập kho', issue: 'Xuất kho', count: 'Điều chỉnh kiểm kê',
        ingredient: 'Nguyên liệu', choose: 'Chọn nguyên liệu', quantity: 'Số lượng mua', purchaseUnit: 'Đơn vị mua', cost: 'Tổng tiền nhập',
        reason: 'Lý do', reference: 'Mã tham chiếu', actor: 'Mã người thao tác', save: 'Ghi giao dịch', onHand: 'Tồn thực tế', reserved: 'Đang giữ cho đơn', available: 'Khả dụng',
        status: 'Duyệt', pending: 'Chờ duyệt', approved: 'Đã duyệt', rejected: 'Đã từ chối', approve: 'Duyệt nguyên liệu', nameVi: 'Tên tiếng Việt', nameEn: 'Tên tiếng Anh', kind: 'Loại', solid: 'Rắn', liquid: 'Lỏng',
        unit: 'Đơn vị chuẩn', factor: 'Đơn vị tồn trên mỗi đơn vị mua', basis: 'Cơ sở định lượng công thức', input: 'Khối lượng đầu vào', edible: 'Phần ăn được', yield: 'Tỷ lệ thu hồi (%)',
        countQuantity: 'Lượng kiểm đếm thực tế', issueQuantity: 'Lượng xuất', damage: 'Hư hỏng', expired: 'Hết hạn', internal: 'Dùng nội bộ', supplier: 'Trả nhà cung cấp',
        noRows: 'Chưa có nguyên liệu trong danh mục.', noHistory: 'Chưa có giao dịch kho.', failed: 'Không thể ghi giao dịch kho.', date: 'Thời điểm', movement: 'Loại giao dịch', before: 'Trước', after: 'Sau',
        reverse: 'Đảo giao dịch', correctionReason: 'Lý do sửa sai', approvalRequired: 'Hãy xác nhận hai tên, loại rắn/lỏng, đơn vị mua, hệ số quy đổi và cơ sở công thức trước.',
        batch: 'Mã lô', expiry: 'Hạn sử dụng', received: 'Ngày nhận', remaining: 'Còn trong lô', noLots: 'Chưa có lô nhập kho.',
        receipt: 'Nhập kho', consumption: 'Tiêu thụ theo đơn', inventory_adjustment: 'Điều chỉnh kiểm kê', inventory_reconciliation: 'Đối chiếu tồn lô', reversal: 'Đảo giao dịch',
        lineCost: 'Giá vốn ghi nhận', orderRef: 'Đơn hàng',
        lotCost: 'Giá vốn mỗi đơn vị tồn',
        purchaseSpec: 'Quy cách nhập', purchaseCost: 'Tổng tiền nhập',
        number: 'STT', stockUnit: 'Đơn vị tồn', purchaseConversion: 'Đơn vị mua / quy đổi', latestPurchase: 'Giá nhập gần nhất', lotCount: 'Số lô', actions: 'Thao tác', sortAscending: 'Sắp xếp tăng dần', sortDescending: 'Sắp xếp giảm dần', approvalAction: 'Duyệt', listHeading: 'Danh mục và tồn nguyên liệu', noApprovedIngredients: 'Hãy duyệt nguyên liệu trước khi ghi giao dịch kho.',
        approvalGuide: 'Nguyên liệu chờ duyệt đã có trong danh mục nhưng chưa thể nhập/xuất hoặc dùng trong công thức bán. Xác nhận tên Việt/Anh, loại rắn → g hoặc lỏng → ml, đơn vị mua và hệ số đổi sang đơn vị chuẩn, cùng cơ sở công thức. Chỉ nhập tỷ lệ thu hồi nếu chọn phần ăn được. Duyệt chỉ hoàn tất cấu hình, không tạo tồn kho.',
        movementGuide: 'Phiếu nhập cộng số lượng mua × hệ số quy đổi (hiển thị bên dưới) và tạo một lô; cần tổng tiền nhập, mã lô và hạn dùng là tùy chọn. Phiếu xuất bắt buộc có lý do. Kiểm kê nhập số lượng thực đếm và lý do; hệ thống tự ghi chênh lệch.',
        balanceGuide: 'Tồn thực tế là tổng số dư các lô; đang giữ là lượng giữ cho đơn; khả dụng đã trừ lượng giữ và các lô hết hạn. Nếu có cảnh báo lệch lô, hãy kiểm đếm thực tế trước khi ghi giao dịch tiếp.',
    };
    const selected = rows.find(row => String(row.ingredient_id) === String(form.ingredient_id));

    const load = async () => {
        try {
            const [stockResponse, historyResponse] = await Promise.all([
                axiosInstance.get('/admin/stocks/ingredients/by-date'),
                axiosInstance.get('/admin/stocks/ingredients/history'),
            ]);
            setRows(stockResponse.data?.data ?? []);
            setHistory(historyResponse.data?.data ?? []);
        } catch (e) { setError(e.response?.data?.message || copy.failed); }
    };
    useEffect(() => { load(); }, []);

    const update = (key, value) => setForm(current => ({ ...current, [key]: value }));
    const submit = async (event) => {
        event.preventDefault(); setBusy(true); setError('');
        try {
            if (action === 'receive') await axiosInstance.post('/admin/stocks/ingredients/receive', { ingredient_id: Number(form.ingredient_id), purchase_quantity: Number(form.purchase_quantity), purchase_unit: form.purchase_unit, purchase_cost: Number(form.purchase_cost), batch_code: form.batch_code || undefined, expiry_date: form.expiry_date || undefined, reference_code: form.reference_code || undefined });
            if (action === 'issue') await axiosInstance.post('/admin/stocks/ingredients/issue', { ingredient_id: Number(form.ingredient_id), quantity: Number(form.quantity), unit: selected?.unit_code, reason: form.reason, reference_code: form.reference_code || undefined });
            if (action === 'adjust') await axiosInstance.post('/admin/stocks/ingredients/adjust', { ingredient_id: Number(form.ingredient_id), counted_quantity: Number(form.counted_quantity), unit: selected?.unit_code, reason: form.reason, reference_code: form.reference_code || undefined });
            setForm(emptyForm); setActionOpen(false); await load();
        } catch (e) { setError(e.response?.data?.message || Object.values(e.response?.data?.errors || {}).flat().join(' ') || copy.failed); }
        finally { setBusy(false); }
    };
    const approve = async (ingredient) => {
        const data = approval[ingredient.ingredient_id] || {};
        if (!String(data.nameVi || ingredient.ingredient_name_vi || '').trim()
            || !String(data.nameEn || ingredient.ingredient_name_en || '').trim()
            || !['solid', 'liquid'].includes(data.kind)
            || !String(data.purchaseUnit || '').trim()
            || !(Number(data.factor) > 0)
            || !['input_weight', 'edible_weight'].includes(data.basis)
            || (data.basis === 'edible_weight' && !(Number(data.yield) > 0 && Number(data.yield) <= 100))) {
            setError(copy.approvalRequired);
            return;
        }
        setBusy(true); setError('');
        try {
            await axiosInstance.put(`/admin/stocks/ingredients/${ingredient.ingredient_id}/approve`, {
                ingredient_name: data.nameEn.trim(),
                ingredient_name_vi: data.nameVi.trim(),
                stock_kind: data.kind, quantity_unit: data.kind === 'liquid' ? 'ml' : 'g',
                purchase_unit: data.purchaseUnit.trim(), purchase_to_stock_factor: Number(data.factor),
                preparation_basis: data.basis, yield_percent: data.yield ? Number(data.yield) : null,
            });
            setApprovalIngredient(null);
            await load();
        } catch (e) { setError(e.response?.data?.message || Object.values(e.response?.data?.errors || {}).flat().join(' ') || copy.failed); }
        finally { setBusy(false); }
    };
    const reverse = async (row) => {
        const reason = reverseReasons[row.transaction_id]?.trim();
        if (!reason) return;
        setBusy(true); setError('');
        try { await axiosInstance.post(`/admin/stocks/transactions/${row.transaction_id}/reverse`, { reason }); await load(); }
        catch (e) { setError(e.response?.data?.message || Object.values(e.response?.data?.errors || {}).flat().join(' ') || copy.failed); }
        finally { setBusy(false); }
    };

    const inputClass = 'inventory-stock-control w-full min-h-11 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 focus:border-red-500 focus:outline-none';
    const labelClass = 'mb-1 block text-sm font-medium text-gray-700';
    const tabClass = active => `min-h-11 rounded-lg px-4 py-2 text-sm font-semibold transition-colors ${active ? 'bg-red-600 text-white hover:bg-red-700' : 'inventory-stock-secondary border border-red-600 bg-white text-red-600 hover:bg-red-50'}`;
    const openAction = (nextAction) => {
        setAction(nextAction);
        setForm(current => ({ ...emptyForm, ingredient_id: current.ingredient_id, purchase_unit: selected?.purchase_unit || '' }));
        setActionOpen(true);
    };
    const serialRows = [...rows].sort((a, b) => {
        const aCreated = a.created_at ? new Date(a.created_at).getTime() : Number.NaN;
        const bCreated = b.created_at ? new Date(b.created_at).getTime() : Number.NaN;
        if (Number.isFinite(aCreated) && Number.isFinite(bCreated) && aCreated !== bCreated) return aCreated - bCreated;
        if (Number.isFinite(aCreated) !== Number.isFinite(bCreated)) return Number.isFinite(aCreated) ? -1 : 1;
        return Number(a.ingredient_id) - Number(b.ingredient_id);
    });
    const serialById = new Map(serialRows.map((row, index) => [Number(row.ingredient_id), index + 1]));
    const latestPurchaseFor = (row) => [...(row.lots || [])]
        .filter(lot => Number(lot.purchase_quantity) > 0 && Number.isFinite(Number(lot.purchase_cost)))
        .sort((a, b) => new Date(b.received_at || 0).getTime() - new Date(a.received_at || 0).getTime()
            || Number(b.inventory_lot_id) - Number(a.inventory_lot_id))[0];
    const sortableKeys = new Set(['serial', 'name', 'on_hand', 'reserved', 'available', 'latest_price', 'lots']);
    const sortValue = (row, key) => {
        const latest = latestPurchaseFor(row);
        switch (key) {
            case 'serial': return serialById.get(Number(row.ingredient_id)) || 0;
            case 'name': return String((en ? row.ingredient_name_en : row.ingredient_name_vi) || '').toLocaleLowerCase();
            case 'on_hand': return Number(row.on_hand) || 0;
            case 'reserved': return Number(row.reserved) || 0;
            case 'available': return Number(row.available) || 0;
            case 'latest_price': return latest ? Number(latest.purchase_cost) / Number(latest.purchase_quantity) : -1;
            case 'lots': return (row.lots || []).length;
            default: return '';
        }
    };
    const sortedRows = [...rows].sort((a, b) => {
        const left = sortValue(a, sortConfig.key);
        const right = sortValue(b, sortConfig.key);
        const compared = typeof left === 'string' ? left.localeCompare(String(right), en ? 'en' : 'vi') : Number(left) - Number(right);
        return (sortConfig.direction === 'asc' ? compared : -compared)
            || Number(a.ingredient_id) - Number(b.ingredient_id);
    });
    const changeSort = (key) => {
        if (!sortableKeys.has(key)) return;
        setSortConfig(current => ({ key, direction: current.key === key && current.direction === 'asc' ? 'desc' : 'asc' }));
    };
    const sortableHeader = ({ key, label, sortable, width }) => <th scope="col" aria-sort={sortable && sortConfig.key === key ? (sortConfig.direction === 'asc' ? 'ascending' : 'descending') : 'none'} className={`${width} max-w-40 px-3 py-2.5 text-left align-middle text-xs font-semibold uppercase tracking-wide text-white sm:px-4`}>
        {sortable ? <button type="button" onClick={() => changeSort(key)} className="flex min-h-10 w-full items-center justify-between gap-1 text-left text-white hover:text-red-100" aria-label={`${label} · ${sortConfig.key === key && sortConfig.direction === 'asc' ? copy.sortDescending : copy.sortAscending}`}>
            <span className="min-w-0 whitespace-normal break-words leading-tight">{label}</span>
            <span aria-hidden="true" className="inline-flex shrink-0 flex-col items-center justify-center text-[9px] leading-[8px]">
                <span className={sortConfig.key === key && sortConfig.direction === 'asc' ? 'opacity-100' : 'opacity-50'}>▲</span>
                <span className={sortConfig.key === key && sortConfig.direction === 'desc' ? 'opacity-100' : 'opacity-50'}>▼</span>
            </span>
        </button> : <span className="block whitespace-normal break-words leading-tight">{label}</span>}
    </th>;
    const sortedLotsForDisplay = (row) => [...(row.lots || [])].sort((a, b) => {
        const aExpiry = a.expiry_date || '9999-12-31';
        const bExpiry = b.expiry_date || '9999-12-31';
        return aExpiry.localeCompare(bExpiry) || new Date(a.received_at || 0) - new Date(b.received_at || 0);
    });
    const formatMoney = (value) => Number(value).toLocaleString(en ? 'en-US' : 'vi-VN', { maximumFractionDigits: 2 });
    const approvedIngredientsExist = rows.some(row => row.approval_status === 'approved');
    const columns = [
        { key: 'serial', label: copy.number, sortable: true, width: 'w-12' },
        { key: 'name', label: copy.ingredient, sortable: true, width: 'w-44' },
        { key: 'unit', label: copy.stockUnit, width: 'w-16' },
        { key: 'on_hand', label: copy.onHand, sortable: true, width: 'w-24' },
        { key: 'reserved', label: copy.reserved, sortable: true, width: 'w-24' },
        { key: 'available', label: copy.available, sortable: true, width: 'w-24' },
        { key: 'purchase', label: copy.purchaseConversion, width: 'w-28' },
        { key: 'latest_price', label: copy.latestPurchase, sortable: true, width: 'w-44' },
        { key: 'lots', label: copy.lotCount, sortable: true, width: 'w-16' },
        { key: 'status', label: copy.status, width: 'w-24' },
        { key: 'actions', label: copy.actions, width: 'w-20' },
    ];

    return <AdminPageShell title={copy.title} actions={<div className="flex flex-wrap gap-2">
        <button className={tabClass(view === 'stock')} onClick={() => setView('stock')}>{copy.stock}</button>
        <button className={tabClass(view === 'history')} onClick={() => setView('history')}>{copy.history}</button>
    </div>}>
        {view === 'stock' ? <div className="inventory-stock-page space-y-4">
            <aside role="note" className="space-y-1 rounded-xl border border-gray-200 bg-white p-3 text-sm text-gray-700 shadow-sm">
                <p>{copy.approvalGuide}</p><p>{copy.movementGuide}</p><p>{copy.balanceGuide}</p>
            </aside>
            <section className="inventory-stock-table overflow-hidden rounded-xl border border-gray-100 bg-white shadow-sm">
                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 p-4">
                    <div><h2 className="text-lg font-semibold text-gray-900">{copy.listHeading}</h2><p className="text-sm text-gray-500">{rows.length} · {rows.filter(row => row.approval_status !== 'approved').length} {copy.pending}</p></div>
                    <div className="flex flex-wrap gap-2">
                        <button type="button" onClick={() => openAction('receive')} disabled={!approvedIngredientsExist} className="min-h-11 rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-red-700 disabled:opacity-50">{copy.receive}</button>
                        <button type="button" onClick={() => openAction('issue')} disabled={!approvedIngredientsExist} className="inventory-stock-secondary min-h-11 rounded-lg border border-red-600 bg-white px-4 py-2 text-sm font-semibold text-red-600 transition-colors hover:bg-red-50 disabled:opacity-50">{copy.issue}</button>
                        <button type="button" onClick={() => openAction('adjust')} disabled={!approvedIngredientsExist} className="inventory-stock-secondary min-h-11 rounded-lg border border-red-600 bg-white px-4 py-2 text-sm font-semibold text-red-600 transition-colors hover:bg-red-50 disabled:opacity-50">{copy.count}</button>
                    </div>
                </div>
                {!approvedIngredientsExist && rows.length > 0 && <p className="border-b border-gray-200 px-4 py-3 text-sm text-amber-800">{copy.noApprovedIngredients}</p>}
                <div className="max-w-full overflow-x-auto overscroll-x-contain" role="region" aria-label={copy.listHeading} tabIndex={0}>
                    <table className="w-full min-w-[1100px] table-fixed text-sm">
                        <thead className="bg-red-600"><tr>
                            {columns.map(column => sortableHeader(column))}
                        </tr></thead>
                        <tbody>{sortedRows.map(row => {
                            const latest = latestPurchaseFor(row);
                            const latestUnitPrice = latest ? Number(latest.purchase_cost) / Number(latest.purchase_quantity) : null;
                            const lots = sortedLotsForDisplay(row);
                            return <tr key={row.ingredient_id} className="inventory-stock-table-row border-b border-gray-100 align-top hover:bg-gray-50">
                                <td className="whitespace-nowrap px-3 py-3 text-gray-500 sm:px-4">{serialById.get(Number(row.ingredient_id))}</td>
                                <td className="break-words px-3 py-3 font-semibold text-gray-900 sm:px-4">{en ? row.ingredient_name_en : row.ingredient_name_vi}</td>
                                <td className="whitespace-nowrap px-3 py-3 font-medium sm:px-4">{row.unit_code || '—'}</td>
                                <td className="whitespace-nowrap px-3 py-3 text-right sm:px-4">{row.on_hand} {row.unit_code}</td>
                                <td className="whitespace-nowrap px-3 py-3 text-right sm:px-4">{row.reserved} {row.unit_code}</td>
                                <td className="whitespace-nowrap px-3 py-3 text-right font-semibold sm:px-4">{row.available} {row.unit_code}</td>
                                <td className="whitespace-normal break-words px-3 py-3 sm:px-4">{row.purchase_unit || '—'}<span className="block text-xs text-gray-500">{row.purchase_to_stock_factor || '—'} {row.unit_code || ''}/{row.purchase_unit || '—'}</span></td>
                                <td className="whitespace-normal break-words px-3 py-3 sm:px-4">{latest ? <><div>{formatMoney(latestUnitPrice)} VND/{latest.purchase_unit}</div><div className="text-xs text-gray-500">{copy.lotCost}: {formatMoney(latest.cost_per_stock_unit)} VND/{row.unit_code}</div><div className="text-xs text-gray-500">{latest.received_at ? new Date(latest.received_at).toLocaleDateString(en ? 'en-US' : 'vi-VN') : '—'}</div></> : '—'}</td>
                                <td className="px-3 py-3 sm:px-4"><details><summary className="min-h-9 cursor-pointer rounded px-2 py-1 hover:bg-gray-100">{row.lots?.length || 0}</summary>{lots.length ? <ul className="min-w-64 space-y-1 py-2 text-xs">{lots.map(lot => <li key={lot.inventory_lot_id} className="border-t border-gray-100 pt-1"><b>{lot.batch_code || `#${lot.inventory_lot_id}`}</b> · {copy.remaining}: {lot.quantity_remaining} {row.unit_code} · {copy.expiry}: {lot.expiry_date || '—'} · {copy.received}: {lot.received_at ? new Date(lot.received_at).toLocaleDateString(en ? 'en-US' : 'vi-VN') : '—'}</li>)}</ul> : <span className="text-xs text-gray-500">{copy.noLots}</span>}</details>{row.lots_reconciled === false && <span className="mt-1 block max-w-48 text-xs text-amber-800">{en ? 'Count required: lot totals disagree.' : 'Cần kiểm kê: tổng lô đang lệch.'}</span>}</td>
                                <td className="whitespace-normal break-words px-3 py-3 sm:px-4">{copy[row.approval_status] || row.approval_status}</td>
                                <td className="px-3 py-3 sm:px-4">{row.approval_status !== 'approved' ? <button type="button" onClick={() => setApprovalIngredient(row)} className="inventory-stock-secondary min-h-10 rounded-lg border border-red-600 px-2 py-1 text-sm font-semibold text-red-600 hover:bg-red-50">{copy.approvalAction}</button> : '—'}</td>
                            </tr>;
                        })}</tbody>
                    </table>
                </div>
                {!rows.length && <p className="py-8 text-center text-gray-500">{copy.noRows}</p>}
            </section>
        </div> : <div className="inventory-stock-page space-y-3">{history.length ? history.map(row => <Card key={row.transaction_id}>
            <div className="flex flex-wrap items-center justify-between gap-2"><strong>{en ? row.ingredient_name_en : row.ingredient_name_vi} · {copy[row.type] || row.type}</strong><span className="text-sm text-gray-500">{row.created_at ? new Date(row.created_at).toLocaleString(en ? 'en-US' : 'vi-VN') : ''}</span></div>
            <p className="text-sm text-gray-700">{copy.before}: {row.quantity_before} {row.unit_code} → {copy.after}: {row.quantity_after} {row.unit_code} · {copy.batch}: {row.batch_code || (row.inventory_lot_id ? `#${row.inventory_lot_id}` : '—')} · {copy.expiry}: {row.expiry_date || '—'} · {copy.reason}: {row.reason || '—'} · {copy.reference}: {row.reference_code || '—'} · {copy.actor}: {row.actor ?? '—'}</p>
            {row.cost_per_stock_unit !== null && <p className="text-xs text-gray-600">{copy.orderRef}: {row.order_id || '—'} · {copy.lotCost}: {row.cost_per_stock_unit}/{row.unit_code} · {copy.lineCost}: {row.extended_cost}</p>}
            <div className="mt-3 flex flex-wrap gap-2"><input className={`${inputClass} max-w-md`} maxLength={500} aria-label={copy.correctionReason} placeholder={copy.correctionReason} value={reverseReasons[row.transaction_id] || ''} onChange={e => setReverseReasons(r => ({ ...r, [row.transaction_id]: e.target.value }))} /><button disabled={busy || !reverseReasons[row.transaction_id]?.trim()} onClick={() => reverse(row)} className="min-h-11 rounded-lg border border-red-600 px-4 text-sm font-semibold text-red-700 disabled:opacity-50">{copy.reverse}</button></div>
        </Card>) : <p className="py-8 text-center text-gray-500">{copy.noHistory}</p>}</div>}
        <Modal isOpen={actionOpen} title={action === 'adjust' ? copy.count : copy[action]} className="max-w-3xl" showHeaderClose onClose={() => setActionOpen(false)}>
            <form onSubmit={submit} className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label className="sm:col-span-2"><span className={labelClass}>{copy.ingredient}</span><select required className={inputClass} value={form.ingredient_id} onChange={e => { const row = rows.find(r => String(r.ingredient_id) === e.target.value); setForm({ ...emptyForm, ingredient_id: e.target.value, purchase_unit: row?.purchase_unit || '' }); }}><option value="">{copy.choose}</option>{rows.filter(row => row.approval_status === 'approved').map(row => <option key={row.ingredient_id} value={row.ingredient_id}>{en ? row.ingredient_name_en : row.ingredient_name_vi} ({row.unit_code})</option>)}</select></label>
                {action === 'receive' ? <>
                    <label><span className={labelClass}>{copy.quantity}</span><input className={inputClass} type="number" min="0.001" step="any" required value={form.purchase_quantity} onChange={e => update('purchase_quantity', e.target.value)} /></label>
                    <label><span className={labelClass}>{copy.purchaseUnit}</span><input className={inputClass} required maxLength={32} value={form.purchase_unit} onChange={e => update('purchase_unit', e.target.value)} /></label>
                    <label><span className={labelClass}>{copy.cost}</span><input className={inputClass} type="number" min="0" step="any" required value={form.purchase_cost} onChange={e => update('purchase_cost', e.target.value)} /></label>
                    <label><span className={labelClass}>{copy.batch}</span><input className={inputClass} maxLength={100} value={form.batch_code} onChange={e => update('batch_code', e.target.value)} /></label>
                    <label><span className={labelClass}>{copy.expiry}</span><input className={inputClass} type="date" value={form.expiry_date} onChange={e => update('expiry_date', e.target.value)} /></label>
                    <p className="self-end pb-2 text-sm text-gray-600 sm:col-span-2">{selected ? `→ ${Number(form.purchase_quantity || 0) * Number(selected.purchase_to_stock_factor || 0)} ${selected.unit_code} (${selected.purchase_to_stock_factor} ${selected.unit_code}/${selected.purchase_unit})` : ''}</p>
                </> : action === 'issue' ? <>
                    <label><span className={labelClass}>{copy.issueQuantity} ({selected?.unit_code})</span><input className={inputClass} type="number" min="0.001" step="any" required value={form.quantity} onChange={e => update('quantity', e.target.value)} /></label>
                    <label><span className={labelClass}>{copy.reason}</span><select className={inputClass} required value={form.reason} onChange={e => update('reason', e.target.value)}><option value="" />{[['waste_damage', copy.damage], ['waste_expired', copy.expired], ['internal_use', copy.internal], ['supplier_return', copy.supplier]].map(([v,l]) => <option key={v} value={v}>{l}</option>)}</select></label>
                </> : <>
                    <label><span className={labelClass}>{copy.countQuantity} ({selected?.unit_code})</span><input className={inputClass} type="number" min="0" step="any" required value={form.counted_quantity} onChange={e => update('counted_quantity', e.target.value)} /></label>
                    <label><span className={labelClass}>{copy.reason}</span><input className={inputClass} required maxLength={500} value={form.reason} onChange={e => update('reason', e.target.value)} /></label>
                </>}
                <label className="sm:col-span-2"><span className={labelClass}>{copy.reference}</span><input className={inputClass} maxLength={100} value={form.reference_code} onChange={e => update('reference_code', e.target.value)} /></label>
                <div className="flex justify-end sm:col-span-2"><button disabled={busy} className="min-h-11 rounded-lg bg-red-600 px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-red-700 disabled:opacity-50">{copy.save}</button></div>
            </form>
        </Modal>
        <Modal isOpen={Boolean(approvalIngredient)} title={copy.approve} className="max-w-2xl" showHeaderClose onClose={() => setApprovalIngredient(null)}>
            {approvalIngredient && <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                <input aria-label={copy.nameVi} className={inputClass} placeholder={copy.nameVi} value={approval[approvalIngredient.ingredient_id]?.nameVi ?? approvalIngredient.ingredient_name_vi ?? ''} onChange={e => setApproval(a => ({ ...a, [approvalIngredient.ingredient_id]: { ...a[approvalIngredient.ingredient_id], nameVi: e.target.value } }))} />
                <input aria-label={copy.nameEn} className={inputClass} placeholder={copy.nameEn} value={approval[approvalIngredient.ingredient_id]?.nameEn ?? approvalIngredient.ingredient_name_en ?? ''} onChange={e => setApproval(a => ({ ...a, [approvalIngredient.ingredient_id]: { ...a[approvalIngredient.ingredient_id], nameEn: e.target.value } }))} />
                <select aria-label={copy.kind} className={inputClass} value={approval[approvalIngredient.ingredient_id]?.kind || ''} onChange={e => setApproval(a => ({ ...a, [approvalIngredient.ingredient_id]: { ...a[approvalIngredient.ingredient_id], kind: e.target.value } }))}><option value="">{copy.kind}</option><option value="solid">{copy.solid} · g</option><option value="liquid">{copy.liquid} · ml</option></select>
                <input aria-label={copy.purchaseUnit} className={inputClass} placeholder={copy.purchaseUnit} value={approval[approvalIngredient.ingredient_id]?.purchaseUnit || ''} onChange={e => setApproval(a => ({ ...a, [approvalIngredient.ingredient_id]: { ...a[approvalIngredient.ingredient_id], purchaseUnit: e.target.value } }))} />
                <input aria-label={copy.factor} className={inputClass} type="number" min="0.001" step="any" placeholder={copy.factor} value={approval[approvalIngredient.ingredient_id]?.factor || ''} onChange={e => setApproval(a => ({ ...a, [approvalIngredient.ingredient_id]: { ...a[approvalIngredient.ingredient_id], factor: e.target.value } }))} />
                <select required aria-label={copy.basis} className={inputClass} value={approval[approvalIngredient.ingredient_id]?.basis || ''} onChange={e => setApproval(a => ({ ...a, [approvalIngredient.ingredient_id]: { ...a[approvalIngredient.ingredient_id], basis: e.target.value } }))}><option value="">{copy.basis}</option><option value="input_weight">{copy.input}</option><option value="edible_weight">{copy.edible}</option></select>
                {approval[approvalIngredient.ingredient_id]?.basis === 'edible_weight' && <input aria-label={copy.yield} className={inputClass} type="number" min="0.01" max="100" step="any" placeholder={copy.yield} value={approval[approvalIngredient.ingredient_id]?.yield || ''} onChange={e => setApproval(a => ({ ...a, [approvalIngredient.ingredient_id]: { ...a[approvalIngredient.ingredient_id], yield: e.target.value } }))} />}
                <button type="button" disabled={busy} onClick={() => approve(approvalIngredient)} className="min-h-11 rounded-lg bg-green-700 px-4 text-sm font-semibold text-white disabled:opacity-50 sm:col-span-2">{copy.approve}</button>
            </div>}
        </Modal>
        <Modal isOpen={Boolean(error)} title={en ? 'Inventory notice' : 'Thông báo kho'} showHeaderClose onClose={() => setError('')}><p className="break-words text-gray-800">{error}</p></Modal>
    </AdminPageShell>;
}
