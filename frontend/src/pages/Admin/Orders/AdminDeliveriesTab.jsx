import { formatCurrency } from '../../../utils/formatCurrency.js';
import i18n from '../../../i18n.js';
import React, { useState, useEffect, useRef } from 'react';
import { adminAPI } from '../../../services/api';
import { TableLoading, Card, Badge, Modal, CountdownTimer } from '../../../components/Shared';
import {
    DateFilter, Pagination, todayDateFilter, emptyDateFilter, dateFilterToParams,
    EXPORT_LIMIT, fetchAllRows, downloadXlsx,
} from './orderTools';
import { translateDishName } from '../../../dishTranslations';

const DELIVERY_STATUS = {
    awaiting_review: { get label() { return i18n.t("Chờ nhà hàng xác nhận", { ns: 'legacy', keySeparator: false }); }, color: 'warning' },
    scheduled: { get label() { return i18n.t("Đã lên lịch", { ns: 'legacy', keySeparator: false }); }, color: 'info' },
    preparing: { get label() { return i18n.t("Đang chuẩn bị", { ns: 'legacy', keySeparator: false }); }, color: 'info' },
    ready_for_pickup: { get label() { return i18n.t("Món sẵn sàng chờ giao", { ns: 'legacy', keySeparator: false }); }, color: 'warning' },
    shipping: { get label() { return i18n.t("Đang giao hàng", { ns: 'legacy', keySeparator: false }); }, color: 'info' },
    awaiting_receipt_otp: { get label() { return i18n.t('orders.status.delivery.awaiting_receipt_otp'); }, color: 'warning' },
    awaiting_customer: { get label() { return i18n.t('orders.status.delivery.awaiting_customer'); }, color: 'warning' },
    delivery_exception: { get label() { return i18n.t("Cần xác minh giao hàng", { ns: 'legacy', keySeparator: false }); }, color: 'danger' },
    completed: { get label() { return i18n.t("Đã giao hàng", { ns: 'legacy', keySeparator: false }); }, color: 'success' },
    failed: { get label() { return i18n.t("Giao thất bại", { ns: 'legacy', keySeparator: false }); }, color: 'danger' },
    cancelled: { get label() { return i18n.t("Đã hủy", { ns: 'legacy', keySeparator: false }); }, color: 'danger' },
};

const PAYMENT_STATUS = {
    unpaid: { get label() { return i18n.t("Chưa thanh toán", { ns: 'legacy', keySeparator: false }); }, color: 'danger' },
    paid: { get label() { return i18n.t("Đã thanh toán", { ns: 'legacy', keySeparator: false }); }, color: 'success' },
    refund_pending: { get label() { return i18n.t("Đang chờ hoàn tiền", { ns: 'legacy', keySeparator: false }); }, color: 'warning' },
    refunded: { get label() { return i18n.t("Đã hoàn tiền", { ns: 'legacy', keySeparator: false }); }, color: 'warning' },
};

const methodLabel = (m) => m === 'vnpay' ? 'VNPay' : '—';

const STAT_CARDS = [
    { key: 'awaiting_review', get label() { return i18n.t("Chờ nhà hàng xác nhận", { ns: 'legacy', keySeparator: false }); }, icon: 'fa-clock', tone: 'orange' },
    { key: 'scheduled', get label() { return i18n.t("Đã lên lịch", { ns: 'legacy', keySeparator: false }); }, icon: 'fa-calendar-check', tone: 'blue' },
    { key: 'preparing', get label() { return i18n.t("Đang chuẩn bị", { ns: 'legacy', keySeparator: false }); }, icon: 'fa-fire-burner', tone: 'orange' },
    { key: 'shipping', get label() { return i18n.t("Đang giao hàng", { ns: 'legacy', keySeparator: false }); }, icon: 'fa-truck', tone: 'purple' },
    { key: 'completed', get label() { return i18n.t("Đã giao hàng", { ns: 'legacy', keySeparator: false }); }, icon: 'fa-circle-check', tone: 'green' },
    { key: 'cancelled', get label() { return i18n.t("Đã hủy", { ns: 'legacy', keySeparator: false }); }, icon: 'fa-ban', tone: 'gray' },
];

const OrderStatCard = ({ label, value, icon, tone = 'gray' }) => {
    const cardTone = ['red', 'blue', 'orange', 'purple', 'green'].includes(tone) ? tone : 'gray';
    return (
        <article data-tone={cardTone} className="order-workflow-stat min-h-[72px] rounded-xl border shadow-sm px-3 py-2 flex items-center gap-3">
            <span className="order-workflow-stat-icon w-9 h-9 rounded-lg flex items-center justify-center flex-shrink-0" aria-hidden="true">
                <i className={`fas ${icon || 'fa-chart-simple'}`} />
            </span>
            <div className="min-w-0 flex-1">
                <p className="order-workflow-stat-label text-xs leading-4 whitespace-normal break-words">{typeof label === 'string' ? i18n.t(label, { ns: 'legacy', keySeparator: false }) : label}</p>
                <p className="order-workflow-stat-value text-2xl font-bold leading-tight tabular-nums">{value ?? 0}</p>
            </div>
        </article>
    );
};

const emptyFilters = () => ({ date: todayDateFilter(), userId: '', status: '', method: '' });

const formatDeliveryTime = (value) => {
    if (!value) return '—';
    const [hours, minutes] = String(value).split(':');
    return `${hours}:${minutes}`;
};

const formatExpected = (value) => value
    ? new Date(value).toLocaleString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN', {
        hour: '2-digit', minute: '2-digit', day: '2-digit', month: '2-digit', year: 'numeric',
    })
    : '—';

const toDateTimeLocal = (value) => {
    if (!value) return '';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    const local = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
    return local.toISOString().slice(0, 16);
};


const AdminDeliveriesTab = () => {
    const [deliveries, setDeliveries] = useState([]);
    const [stats, setStats] = useState({});
    const [pagination, setPagination] = useState({});
    const [loading, setLoading] = useState(true);
    const [errorMessage, setErrorMessage] = useState(null);

    const [filters, setFilters] = useState(emptyFilters);
    const [draft, setDraft] = useState(emptyFilters);
    const [billIdInput, setBillIdInput] = useState('');
    const [billId, setBillId] = useState('');
    const [page, setPage] = useState(1);

    const [isFilterOpen, setIsFilterOpen] = useState(false);
    const filterRef = useRef(null);
    const requestRef = useRef(0);

    const [selectedDelivery, setSelectedDelivery] = useState(null);
    const [failedReason, setFailedReason] = useState('');
    const [cancelReason, setCancelReason] = useState('');
    const [schedulePrepAt, setSchedulePrepAt] = useState('');
    const [scheduleEta, setScheduleEta] = useState('');
    const [scheduleReason, setScheduleReason] = useState('');
    const [receiptResult, setReceiptResult] = useState(null);
    const receiptResultSeenRef = useRef({});
    const [workflowBusy, setWorkflowBusy] = useState(false);
    const performWorkflow = async (action, extra = {}) => {
        if (workflowBusy || !selectedDelivery) return;
        setWorkflowBusy(true);
        try {
            await adminAPI.deliveries.workflow(selectedDelivery.delivery_id, action, extra);
            const updated = await adminAPI.deliveries.getAll(listParams(page));
            setDeliveries(updated.data?.data || []);
            setSelectedDelivery(updated.data?.data?.find((row) => row.delivery_id === selectedDelivery.delivery_id) || null);
        } catch (err) {
            setErrorMessage(err.response?.data?.message || i18n.t('Không thể cập nhật trạng thái.', { ns: 'legacy', keySeparator: false }));
            if (err.response?.data?.exception) {
                const updated = await adminAPI.deliveries.getAll(listParams(page));
                setDeliveries(updated.data?.data || []);
                setSelectedDelivery(updated.data?.data?.find((row) => row.delivery_id === selectedDelivery.delivery_id) || null);
            }
        } finally {
            setWorkflowBusy(false);
        }
    };
    const [exporting, setExporting] = useState(false);
    const [exportingPdf, setExportingPdf] = useState(false);

    // Mở hóa đơn PDF ở tab mới. Nếu lỗi thì đóng modal chi tiết để modal lỗi hiện lên trên.
    const handleExportPdf = async (billId) => {
        if (!billId || exportingPdf) return;
        try {
            setExportingPdf(true);
            const res = await adminAPI.bills.exportPdf(billId);
            const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
            window.open(url, '_blank');
        } catch (err) {
            setSelectedDelivery(null);
            setErrorMessage(i18n.t("Không thể xuất hóa đơn. Vui lòng thử lại.", { ns: 'legacy', keySeparator: false }));
        } finally {
            setExportingPdf(false);
        }
    };
    const [clock, setClock] = useState(Date.now());

    useEffect(() => {
        const timer = setInterval(() => setClock(Date.now()), 30000);
        return () => clearInterval(timer);
    }, []);

    useEffect(() => {
        if (!selectedDelivery || selectedDelivery.delivery_status !== 'awaiting_receipt_otp') return undefined;
        let active = true;
        let initialized = false;
        const poll = async () => {
            try {
                const response = await adminAPI.deliveries.getReceiptResult(selectedDelivery.delivery_id);
                if (!active) return;
                const result = response.data?.data;
                if (!result?.id) {
                    initialized = true;
                    return;
                }
                const previous = receiptResultSeenRef.current[selectedDelivery.delivery_id];
                receiptResultSeenRef.current[selectedDelivery.delivery_id] = result.id;
                if (initialized && previous !== result.id) {
                    const ok = result.result === 'receipt_verified';
                    const message = ok ? i18n.t('orders.receiptVerified') : result.result === 'receipt_locked' ? i18n.t('orders.receiptLocked') : i18n.t('orders.receiptIncorrect');
                    setReceiptResult({ ok, message });
                    const updated = await adminAPI.deliveries.getAll(listParams(page));
                    setDeliveries(updated.data?.data || []);
                    setSelectedDelivery(updated.data?.data?.find((row) => row.delivery_id === selectedDelivery.delivery_id) || null);
                }
                initialized = true;
            } catch {
                // Polling is best-effort; workflow actions remain available if the refresh fails.
            }
        };
        poll();
        const timer = setInterval(poll, 3000);
        return () => { active = false; clearInterval(timer); };
    }, [selectedDelivery?.delivery_id, selectedDelivery?.delivery_status]);

    useEffect(() => {
        const handler = (e) => {
            if (filterRef.current && !filterRef.current.contains(e.target)) setIsFilterOpen(false);
        };
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, []);

    // Tham số lọc dùng chung (không gồm trạng thái và trang)
    const baseParams = () => ({
        ...dateFilterToParams(filters.date),
        ...(billId ? { bill_id: billId } : {}),
        ...(filters.userId ? { user_id: Number(filters.userId) } : {}),
        ...(filters.method ? { payment_method: filters.method } : {}),
    });

    const listParams = (pageNo, perPage = 25) => ({
        ...baseParams(),
        ...(filters.status ? { status: filters.status } : {}),
        page: pageNo,
        per_page: perPage,
    });

    useEffect(() => {
        const requestId = ++requestRef.current;
        (async () => {
            try {
                setLoading(true);
                const res = await adminAPI.deliveries.getAll(listParams(page));
                if (requestId !== requestRef.current) return;
                setDeliveries(res.data?.data || []);
                setPagination(res.data?.pagination || {});
            } catch (err) {
                if (requestId !== requestRef.current || err.response?.status === 401) return;
                setErrorMessage(err.response?.data?.message || 'Không thể tải danh sách giao hàng.');
            } finally {
                if (requestId === requestRef.current) setLoading(false);
            }
        })();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [filters, billId, page]);

    // Thống kê chạy theo bộ lọc, trừ trạng thái
    useEffect(() => {
        (async () => {
            try {
                const res = await adminAPI.deliveries.getStats(baseParams());
                setStats(res.data?.data || {});
            } catch (err) {
                console.error('Lỗi tải thống kê', err);
            }
        })();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [filters.date, filters.userId, filters.method, billId]);

    const applyFilters = () => {
        if (draft.userId && Number(draft.userId) < 1) {
            setErrorMessage(i18n.t('inputValidation.customerId'));
            return;
        }
        setFilters(draft);
        setPage(1);
        setIsFilterOpen(false);
    };

    const resetFilters = () => {
        const cleared = { date: emptyDateFilter(), userId: '', status: '', method: '' };
        setDraft(cleared);
        setFilters(cleared);
        setPage(1);
        setIsFilterOpen(false);
    };

    const applyBillId = () => {
        setBillId(billIdInput.trim());
        setPage(1);
    };

    const handleExport = async () => {
        if (exporting) return;
        if ((pagination.total || 0) > EXPORT_LIMIT) {
            setErrorMessage(document.documentElement.lang === 'en'
                ? `${pagination.total} deliveries match the current filters, exceeding the export limit of ${EXPORT_LIMIT}. Narrow the filters (for example, select fewer dates) and try again.`
                : `Có ${pagination.total} đơn khớp bộ lọc, vượt giới hạn xuất ${EXPORT_LIMIT} đơn. Vui lòng thu hẹp bộ lọc (ví dụ chọn ít ngày hơn) rồi xuất lại.`);
            return;
        }
        try {
            setExporting(true);
            const rows = await fetchAllRows((p, per) => adminAPI.deliveries.getAll(listParams(p, per)));
            await downloadXlsx(
                document.documentElement.lang === 'en' ? 'deliveries.xlsx' : 'don-giao-hang.xlsx',
                i18n.t('Giao hàng', { ns: 'legacy', keySeparator: false }),
                [
                    { header: i18n.t('Mã hóa đơn', { ns: 'legacy', keySeparator: false }), width: 16, type: 'text' },
                    { header: i18n.t('ID người dùng', { ns: 'legacy', keySeparator: false }), width: 14, type: 'number' },
                    { header: i18n.t('Tên người dùng', { ns: 'legacy', keySeparator: false }), width: 18, type: 'text' },
                    { header: i18n.t('Số điện thoại', { ns: 'legacy', keySeparator: false }), width: 15, type: 'text' },
                    { header: i18n.t('Địa chỉ', { ns: 'legacy', keySeparator: false }), width: 32, type: 'text' },
                    { header: i18n.t('Trạng thái giao', { ns: 'legacy', keySeparator: false }), width: 16, type: 'text' },
                    { header: i18n.t('Phương thức', { ns: 'legacy', keySeparator: false }), width: 14, type: 'text' },
                    { header: i18n.t('Tổng tiền', { ns: 'legacy', keySeparator: false }), width: 16, type: 'money' },
                    { header: i18n.t('Ngày tạo', { ns: 'legacy', keySeparator: false }), width: 21, type: 'datetime' },
                ],
                rows.map((d) => [
                    d.order?.bill?.bill_id,
                    d.order?.user_id,
                    d.order?.user?.username,
                    d.order?.user?.tele_number,
                    d.address,
                    DELIVERY_STATUS[d.delivery_status]?.label || d.delivery_status,
                    methodLabel(d.order?.bill?.payment_method),
                    d.order?.bill?.total_price,
                    d.created_at,
                ]),
            );
        } catch (err) {
            setErrorMessage(err.response?.data?.message || 'Xuất Excel thất bại. Vui lòng thử lại.');
        } finally {
            setExporting(false);
        }
    };

    const activeFilterCount = [
        filters.date.dates.length > 0 || filters.date.month,
        filters.userId, filters.status, filters.method,
    ].filter(Boolean).length;

    const inputClass = 'w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:border-red-500 focus:ring-1 focus:ring-red-500';
    const sd = selectedDelivery;
    const bill = sd?.order?.bill;

    return (
        <div>
            {/* Thống kê */}
            <div className="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-4 gap-3 mb-5">
                <OrderStatCard label={i18n.t("Tổng giao hàng", { ns: 'legacy', keySeparator: false })} value={stats.total} icon="fa-box" tone="red" />
                {STAT_CARDS.map((c) => (
                    <OrderStatCard key={c.key} label={c.label} value={stats[c.key]} icon={c.icon} tone={c.tone} />
                ))}
            </div>

            {/* Thanh công cụ: mã hóa đơn + bộ lọc lớn + xuất CSV */}
            <div className="mb-4 flex flex-wrap items-center gap-3 bg-white rounded-xl border border-gray-100 shadow-sm p-3">
                <div className="flex flex-1 min-w-[260px] gap-2">
                    <input
                        type="text" inputMode="numeric" maxLength={10}
                        value={billIdInput}
                        onChange={(e) => setBillIdInput(e.target.value.replace(/\D/g, '').slice(0, 10))}
                        onKeyDown={(e) => { if (e.key === 'Enter') applyBillId(); }}
                        placeholder={i18n.t("Nhập mã hóa đơn, nhấn Enter để tìm...", { ns: 'legacy', keySeparator: false })}
                        className="flex-1 px-4 py-2 border border-gray-300 rounded focus:outline-none focus:border-red-600"
                    />
                    <button onClick={applyBillId} className="px-4 py-2 rounded bg-red-600 text-white font-semibold hover:bg-red-700">{i18n.t("Tìm", { ns: 'legacy', keySeparator: false }) + " "}</button>
                </div>

                <div className="relative" ref={filterRef}>
                    <button
                        onClick={() => { setDraft(filters); setIsFilterOpen((v) => !v); }}
                        className="bg-white hover:bg-red-50 text-red-600 font-bold py-2 px-4 rounded border-2 border-red-600 flex items-center gap-2 transition"
                    >
                        <i className="fas fa-filter"></i>{i18n.t("Bộ lọc", { ns: 'legacy', keySeparator: false })}{activeFilterCount > 0 ? ` (${activeFilterCount})` : ''}
                    </button>

                    {isFilterOpen && (
                        <div className="absolute right-0 top-full mt-2 z-30 w-80 bg-white border border-gray-200 rounded-lg shadow-xl p-5">
                            <div className="mb-4">
                                <label className="block text-sm font-semibold text-gray-700 mb-1">{i18n.t("Ngày tạo đơn", { ns: 'legacy', keySeparator: false })}</label>
                                <DateFilter label={i18n.t("Ngày", { ns: 'legacy', keySeparator: false })} value={draft.date} onChange={(date) => setDraft({ ...draft, date })} />
                            </div>
                            <div className="mb-4">
                                <label className="block text-sm font-semibold text-gray-700 mb-1">{i18n.t("ID người dùng", { ns: 'legacy', keySeparator: false })}</label>
                                <input
                                    type="text" inputMode="numeric" maxLength={4} pattern="[0-9]{1,4}"
                                    placeholder={i18n.t("Tất cả", { ns: 'legacy', keySeparator: false })}
                                    value={draft.userId}
                                    onChange={(e) => setDraft({ ...draft, userId: e.target.value.replace(/\D/g, '').slice(0, 4) })}
                                    className={`${inputClass} [appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none`}
                                />
                            </div>
                            <div className="mb-4">
                                <label className="block text-sm font-semibold text-gray-700 mb-1">{i18n.t("Trạng thái giao", { ns: 'legacy', keySeparator: false })}</label>
                                <select value={draft.status} onChange={(e) => setDraft({ ...draft, status: e.target.value })} className={inputClass}>
                                    <option value="">{i18n.t("Tất cả", { ns: 'legacy', keySeparator: false })}</option>
                                    {Object.entries(DELIVERY_STATUS).map(([key, s]) => (
                                        <option key={key} value={key}>{s.label}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-sm font-semibold text-gray-700 mb-1">{i18n.t("Phương thức thanh toán", { ns: 'legacy', keySeparator: false })}</label>
                                <select value={draft.method} onChange={(e) => setDraft({ ...draft, method: e.target.value })} className={inputClass}>
                                    <option value="">{i18n.t("Tất cả", { ns: 'legacy', keySeparator: false })}</option>
                                    <option value="vnpay">VNPay</option>
                                </select>
                            </div>
                            <div className="mt-6 flex gap-3">
                                <button onClick={resetFilters} className="flex-1 py-2 px-4 bg-gray-100 hover:bg-gray-200 text-gray-700 font-semibold rounded border border-gray-300 text-sm">{i18n.t("Đặt lại", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                <button onClick={applyFilters} className="flex-1 py-2 px-4 bg-red-600 hover:bg-red-700 text-white font-semibold rounded text-sm">{i18n.t("Áp dụng", { ns: 'legacy', keySeparator: false }) + " "}</button>
                            </div>
                        </div>
                    )}
                </div>

                <button
                    onClick={handleExport}
                    disabled={exporting}
                    className="px-4 py-2 rounded bg-blue-600 text-white font-semibold hover:bg-blue-700 disabled:opacity-50"
                >
                    {exporting ? i18n.t("Đang xuất...", { ns: 'legacy', keySeparator: false }) : i18n.t("Xuất Excel", { ns: 'legacy', keySeparator: false })}
                </button>
            </div>

            {/* Bảng */}
            <Card title={`${i18n.t("Danh sách giao hàng", { ns: 'legacy', keySeparator: false })} (${pagination.total ?? 0})`}>
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="bg-red-600 text-white border-b">
                            <tr>
                                <th className="px-4 py-2 text-left">{i18n.t("Mã HĐ", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="px-4 py-2 text-left">{i18n.t("Khách hàng", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="px-4 py-2 text-left">{i18n.t("Địa chỉ", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="px-4 py-2 text-left">{i18n.t("Trạng thái giao", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="px-4 py-2 text-left">{i18n.t("Phương thức", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="px-4 py-2 text-left">{i18n.t("Ngày tạo", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="px-4 py-2 text-left">{i18n.t("Hành động", { ns: 'legacy', keySeparator: false })}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr><td colSpan={7}><TableLoading /></td></tr>
                            ) : deliveries.length === 0 ? (
                                <tr><td colSpan={7} className="px-4 py-3 text-center text-gray-500">{i18n.t("Không có dữ liệu", { ns: 'legacy', keySeparator: false })}</td></tr>
                            ) : deliveries.map((d) => (
                                <tr key={d.delivery_id} className="border-b hover:bg-gray-50">
                                    <td className="px-4 py-2 font-mono text-xs font-bold">{d.order?.bill?.bill_id || '—'}</td>
                                    <td className="px-4 py-2">
                                        <div className="font-semibold">{d.order?.user?.username || 'N/A'}</div>
                                        <div className="text-xs text-gray-500">{d.order?.user?.tele_number || '—'}</div>
                                    </td>
                                    <td className="px-4 py-2 text-xs">
                                        {d.address ? (d.address.length > 30 ? `${d.address.substring(0, 30)}...` : d.address) : '—'}
                                    </td>
                                    <td className="px-4 py-2">
                                        <div className="flex items-center gap-2 flex-wrap">
                                            <Badge variant={DELIVERY_STATUS[d.delivery_status]?.color}>
                                                {DELIVERY_STATUS[d.delivery_status]?.label || d.delivery_status}
                                            </Badge>
                                            {d.delivery_status === 'shipping' && d.estimated_completion_at && (
                                                <CountdownTimer targetTime={d.estimated_completion_at} />
                                            )}
                                        </div>
                                    </td>
                                    <td className="px-4 py-2 font-semibold">{methodLabel(d.order?.bill?.payment_method)}</td>
                                    <td className="px-4 py-2 text-xs">
                                        {d.created_at ? new Date(d.created_at).toLocaleString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN') : '—'}
                                    </td>
                                    <td className="px-4 py-2">
                                        <button
                                            onClick={() => { setSelectedDelivery(d); setFailedReason(''); setCancelReason(''); setScheduleReason(''); setSchedulePrepAt(toDateTimeLocal(d.preparation_estimated_at || d.cooking_at)); setScheduleEta(toDateTimeLocal(d.estimated_completion_at)); }}
                                            className="px-2 py-1 bg-red-600 text-white rounded text-xs hover:bg-red-700"
                                        >{i18n.t("Chi tiết", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pagination currentPage={pagination.current_page || 1} lastPage={pagination.last_page || 1} onChange={setPage} />
            </Card>

            {/* Modal chi tiết */}
            {sd && (
                <div
                    className="fixed inset-0 z-[1100] flex items-center justify-center p-4"
                    style={{ backgroundColor: 'rgba(0, 0, 0, 0.5)' }}
                    onClick={() => setSelectedDelivery(null)}
                >
                    <div className="bg-white rounded-lg max-w-2xl w-full max-h-[90vh] overflow-y-auto" onClick={(e) => e.stopPropagation()}>
                        <div className="sticky top-0 bg-red-600 px-6 py-4 flex justify-between items-center border-b">
                            <h2 className="text-xl font-bold text-white">{i18n.t("Chi tiết giao hàng", { ns: 'legacy', keySeparator: false })}</h2>
                            <button onClick={() => setSelectedDelivery(null)} className="text-2xl text-white hover:text-gray-200">×</button>
                        </div>

                        <div className="p-6 space-y-6">
                            <div>
                                <h3 className="font-bold text-lg mb-3">{i18n.t("Thông tin giao hàng", { ns: 'legacy', keySeparator: false })}</h3>
                                <div className="grid grid-cols-2 gap-4">
                                    <div className="col-span-2 min-w-0">
                                        <p className="text-xs text-gray-500">{i18n.t("Mã hóa đơn", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="font-mono font-bold text-sm">{bill?.bill_id || '—'}</p>
                                    </div>
                                    <div className="col-span-2 min-w-0">
                                        <p className="text-xs text-gray-500">{i18n.t("Địa chỉ giao hàng", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="text-sm break-words">{sd.address || '—'}</p>
                                    </div>
                                    <div className="min-w-0">
                                        <p className="text-xs text-gray-500">{i18n.t("Giờ hàng tới khách chọn", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="text-sm font-semibold">{formatDeliveryTime(sd.preferred_delivery_time)}</p>
                                    </div>
                                    <div className="min-w-0">
                                        <p className="text-xs text-gray-500">{i18n.t("Bắt đầu nấu (dự kiến)", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="text-sm font-semibold">{formatExpected(sd.cooking_at)}</p>
                                    </div>
                                    <div className="min-w-0">
                                        <p className="text-xs text-gray-500">{i18n.t("Bắt đầu giao hàng (dự kiến)", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="text-sm font-semibold">{formatExpected(sd.ship_at)}</p>
                                    </div>
                                    <div className="min-w-0">
                                        <p className="text-xs text-gray-500">{i18n.t("Thời gian giao hàng dự kiến", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="text-sm font-semibold">
                                            {sd.estimated_duration_minutes != null ? `${sd.estimated_duration_minutes} phút` : '—'}
                                        </p>
                                    </div>
                                    <div className="col-span-2 min-w-0">
                                        <p className="text-xs text-gray-500">{i18n.t("Thời điểm hàng tới (dự kiến)", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="text-sm font-semibold">{formatExpected(sd.estimated_completion_at)}</p>
                                    </div>
                                    <div className="col-span-2 min-w-0">
                                        <p className="text-xs text-gray-500">{i18n.t('orders.actualCookingStarted')}</p>
                                        <p className="text-sm font-semibold">{formatExpected(sd.preparation_started_at)}</p>
                                    </div>
                                </div>
                            </div>

                            <div className="border-t border-red-600 pt-4">
                                <h3 className="font-bold text-lg mb-3">{i18n.t("Thông tin khách hàng", { ns: 'legacy', keySeparator: false })}</h3>
                                <div className="grid grid-cols-2 gap-4">
                                    <div>
                                        <p className="text-xs text-gray-500">{i18n.t("Tên", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="font-semibold">{sd.order?.user?.username || 'N/A'}</p>
                                    </div>
                                    <div>
                                        <p className="text-xs text-gray-500">Email</p>
                                        <p className="text-sm">{sd.order?.user?.email || '—'}</p>
                                    </div>
                                    <div>
                                        <p className="text-xs text-gray-500">{i18n.t("Điện thoại", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="text-sm">{sd.order?.user?.tele_number || 'N/A'}</p>
                                    </div>
                                </div>
                            </div>

                            {sd.booking_transfer && <div className="rounded border border-blue-300 bg-blue-50 p-3 text-sm text-blue-950 dark:border-blue-800 dark:bg-blue-950 dark:text-blue-100">
                                <p className="font-semibold">{i18n.t('orders.transfer')} · {i18n.t('orders.transferAddress')}: {sd.booking_transfer.address}</p>
                                <p>{i18n.t('orders.transferReason')}: {sd.booking_transfer.request_reason || '—'}</p>
                                <p>{i18n.t('orders.estimatedDeliveryStart')}: {formatDateTime(sd.booking_transfer.estimated_delivery_start_at)}</p>
                                <p>{i18n.t('orders.estimatedDeliveryArrival')}: {formatDateTime(sd.booking_transfer.estimated_arrival_at)}</p>
                            </div>}

                            <div className="border-t border-red-600 pt-4">
                                <h3 className="font-bold text-lg mb-3">{i18n.t("Danh sách các món", { ns: 'legacy', keySeparator: false })}</h3>
                                <table className="w-full max-w-lg text-sm bg-white border border-black border-t-4 border-t-red-600">
                                    <thead>
                                        <tr>
                                            <th className="text-left py-2 px-3 font-semibold text-gray-700 border border-black">{i18n.t("Món", { ns: 'legacy', keySeparator: false })}</th>
                                            <th className="text-center py-2 px-3 font-semibold text-gray-700 border border-black">SL</th>
                                            <th className="text-right py-2 px-3 font-semibold text-gray-700 border border-black">{i18n.t("Thành tiền", { ns: 'legacy', keySeparator: false })}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {(sd.order?.items || []).map((item, i) => (
                                            <tr key={i}>
                                                <td className="py-2 px-3 border border-black">
                                                    <div>{translateDishName(item.dish || item)}</div>
                                                </td>
                                                <td className="py-2 px-3 text-center border border-black">{item.quantity}</td>
                                                <td className="py-2 px-3 text-right font-bold text-red-600 border border-black">
                                                    {formatCurrency(Number(item.unit_price) * item.quantity)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <td colSpan={2} className="py-2 px-3 font-bold border border-black">{i18n.t("Tổng cộng:", { ns: 'legacy', keySeparator: false })}</td>
                                            <td className="py-2 px-3 text-right font-bold text-red-600 border border-black">
                                                {formatCurrency(sd.order?.subtotal_price || 0)}</td>
                                        </tr>
                                        {bill?.sale_off_percentage != null && (
                                            <tr>
                                                <td colSpan={2} className="py-2 px-3 font-bold border border-black text-orange-500">{i18n.t("Giảm giá sự kiện:", { ns: 'legacy', keySeparator: false })}</td>
                                                <td className="py-2 px-3 text-right font-bold text-orange-500 border border-black">
                                                    {Number(bill.sale_off_percentage)}%
                                                </td>
                                            </tr>
                                        )}
                                        {bill?.payment_method === 'vnpay' && bill?.sale_off_percentage == null && Number(sd.order?.subtotal_price || 0) > Number(bill?.total_price || 0) && (
                                            <tr>
                                                <td colSpan={2} className="py-2 px-3 font-bold border border-black text-orange-500">{i18n.t("Giảm giá VNPay:", { ns: 'legacy', keySeparator: false })}</td>
                                                <td className="py-2 px-3 text-right font-bold text-orange-500 border border-black">
                                                    -{formatCurrency(Number(sd.order?.subtotal_price || 0) - Number(bill?.total_price || 0))}</td>
                                            </tr>
                                        )}
                                        <tr>
                                            <td colSpan={2} className="py-2 px-3 font-bold border border-black text-red-600">
                                                {bill?.payment_method === 'vnpay' ? i18n.t("Số tiền đã trả:", { ns: 'legacy', keySeparator: false }) : i18n.t("Số tiền cần trả:", { ns: 'legacy', keySeparator: false })}
                                            </td>
                                            <td className="py-2 px-3 text-right font-bold text-red-600 border border-black">
                                                {formatCurrency(bill?.total_price || 0)}</td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>

                            <div className="border-t border-red-600 pt-4">
                                <h3 className="font-bold text-lg mb-3">{i18n.t("Trạng thái", { ns: 'legacy', keySeparator: false })}</h3>
                                <div className="grid grid-cols-2 gap-4">
                                    <div>
                                        <p className="text-xs text-gray-500">{i18n.t("Trạng thái giao hàng", { ns: 'legacy', keySeparator: false })}</p>
                                        <div className="flex items-center gap-2 flex-wrap mt-1">
                                            <Badge variant={DELIVERY_STATUS[sd.delivery_status]?.color}>
                                                {DELIVERY_STATUS[sd.delivery_status]?.label || sd.delivery_status}
                                            </Badge>
                                            {sd.delivery_status === 'shipping' && sd.estimated_completion_at && (
                                                <CountdownTimer targetTime={sd.estimated_completion_at} />
                                            )}
                                        </div>
                                    </div>
                                    <div>
                                        <p className="text-xs text-gray-500">{i18n.t("Trạng thái thanh toán", { ns: 'legacy', keySeparator: false })}</p>
                                        <Badge variant={PAYMENT_STATUS[sd.D_payment_status]?.color}>
                                            {PAYMENT_STATUS[sd.D_payment_status]?.label || sd.D_payment_status}
                                        </Badge>
                                    </div>
                                </div>
                            </div>

                            <div className="border-t border-red-600 pt-4">
                                <h3 className="font-bold text-lg mb-3">Timeline</h3>
                                <div className="space-y-2 text-sm">
                                    <div className="flex justify-between">
                                        <span>{i18n.t("Tạo lúc:", { ns: 'legacy', keySeparator: false })}</span>
                                        <span>{sd.created_at ? new Date(sd.created_at).toLocaleString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN') : '—'}</span>
                                    </div>
                                    {sd.paid_at && (
                                        <div className="flex justify-between">
                                            <span>{i18n.t("Thanh toán lúc:", { ns: 'legacy', keySeparator: false })}</span>
                                            <span>{new Date(sd.paid_at).toLocaleString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN')}</span>
                                        </div>
                                    )}
                                    {sd.delivered_at && (
                                        <div className="flex justify-between">
                                            <span>{i18n.t("Giao thành công lúc:", { ns: 'legacy', keySeparator: false })}</span>
                                            <span>{new Date(sd.delivered_at).toLocaleString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN')}</span>
                                        </div>
                                    )}
                                </div>
                            </div>

                            <div className="border-t border-red-600 pt-4 flex flex-wrap gap-2">
                                {['scheduled', 'preparing', 'ready_for_pickup', 'shipping'].includes(sd.delivery_status) && <div className="w-full rounded border border-blue-300 bg-blue-50 p-3 text-blue-950 dark:border-blue-800 dark:bg-blue-950 dark:text-blue-100">
                                    <h4 className="font-semibold">{i18n.t('Điều chỉnh giờ dự tính', { ns: 'legacy', keySeparator: false })}</h4>
                                    <p className="mb-2 text-xs">{i18n.t('Lịch mới là ước tính, không phải cam kết.', { ns: 'legacy', keySeparator: false })}</p>
                                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                        {sd.delivery_status === 'scheduled' && <label className="text-sm">{i18n.t('Giờ chuẩn bị dự tính mới', { ns: 'legacy', keySeparator: false })}<input type="datetime-local" value={schedulePrepAt} onChange={event => setSchedulePrepAt(event.target.value)} className="mt-1 min-h-11 w-full rounded border border-blue-300 bg-white px-2 text-gray-900 dark:border-blue-700 dark:bg-gray-900 dark:text-white" /></label>}
                                        <label className="text-sm">{i18n.t('Giờ nhận dự tính mới', { ns: 'legacy', keySeparator: false })}<input type="datetime-local" value={scheduleEta} onChange={event => setScheduleEta(event.target.value)} className="mt-1 min-h-11 w-full rounded border border-blue-300 bg-white px-2 text-gray-900 dark:border-blue-700 dark:bg-gray-900 dark:text-white" /></label>
                                    </div>
                                    <input value={scheduleReason} onChange={event => setScheduleReason(event.target.value)} maxLength={300} placeholder={i18n.t('Lý do đổi lịch', { ns: 'legacy', keySeparator: false })} className="mt-2 min-h-11 w-full rounded border border-blue-300 bg-white px-3 text-gray-900 dark:border-blue-700 dark:bg-gray-900 dark:text-white" />
                                    <button disabled={!scheduleEta || scheduleReason.trim().length < 3 || (sd.delivery_status === 'scheduled' && !schedulePrepAt)} onClick={() => performWorkflow('reschedule', { estimated_completion_at: scheduleEta, ...(sd.delivery_status === 'scheduled' ? { preparation_estimated_at: schedulePrepAt } : {}), reason: scheduleReason.trim() })} className="mt-2 min-h-11 rounded bg-blue-800 px-4 text-white disabled:opacity-50">{i18n.t('Lưu giờ dự tính mới và báo khách', { ns: 'legacy', keySeparator: false })}</button>
                                </div>}
                                {sd.delivery_status === 'awaiting_review' && <><button disabled={workflowBusy} onClick={() => performWorkflow('accept')} className="min-h-11 px-4 bg-green-600 text-white rounded disabled:cursor-wait disabled:opacity-60">{workflowBusy ? <><i className="fas fa-spinner animate-spin mr-2" aria-hidden="true" />{i18n.t('Đang xử lý...', { ns: 'legacy', keySeparator: false })}</> : i18n.t('Nhận đơn', { ns: 'legacy', keySeparator: false })}</button><button disabled={workflowBusy} onClick={() => performWorkflow('reject')} className="min-h-11 px-4 bg-red-700 text-white rounded disabled:cursor-wait disabled:opacity-60">{workflowBusy ? <><i className="fas fa-spinner animate-spin mr-2" aria-hidden="true" />{i18n.t('Đang xử lý...', { ns: 'legacy', keySeparator: false })}</> : i18n.t('Từ chối / hoàn tiền', { ns: 'legacy', keySeparator: false })}</button></>}
                                {['scheduled', 'preparing', 'ready_for_pickup'].includes(sd.delivery_status) && <div className="w-full rounded border border-red-300 bg-red-50 p-3 text-red-950 dark:border-red-800 dark:bg-red-950 dark:text-red-100">
                                    <p className="text-sm">{i18n.t('Nếu nhà hàng không thể thực hiện đơn, hãy ghi lý do. Yêu cầu hoàn VNPay sẽ được xử lý theo từng bước; khách xác nhận đã nhận hoàn sau khi nhà hàng ghi nhận hoàn tiền.', { ns: 'legacy', keySeparator: false })}</p>
                                    {sd.order?.stock_deducted_at && <p className="text-sm">{i18n.t('Bếp đã bắt đầu nấu; hệ thống giữ nguyên phần tiêu thụ kho và ghi đơn giao thất bại.', { ns: 'legacy', keySeparator: false })}</p>}
                                    <input value={cancelReason} onChange={event => setCancelReason(event.target.value)} maxLength={300} placeholder={i18n.t('Lý do nhà hàng hủy đơn', { ns: 'legacy', keySeparator: false })} className="mt-2 min-h-11 w-full rounded border border-red-300 bg-white px-3 text-gray-900 dark:border-red-700 dark:bg-gray-900 dark:text-white" />
                                    <button disabled={cancelReason.trim().length < 3} onClick={() => performWorkflow('cancel', { reason: cancelReason.trim() })} className="mt-2 min-h-11 rounded bg-red-800 px-4 text-white disabled:opacity-50">{i18n.t('Hủy đơn và xử lý khoản hoàn', { ns: 'legacy', keySeparator: false })}</button>
                                </div>}
                                {sd.delivery_status === 'scheduled' && <button disabled={workflowBusy || (Boolean(sd.preferred_delivery_time) && (!sd.preparation_estimated_at || Date.parse(sd.preparation_estimated_at) > clock))} onClick={() => performWorkflow('prep_start')} className="min-h-11 px-4 bg-orange-600 text-white rounded disabled:cursor-not-allowed disabled:opacity-50">{i18n.t('orders.confirmCooking')}</button>}
                                {sd.delivery_status === 'preparing' && <button disabled={workflowBusy} onClick={() => performWorkflow('ready')} className="min-h-11 px-4 bg-green-700 text-white rounded disabled:cursor-wait disabled:opacity-60">{workflowBusy ? <><i className="fas fa-spinner animate-spin mr-2" aria-hidden="true" />{i18n.t('Đang xử lý...', { ns: 'legacy', keySeparator: false })}</> : i18n.t('orders.markReady')}</button>}
                                {sd.delivery_status === 'ready_for_pickup' && <button disabled={workflowBusy} onClick={() => performWorkflow('start_delivery')} className="min-h-11 rounded-lg bg-red-600 px-4 font-semibold text-white hover:bg-red-700 disabled:opacity-50">{i18n.t('Bắt đầu giao hàng', { ns: 'legacy', keySeparator: false })}</button>}
                                {sd.delivery_status === 'shipping' && <>
                                    <button type="button" disabled={!sd.courier_arrived_at || workflowBusy} onClick={() => performWorkflow('request_receipt_code')} className="min-h-11 rounded bg-indigo-700 px-4 font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">{i18n.t('orders.dispatchSendCode')}</button>
                                    <div className="flex min-w-full flex-col gap-2 sm:min-w-64 sm:flex-row"><input value={failedReason} onChange={event => setFailedReason(event.target.value)} maxLength={500} placeholder={i18n.t('Lý do giao thất bại', { ns: 'legacy', keySeparator: false })} className="min-h-11 min-w-0 flex-1 rounded border border-gray-300 bg-white px-3 text-gray-800"/><button disabled={!failedReason.trim()} onClick={() => performWorkflow('failed', { reason: failedReason.trim() })} className="min-h-11 px-4 bg-red-700 text-white rounded disabled:opacity-50">{i18n.t('Giao thất bại', { ns: 'legacy', keySeparator: false })}</button></div>
                                </>}
                                {sd.delivery_status === 'awaiting_receipt_otp' && <div className="flex w-full flex-col gap-2 rounded border border-indigo-200 bg-indigo-50 p-3 text-indigo-950 dark:border-indigo-800 dark:bg-indigo-950 dark:text-indigo-100">
                                    <p>{i18n.t('orders.status.delivery.awaiting_receipt_otp')}</p>
                                    <button type="button" disabled={workflowBusy} onClick={() => performWorkflow('request_receipt_code')} className="min-h-11 self-start rounded bg-indigo-700 px-4 font-semibold text-white disabled:opacity-50">{i18n.t('orders.resendReceiptCode')}</button>
                                </div>}
                                {sd.delivery_status === 'awaiting_customer' && <p className="rounded border border-green-200 bg-green-50 p-3 text-green-900 dark:border-green-800 dark:bg-green-950 dark:text-green-100">{i18n.t('orders.status.delivery.awaiting_customer')}</p>}
                                {sd.delivery_status === 'delivery_exception' && <div className="flex min-w-full flex-col gap-2 rounded bg-amber-100 p-3 text-amber-900 dark:bg-amber-950 dark:text-amber-100">
                                    <p role="status">{i18n.t('Đơn cần điều phối xác minh. Không được tự đánh dấu đã giao.', { ns: 'legacy', keySeparator: false })}</p>
                                    <input value={failedReason} onChange={event => setFailedReason(event.target.value)} maxLength={500} placeholder={i18n.t('Ghi chú điều phối sau xác minh', { ns: 'legacy', keySeparator: false })} className="min-h-11 w-full rounded border border-amber-400 bg-white px-3 text-gray-900 dark:bg-gray-900 dark:text-white"/>
                                    <div className="flex flex-wrap gap-2">
                                        <button disabled={!failedReason.trim()} onClick={() => { performWorkflow('resume_delivery', { reason: failedReason.trim() }); setFailedReason(''); }} className="min-h-11 rounded bg-amber-800 px-4 text-white disabled:opacity-50">{i18n.t('Mở lại bước giao sau xác minh', { ns: 'legacy', keySeparator: false })}</button>
                                        <button disabled={!failedReason.trim()} onClick={() => performWorkflow('resolve_failure', { resolution_reason: failedReason.trim() })} className="min-h-11 rounded bg-red-800 px-4 text-white disabled:opacity-50">{i18n.t('Chốt giao thất bại và xử lý hoàn', { ns: 'legacy', keySeparator: false })}</button>
                                    </div>
                                    <p className="text-xs">{i18n.t('Phí ship do shipper thu trực tiếp và không nằm trong tiền hoàn của nhà hàng.', { ns: 'legacy', keySeparator: false })}</p>
                                </div>}
                                {sd.delivery_status === 'failed' && sd.D_payment_status === 'paid' && <div className="flex min-w-full flex-col gap-2 rounded bg-red-50 p-3 text-red-950 dark:bg-red-950 dark:text-red-100">
                                <button
                                    onClick={() => handleExportPdf(bill?.bill_id)}
                                    disabled={exportingPdf || !bill?.bill_id}
                                    className="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700 text-sm font-semibold disabled:opacity-50"
                                >
                                    {exportingPdf ? i18n.t("Đang xuất...", { ns: 'legacy', keySeparator: false }) : i18n.t("Xuất PDF", { ns: 'legacy', keySeparator: false })}
                                </button>
                                <button
                                    onClick={() => setSelectedDelivery(null)}
                                    className="ml-auto px-4 py-2 bg-gray-300 text-gray-800 rounded hover:bg-gray-400 text-sm"
                                >{i18n.t("Đóng", { ns: 'legacy', keySeparator: false }) + " "}</button>
                            </div>}
                        </div>
                    </div>
                </div>
                </div>
            )}

            {/* Modal lỗi */}
            <Modal
                isOpen={!!errorMessage}
                title={i18n.t("Thông báo", { ns: 'legacy', keySeparator: false })}
                showHeaderClose
                showFooterClose={false}
                zIndexOverride={1200}
                onClose={() => setErrorMessage(null)}
            >
                <p className="text-gray-700">{errorMessage}</p>
            </Modal>
            <Modal isOpen={!!receiptResult} title={i18n.t('orders.receiptResult')} showHeaderClose showFooterClose={false} zIndexOverride={1200} onClose={() => setReceiptResult(null)}>
                <p role={receiptResult?.ok ? 'status' : 'alert'} className={receiptResult?.ok ? 'text-green-800 dark:text-green-200' : 'text-red-800 dark:text-red-200'}>{receiptResult?.message}</p>
            </Modal>
        </div>
    );
};

export default AdminDeliveriesTab;
