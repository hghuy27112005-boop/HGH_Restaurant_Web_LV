import { refundPaymentStatus } from '../../../utils/refundPaymentStatus';
import { formatCurrency } from '../../../utils/formatCurrency.js';
import i18n from '../../../i18n.js';
import React, { useState, useEffect, useRef } from 'react';
import { createPortal } from 'react-dom';
import { adminAPI } from '../../../services/api';
import { TableLoading, Card, Badge, Modal } from '../../../components/Shared';
import {
    DateFilter, Pagination, todayDateFilter, emptyDateFilter, dateFilterToParams,
    EXPORT_LIMIT, fetchAllRows, downloadXlsx,
} from './orderTools';
import { translateDishName } from '../../../dishTranslations';

const BOOKING_STATUS = {
    waiting_approval: { get label() { return i18n.t('orders.status.booking.waiting_approval'); }, color: 'warning' },
    scheduled: { get label() { return i18n.t('orders.status.booking.scheduled'); }, color: 'info' },
    preparing: { get label() { return i18n.t('orders.status.booking.preparing'); }, color: 'info' },
    prepared: { get label() { return i18n.t('orders.status.booking.prepared'); }, color: 'success' },
    diner_arrived: { get label() { return i18n.t('orders.status.booking.diner_arrived'); }, color: 'success' },
    dining: { get label() { return i18n.t('orders.status.booking.dining'); }, color: 'success' },
    no_show: { get label() { return i18n.t('orders.status.booking.no_show'); }, color: 'danger' },
    completed: { get label() { return i18n.t('orders.status.booking.completed'); }, color: 'success' },
    compensated: { get label() { return i18n.t('orders.status.booking.compensated'); }, color: 'danger' },
    transfer_requested: { get label() { return i18n.t('orders.status.booking.transfer_requested'); }, color: 'warning' },
    rejected: { get label() { return i18n.t('orders.status.booking.rejected'); }, color: 'danger' },
    cancelled: { get label() { return i18n.t('orders.status.booking.cancelled'); }, color: 'danger' },
    cancellation_pending: { get label() { return i18n.t('orders.status.booking.cancellation_pending'); }, color: 'warning' },
};

const bookingDisplayStatus = (booking) => booking?.booking_status === 'guest_left' ? 'diner_arrived' : booking?.booking_status;

const PAYMENT_STATUS = {
    unpaid: { get label() { return i18n.t("Chưa thanh toán", { ns: 'legacy', keySeparator: false }); }, color: 'danger' },
    paid: { get label() { return i18n.t("Đã thanh toán", { ns: 'legacy', keySeparator: false }); }, color: 'success' },
    refund_pending: { get label() { return i18n.t("Đang chờ hoàn tiền", { ns: 'legacy', keySeparator: false }); }, color: 'warning' },
    refunded: { get label() { return i18n.t("Đã hoàn tiền", { ns: 'legacy', keySeparator: false }); }, color: 'warning' },
};

const methodLabel = (m) => m === 'vnpay' ? 'VNPay' : '—';

const STAT_CARDS = [
    { key: 'waiting_approval', get label() { return i18n.t('orders.status.booking.waiting_approval'); }, icon: 'fa-clock', tone: 'orange' },
    { key: 'scheduled', get label() { return i18n.t('orders.status.booking.scheduled'); }, icon: 'fa-calendar-check', tone: 'blue' },
    { key: 'preparing', get label() { return i18n.t('orders.status.booking.preparing'); }, icon: 'fa-fire-burner', tone: 'orange' },
    { key: 'prepared', get label() { return i18n.t('orders.status.delivery.prepared'); }, icon: 'fa-check', tone: 'green' },
    { key: 'dining', get label() { return i18n.t('orders.status.booking.dining'); }, icon: 'fa-utensils', tone: 'purple' },
    { key: 'completed', get label() { return i18n.t('orders.status.booking.completed'); }, icon: 'fa-circle-check', tone: 'green' },
    { key: 'cancelled', get label() { return i18n.t('orders.status.booking.cancelled'); }, icon: 'fa-ban', tone: 'gray' },
    { key: 'cancellation_pending', get label() { return i18n.t('orders.status.booking.cancellation_pending'); }, icon: 'fa-hourglass-half', tone: 'orange' },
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

const emptyFilters = () => ({
    created: todayDateFilter(),
    arrival: emptyDateFilter(),
    userId: '',
    status: '',
    method: '',
});

const formatDate = (value) => {
    if (!value) return '—';
    const [y, m, d] = String(value).split('-').map(Number);
    return new Date(y, m - 1, d).toLocaleDateString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN');
};

const formatDateTime = (value) => value
    ? new Date(value).toLocaleString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN')
    : '—';
const formatTime = (value) => value
    ? new Date(value).toLocaleTimeString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN', { hour: '2-digit', minute: '2-digit' })
    : '—';

const tablesText = (tables) => (tables && tables.length > 0 ? tables.join(', ') : '—');
const timeRange = (b) => (b.start_time && b.end_time ? `${b.start_time} - ${b.end_time}` : '—');

const AdminBookingsTab = () => {
    const [bookings, setBookings] = useState([]);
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

    const [selected, setSelected] = useState(null);
    const [workflowClock, setWorkflowClock] = useState(Date.now());
    useEffect(() => {
        const timer = setInterval(() => setWorkflowClock(Date.now()), 30000);
        return () => clearInterval(timer);
    }, []);
    const [noShowHandling, setNoShowHandling] = useState('waste');
    const [noShowReason, setNoShowReason] = useState('');
    const [rejectionResult, setRejectionResult] = useState(null);
    const [workflowBusy, setWorkflowBusy] = useState(false);
    const performWorkflow = async (action, extra = {}) => {
        if (workflowBusy || !selected) return;
        setWorkflowBusy(true);
        try {
            const response = await adminAPI.bookings.workflow(selected.order_id, action, extra);
            if (action === 'reject' && response.data.payment_url) {
                window.location.assign(response.data.payment_url);
                return;
            }
            if (action === 'reject' && response.data.rejection_completed) {
                setSelected(null);
                setBookings(previous => previous.map(row => row.order_id === selected.order_id ? {...row, booking_status: 'rejected', B_payment_status: 'refunded'} : row));
                setRejectionResult(response.data);
                try {
                    const refreshed = await adminAPI.bookings.getAll(listParams(page));
                    setBookings(refreshed.data?.data || []);
                } catch { /* Rejection already completed; do not replace success with a list-refresh error. */ }
                return;
            }
            const updated = await adminAPI.bookings.getAll(listParams(page));
            setBookings(updated.data?.data || []);
            setSelected(updated.data?.data?.find((row) => row.order_id === selected.order_id) || null);
        } catch (err) {
            setErrorMessage(err.response?.data?.message || i18n.t('Không thể cập nhật trạng thái.', { ns: 'legacy', keySeparator: false }));
        } finally {
            setWorkflowBusy(false);
        }
    };
    const approveCancellation = async () => {
        if (workflowBusy || !selected?.refund_request?.refund_request_id) return;
        setWorkflowBusy(true);
        try {
            await adminAPI.refunds.approveCancellation(selected.refund_request.refund_request_id);
            const updated = await adminAPI.bookings.getAll(listParams(page));
            setBookings(updated.data?.data || []);
            setSelected(updated.data?.data?.find((row) => row.order_id === selected.order_id) || null);
        } catch (err) {
            setErrorMessage(err.response?.data?.message || i18n.t('refunds.adminActionFailed'));
        } finally { setWorkflowBusy(false); }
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
            setSelected(null);
            setErrorMessage(i18n.t("Không thể xuất hóa đơn. Vui lòng thử lại.", { ns: 'legacy', keySeparator: false }));
        } finally {
            setExportingPdf(false);
        }
    };

    useEffect(() => {
        const handler = (e) => {
            if (filterRef.current && !filterRef.current.contains(e.target)) setIsFilterOpen(false);
        };
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, []);

    // Tham số lọc dùng chung (không gồm trạng thái và trang)
    const baseParams = () => ({
        ...dateFilterToParams(filters.created, 'created_'),
        ...dateFilterToParams(filters.arrival, 'arrival_'),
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
                const res = await adminAPI.bookings.getAll(listParams(page));
                if (requestId !== requestRef.current) return;
                setBookings(res.data?.data || []);
                setPagination(res.data?.pagination || {});
            } catch (err) {
                if (requestId !== requestRef.current || err.response?.status === 401) return;
                setErrorMessage(err.response?.data?.message || 'Không thể tải danh sách đặt bàn.');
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
                const res = await adminAPI.bookings.getStats(baseParams());
                setStats(res.data?.data || {});
            } catch (err) {
                console.error('Lỗi tải thống kê', err);
            }
        })();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [filters.created, filters.arrival, filters.userId, filters.method, billId]);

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
        const cleared = { created: emptyDateFilter(), arrival: emptyDateFilter(), userId: '', status: '', method: '' };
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
                ? `${pagination.total} bookings match the current filters, exceeding the export limit of ${EXPORT_LIMIT}. Narrow the filters (for example, select fewer dates) and try again.`
                : `Có ${pagination.total} đơn khớp bộ lọc, vượt giới hạn xuất ${EXPORT_LIMIT} đơn. Vui lòng thu hẹp bộ lọc (ví dụ chọn ít ngày hơn) rồi xuất lại.`);
            return;
        }
        try {
            setExporting(true);
            const rows = await fetchAllRows((p, per) => adminAPI.bookings.getAll(listParams(p, per)));
            await downloadXlsx(
                document.documentElement.lang === 'en' ? 'bookings.xlsx' : 'don-dat-ban.xlsx',
                i18n.t('Đặt bàn', { ns: 'legacy', keySeparator: false }),
                [
                    { header: i18n.t('Mã hóa đơn', { ns: 'legacy', keySeparator: false }), width: 16, type: 'text' },
                    { header: i18n.t('ID người dùng', { ns: 'legacy', keySeparator: false }), width: 14, type: 'number' },
                    { header: i18n.t('Tên người dùng', { ns: 'legacy', keySeparator: false }), width: 18, type: 'text' },
                    { header: i18n.t('Số điện thoại', { ns: 'legacy', keySeparator: false }), width: 15, type: 'text' },
                    { header: i18n.t('Bàn', { ns: 'legacy', keySeparator: false }), width: 12, type: 'text' },
                    { header: i18n.t('Ngày khách đến', { ns: 'legacy', keySeparator: false }), width: 16, type: 'text' },
                    { header: i18n.t('Giờ', { ns: 'legacy', keySeparator: false }), width: 15, type: 'text' },
                    { header: i18n.t('Trạng thái', { ns: 'legacy', keySeparator: false }), width: 16, type: 'text' },
                    { header: i18n.t('Phương thức', { ns: 'legacy', keySeparator: false }), width: 14, type: 'text' },
                    { header: i18n.t('Tổng tiền', { ns: 'legacy', keySeparator: false }), width: 16, type: 'money' },
                    { header: i18n.t('Ngày tạo', { ns: 'legacy', keySeparator: false }), width: 21, type: 'datetime' },
                ],
                rows.map((b) => [
                    b.bill?.bill_id,
                    b.user_id,
                    b.user?.username,
                    b.user?.tele_number,
                    tablesText(b.tables),
                    formatDate(b.booking_date),
                    timeRange(b),
                    BOOKING_STATUS[bookingDisplayStatus(b)]?.label || bookingDisplayStatus(b),
                    methodLabel(b.bill?.payment_method),
                    b.bill?.total_price,
                    b.created_at,
                ]),
            );
        } catch (err) {
            setErrorMessage(err.response?.data?.message || 'Xuất Excel thất bại. Vui lòng thử lại.');
        } finally {
            setExporting(false);
        }
    };

    const hasDate = (f) => f.dates.length > 0 || !!f.month;
    const activeFilterCount = [
        hasDate(filters.created), hasDate(filters.arrival),
        filters.userId, filters.status, filters.method,
    ].filter(Boolean).length;

    const inputClass = 'w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:border-red-500 focus:ring-1 focus:ring-red-500';
    const bill = selected?.bill;

    return (
        <div>
            {/* Thống kê */}
            <div className="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-4 gap-3 mb-5">
                <OrderStatCard label={i18n.t("Tổng đặt bàn", { ns: 'legacy', keySeparator: false })} value={stats.total} icon="fa-chair" tone="red" />
                {STAT_CARDS.map((c) => (
                    <OrderStatCard key={c.key} label={c.label} value={stats[c.key]} icon={c.icon} tone={c.tone} />
                ))}
            </div>

            {/* Thanh công cụ */}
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
                                <DateFilter label={i18n.t("Ngày", { ns: 'legacy', keySeparator: false })} value={draft.created} onChange={(created) => setDraft({ ...draft, created })} />
                            </div>
                            <div className="mb-4">
                                <label className="block text-sm font-semibold text-gray-700 mb-1">{i18n.t("Ngày khách đến", { ns: 'legacy', keySeparator: false })}</label>
                                <DateFilter label={i18n.t("Ngày", { ns: 'legacy', keySeparator: false })} value={draft.arrival} onChange={(arrival) => setDraft({ ...draft, arrival })} />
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
                                <label className="block text-sm font-semibold text-gray-700 mb-1">{i18n.t("Trạng thái đặt bàn", { ns: 'legacy', keySeparator: false })}</label>
                                <select value={draft.status} onChange={(e) => setDraft({ ...draft, status: e.target.value })} className={inputClass}>
                                    <option value="">{i18n.t("Tất cả", { ns: 'legacy', keySeparator: false })}</option>
                                    {Object.entries(BOOKING_STATUS).map(([key, s]) => (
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
            <Card title={`${i18n.t("Danh sách đặt bàn", { ns: 'legacy', keySeparator: false })} (${pagination.total ?? 0})`}>
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="bg-red-600 text-white border-b">
                            <tr>
                                <th className="px-4 py-2 text-left">{i18n.t("Mã HĐ", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="px-4 py-2 text-left">{i18n.t("Khách hàng", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="px-4 py-2 text-left">{i18n.t("Bàn", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="px-4 py-2 text-left">{i18n.t("Ngày đến", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="px-4 py-2 text-left">{i18n.t("Giờ", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="px-4 py-2 text-left">{i18n.t("Trạng thái", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="px-4 py-2 text-left">{i18n.t("Phương thức", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="px-4 py-2 text-left">{i18n.t("Ngày tạo", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="px-4 py-2 text-left">{i18n.t("Hành động", { ns: 'legacy', keySeparator: false })}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr><td colSpan={9}><TableLoading /></td></tr>
                            ) : bookings.length === 0 ? (
                                <tr><td colSpan={9} className="px-4 py-3 text-center text-gray-500">{i18n.t("Không có dữ liệu", { ns: 'legacy', keySeparator: false })}</td></tr>
                            ) : bookings.map((b) => (
                                <tr key={b.order_id} className="border-b hover:bg-gray-50">
                                    <td className="px-4 py-2 font-mono text-xs font-bold">{b.bill?.bill_id || '—'}</td>
                                    <td className="px-4 py-2">
                                        <div className="font-semibold">{b.user?.username || 'N/A'}</div>
                                        <div className="text-xs text-gray-500">{b.user?.tele_number || '—'}</div>
                                    </td>
                                    <td className="px-4 py-2 font-semibold">{tablesText(b.tables)}</td>
                                    <td className="px-4 py-2 text-xs">{formatDate(b.booking_date)}</td>
                                    <td className="px-4 py-2 text-xs">{timeRange(b)}</td>
                                    <td className="px-4 py-2">
                                        <Badge variant={BOOKING_STATUS[bookingDisplayStatus(b)]?.color}>
                                            {BOOKING_STATUS[bookingDisplayStatus(b)]?.label || b.booking_status || '—'}
                                        </Badge>
                                    </td>
                                    <td className="px-4 py-2 font-semibold">{methodLabel(b.bill?.payment_method)}</td>
                                    <td className="px-4 py-2 text-xs">{formatDateTime(b.created_at)}</td>
                                    <td className="px-4 py-2">
                                        <button
                                            onClick={() => { setSelected(b); setNoShowHandling('waste'); setNoShowReason(''); }}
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
            {selected && (
                <div
                    className="fixed inset-0 z-[1100] flex items-center justify-center p-4"
                    style={{ backgroundColor: 'rgba(0, 0, 0, 0.5)' }}
                    onClick={() => setSelected(null)}
                >
                    <div className="bg-white dark:bg-gray-900 dark:text-gray-100 rounded-lg max-w-2xl w-full max-h-[90vh] flex flex-col overflow-hidden" onClick={(e) => e.stopPropagation()}>
                        <div className="shrink-0 bg-red-600 px-6 py-4 flex justify-between items-center border-b">
                            <h2 className="text-xl font-bold text-white">{i18n.t("Chi tiết đặt bàn", { ns: 'legacy', keySeparator: false })}</h2>
                            <button onClick={() => setSelected(null)} className="text-2xl text-white hover:text-gray-200">×</button>
                        </div>

                        <div className="min-h-0 flex-1 overflow-y-auto p-6 space-y-6">
                            <div>
                                <h3 className="font-bold text-lg mb-3">{i18n.t("Thông tin đặt bàn", { ns: 'legacy', keySeparator: false })}</h3>
                                <div className="grid grid-cols-2 gap-4">
                                    <div className="min-w-0">
                                        <p className="text-xs text-gray-500">{i18n.t("Mã hóa đơn", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="font-mono font-bold text-sm">{bill?.bill_id || '—'}</p>
                                    </div>
                                    <div className="min-w-0">
                                        <p className="text-xs text-gray-500">{i18n.t("Số thứ tự đơn", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="font-mono font-bold text-sm">{selected.order_stt || selected.order_id}</p>
                                    </div>
                                    <div className="min-w-0">
                                        <p className="text-xs text-gray-500">{i18n.t("Bàn", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="text-sm font-semibold">{tablesText(selected.tables)}</p>
                                    </div>
                                    <div className="min-w-0">
                                        <p className="text-xs text-gray-500">{i18n.t("Ngày khách đến", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="text-sm font-semibold">{formatDate(selected.booking_date)}</p>
                                    </div>
                                    <div className="min-w-0">
                                        <p className="text-xs text-gray-500">{i18n.t("Giờ bắt đầu nấu", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="text-sm font-semibold">{formatTime(selected.preparation_estimated_at)}</p>
                                    </div>
                                    <div className="min-w-0">
                                        <p className="text-xs text-gray-500">{i18n.t("Giờ khách đến", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="text-sm font-semibold">{timeRange(selected)}</p>
                                    </div>
                                    {selected.guest_count && <p className="col-span-2 min-w-0 text-sm">{i18n.t('seating.guests')}: {selected.guest_count} · {i18n.t(selected.seating_together ? 'seating.together' : 'seating.split')}</p>}
                                </div>
                            </div>

                            <div className="border-t border-red-600 pt-4">
                                <h3 className="font-bold text-lg mb-3">{i18n.t("Thông tin khách hàng", { ns: 'legacy', keySeparator: false })}</h3>
                                <div className="grid grid-cols-2 gap-4">
                                    <div>
                                        <p className="text-xs text-gray-500">{i18n.t("Tên", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="font-semibold">{selected.user?.username || 'N/A'}</p>
                                    </div>
                                    <div>
                                        <p className="text-xs text-gray-500">Email</p>
                                        <p className="text-sm">{selected.user?.email || '—'}</p>
                                    </div>
                                    <div>
                                        <p className="text-xs text-gray-500">{i18n.t("Điện thoại", { ns: 'legacy', keySeparator: false })}</p>
                                        <p className="text-sm">{selected.user?.tele_number || 'N/A'}</p>
                                    </div>
                                </div>
                            </div>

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
                                        {(selected.items || []).map((item, i) => (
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
                                                {formatCurrency(selected.subtotal_price || 0)}</td>
                                        </tr>
                                        {bill?.sale_off_percentage != null && (
                                            <tr>
                                                <td colSpan={2} className="py-2 px-3 font-bold border border-black text-orange-500">{i18n.t("Giảm giá sự kiện:", { ns: 'legacy', keySeparator: false })}</td>
                                                <td className="py-2 px-3 text-right font-bold text-orange-500 border border-black">
                                                    {Number(bill.sale_off_percentage)}%
                                                </td>
                                            </tr>
                                        )}
                                        {bill?.payment_method === 'vnpay' && bill?.sale_off_percentage == null && Number(selected.subtotal_price || 0) > Number(bill?.total_price || 0) && (
                                            <tr>
                                                <td colSpan={2} className="py-2 px-3 font-bold border border-black text-orange-500">{i18n.t("Giảm giá VNPay:", { ns: 'legacy', keySeparator: false })}</td>
                                                <td className="py-2 px-3 text-right font-bold text-orange-500 border border-black">
                                                    -{formatCurrency(Number(selected.subtotal_price || 0) - Number(bill?.total_price || 0))}</td>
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
                                        <p className="text-xs text-gray-500">{i18n.t("Trạng thái đặt bàn", { ns: 'legacy', keySeparator: false })}</p>
                                        <div className="mt-1">
                                            <Badge variant={BOOKING_STATUS[bookingDisplayStatus(selected)]?.color}>
                                                {BOOKING_STATUS[bookingDisplayStatus(selected)]?.label || selected.booking_status || '—'}
                                            </Badge>
                                        </div>
                                    </div>
                                    <div>
                                        <p className="text-xs text-gray-500">{i18n.t("Trạng thái thanh toán", { ns: 'legacy', keySeparator: false })}</p>
                                        <div className="mt-1">
                                            <Badge variant={PAYMENT_STATUS[selected.B_payment_status]?.color}>
                                                {i18n.t(`orders.paymentStatus.${refundPaymentStatus(selected.B_payment_status, selected.refund_request)}`) || '—'}
                                            </Badge>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div className="border-t border-red-600 pt-4">
                                <h3 className="font-bold text-lg mb-3">Timeline</h3>
                                <div className="space-y-2 text-sm">
                                    <div className="flex justify-between">
                                        <span>{i18n.t("Thanh toán / tạo đơn lúc:", { ns: 'legacy', keySeparator: false })}</span>
                                        <span>{formatDateTime(selected.created_at)}</span>
                                    </div>
                                </div>
                            </div>

                            {selected.booking_status === 'guest_left' && selected.guest_arrived_at && selected.customer_leave_reported_at && !selected.ready_at && <div className="rounded-lg border border-red-300 bg-red-50 p-4 dark:border-red-800 dark:bg-red-950">
                                <p className="text-sm">{i18n.t('orders.bookingWorkflow.guestLeftCompensation')}</p>
                                <textarea value={noShowReason} onChange={event => setNoShowReason(event.target.value)} maxLength={400} className="mt-3 min-h-20 w-full rounded border border-gray-300 bg-white p-2 text-gray-900 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100" />
                                <button disabled={workflowBusy || noShowReason.trim().length < 3} onClick={() => performWorkflow('guest_late_leave', { reason: noShowReason.trim() })} className="mt-3 min-h-11 rounded bg-red-700 px-4 text-white disabled:opacity-50">{i18n.t('Xác nhận đã bồi thường', { ns: 'legacy', keySeparator: false })}</button>
                            </div>}

                            {selected.delivery_transfer && <div className="border-t border-red-600 pt-4 text-sm">
                                <h3 className="font-bold text-lg mb-2">{i18n.t('orders.transfer')}</h3>
                                <p>{i18n.t('Trạng thái', { ns: 'legacy', keySeparator: false })}: {i18n.t(`bookingTransfer.${selected.delivery_transfer.status}`, { defaultValue: selected.delivery_transfer.status })}</p>
                                <p>{i18n.t('orders.transferAddress')}: {selected.delivery_transfer.address}</p>
                                <p>{i18n.t('orders.transferReason')}: {selected.delivery_transfer.request_reason || '—'}</p>
                                <p>{i18n.t('orders.estimatedDeliveryStart')}: {formatDateTime(selected.delivery_transfer.estimated_delivery_start_at)}</p>
                                <p>{i18n.t('orders.estimatedDeliveryArrival')}: {formatDateTime(selected.delivery_transfer.estimated_arrival_at)}</p>
                            </div>}

                        </div>

                        <div className="shrink-0 border-t border-red-600 bg-white px-6 py-4 dark:bg-gray-900 flex flex-wrap items-center gap-2">
                                {selected.booking_status === 'cancellation_pending' && <button disabled={workflowBusy || !selected.refund_request?.refund_request_id} onClick={approveCancellation} className="min-h-11 rounded bg-red-700 px-4 font-semibold text-white disabled:opacity-50">{workflowBusy ? i18n.t('refunds.loading') : i18n.t('orders.approveCancellation')}</button>}
                                {selected.booking_status === 'waiting_approval' && <><button disabled={workflowBusy} onClick={() => performWorkflow('accept')} className="min-h-11 px-4 bg-green-600 text-white rounded disabled:cursor-wait disabled:opacity-60">{workflowBusy ? <><i className="fas fa-spinner animate-spin mr-2" aria-hidden="true" />{i18n.t('Đang xử lý...', { ns: 'legacy', keySeparator: false })}</> : i18n.t('Nhận đơn', { ns: 'legacy', keySeparator: false })}</button><button disabled={workflowBusy} onClick={() => performWorkflow('reject')} className="min-h-11 px-4 bg-red-700 text-white rounded disabled:cursor-wait disabled:opacity-60">{workflowBusy ? <><i className="fas fa-spinner animate-spin mr-2" aria-hidden="true" />{i18n.t('Đang xử lý...', { ns: 'legacy', keySeparator: false })}</> : i18n.t('Từ chối / hoàn tiền', { ns: 'legacy', keySeparator: false })}</button></>}
                                {['scheduled', 'diner_arrived'].includes(selected.booking_status) && (selected.items || []).length > 0 && !selected.preparation_started_at && <button disabled={workflowBusy || selected.kitchen_status !== 'cooking' || !selected.preparation_estimated_at || workflowClock < Date.parse(selected.preparation_estimated_at)} onClick={() => performWorkflow('prep_start')} className="min-h-11 px-4 bg-orange-600 text-white rounded disabled:cursor-not-allowed disabled:opacity-50" title={selected.kitchen_status !== 'cooking' || !selected.preparation_estimated_at || workflowClock < Date.parse(selected.preparation_estimated_at) ? i18n.t('orders.bookingWorkflow.prepStartDisabled') : undefined}>{i18n.t('Bếp xác nhận nấu', { ns: 'legacy', keySeparator: false })}</button>}
                                {['preparing', 'diner_arrived'].includes(selected.booking_status) && selected.preparation_started_at && !selected.ready_at && <button disabled={workflowBusy || selected.kitchen_status !== 'completed'} onClick={() => performWorkflow('ready')} className="min-h-11 px-4 bg-blue-600 text-white rounded disabled:cursor-not-allowed disabled:opacity-50" title={selected.kitchen_status !== 'completed' ? i18n.t('orders.bookingWorkflow.readyDisabled') : undefined}>{workflowBusy ? i18n.t('Đang xử lý...', { ns: 'legacy', keySeparator: false }) : i18n.t('Món ăn đã sẵn sàng', { ns: 'legacy', keySeparator: false })}</button>}
                                {['scheduled','preparing','prepared','diner_arrived','dining'].includes(selected.booking_status) && selected.customer_arrival_reported_at && !selected.guest_arrived_at && <button disabled={workflowBusy || workflowClock < Date.parse(`${String(selected.booking_date).slice(0,10)}T${selected.start_time}:00`)} onClick={() => performWorkflow('guest_arrived')} className="min-h-11 px-4 bg-green-700 text-white rounded disabled:cursor-not-allowed disabled:opacity-50">{i18n.t('orders.status.booking.diner_arrived')}</button>}
                                {selected.booking_status === 'dining' && selected.customer_leave_reported_at && <button disabled={workflowBusy} onClick={() => performWorkflow('guest_left')} className="min-h-11 px-4 bg-gray-700 text-white rounded disabled:opacity-50">{i18n.t('orders.status.booking.guest_left')}</button>}
                                <button
                                    onClick={() => handleExportPdf(bill?.bill_id)}
                                    disabled={exportingPdf || !bill?.bill_id}
                                    className="min-h-11 shrink-0 px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700 text-sm font-semibold disabled:opacity-50"
                                >
                                    {exportingPdf ? i18n.t("Đang xuất...", { ns: 'legacy', keySeparator: false }) : i18n.t("Xuất PDF", { ns: 'legacy', keySeparator: false })}
                                </button>
                                <button
                                    onClick={() => setSelected(null)}
                                    className="ml-auto min-h-11 shrink-0 px-4 py-2 bg-gray-300 text-gray-800 rounded hover:bg-gray-400 text-sm"
                                >{i18n.t("Đóng", { ns: 'legacy', keySeparator: false }) + " "}</button>
                        </div>
                    </div>
                </div>
            )}

            {rejectionResult && createPortal(<Modal isOpen title={i18n.t('orders.rejectionCompleteTitle')} zIndexOverride={1200} showHeaderClose cancelText={i18n.t('inventory.close')} onClose={() => setRejectionResult(null)}>
                <p className="text-gray-800 dark:text-gray-100">{i18n.t('orders.rejectionComplete', {type: i18n.t(rejectionResult.order_type === 'delivery' ? 'orders.rejectionDelivery' : 'orders.rejectionBooking'), bill: rejectionResult.bill_id, username: rejectionResult.username})}</p>
            </Modal>, document.body)}

            {/* Modal lỗi */}
            {errorMessage && createPortal(<Modal
                isOpen={!!errorMessage}
                title={i18n.t("Thông báo", { ns: 'legacy', keySeparator: false })}
                dialogLabel={i18n.t("Thông báo", { ns: 'legacy', keySeparator: false })}
                zIndexOverride={1200}
                showHeaderClose
                showFooterClose={false}
                onClose={() => setErrorMessage(null)}
            >
                <p className="text-gray-800 dark:text-gray-100" role="alert">{errorMessage}</p>
            </Modal>, document.body)}
        </div>
    );
};

export default AdminBookingsTab;
