import SaveInvoiceMenu from '../../components/Chatbot/SaveInvoiceMenu';
import { useSearchParams } from 'react-router-dom';
import { formatCurrency } from '../../utils/formatCurrency.js';
import React, { useState, useEffect } from 'react';
import { billService, extractListData, deliveryAPI, bookingService, refundAPI } from '../../services/api';
import { Loading, ErrorMessage, Card, Badge, EmptyState, Modal } from '../../components/Shared';
import { translateDishName } from '../../dishTranslations';
import i18n from '../../i18n';

const TYPE_FILTERS = [
    { id: 'all', get label() { return i18n.t("Tất cả", { ns: 'legacy', keySeparator: false }); } },
    { id: 'booking_table', get label() { return i18n.t("Đặt bàn", { ns: 'legacy', keySeparator: false }); } },
    { id: 'delivery', get label() { return i18n.t("Đặt ship", { ns: 'legacy', keySeparator: false }); } },
];

const orderStatusLabel = (type, status) => i18n.t(`orders.status.${type}.${status}`, { defaultValue: status || '—' });

// Trạng thái nghiệp vụ của đơn ship, độc lập với trạng thái thanh toán.
const DELIVERY_STATUS_INFO = {
    waiting_payment: { get label() { return orderStatusLabel('delivery', 'waiting_payment'); }, variant: 'warning' },
    waiting_approval: { get label() { return orderStatusLabel('delivery', 'waiting_approval'); }, variant: 'warning' },
    scheduled: { get label() { return orderStatusLabel('delivery', 'scheduled'); }, variant: 'info' },
    preparing: { get label() { return orderStatusLabel('delivery', 'preparing'); }, variant: 'info' },
    prepared: { get label() { return orderStatusLabel('delivery', 'prepared'); }, variant: 'success' },
    shipping: { get label() { return orderStatusLabel('delivery', 'shipping'); }, variant: 'info' },
    awaiting_customer: { get label() { return orderStatusLabel('delivery', 'awaiting_customer'); }, variant: 'warning' },
    completed: { get label() { return orderStatusLabel('delivery', 'completed'); }, variant: 'success' },
    rejected: { get label() { return orderStatusLabel('delivery', 'rejected'); }, variant: 'danger' },
    cancelled: { get label() { return orderStatusLabel('delivery', 'cancelled'); }, variant: 'danger' },
    cancellation_pending: { get label() { return orderStatusLabel('delivery', 'cancellation_pending'); }, variant: 'warning' },
};

const DELIVERY_STATUS_FILTERS = [
    { id: 'all', get label() { return i18n.t('Tất cả', { ns: 'legacy', keySeparator: false }); } },
    ...['waiting_approval', 'scheduled', 'preparing', 'prepared', 'shipping', 'awaiting_customer', 'completed', 'rejected', 'cancelled', 'cancellation_pending']
        .map(id => ({ id, get label() { return orderStatusLabel('delivery', id); } })),
];
// Trạng thái đơn đặt bàn (khớp enum booking_status ở backend)
const BOOKING_STATUS_INFO = {
    waiting_info: { get label() { return orderStatusLabel('booking', 'waiting_info'); }, variant: 'warning' },
    waiting_confirmation: { get label() { return orderStatusLabel('booking', 'waiting_confirmation'); }, variant: 'warning' },
    waiting_payment: { get label() { return orderStatusLabel('booking', 'waiting_payment'); }, variant: 'warning' },
    waiting_approval: { get label() { return orderStatusLabel('booking', 'waiting_approval'); }, variant: 'warning' },
    scheduled: { get label() { return orderStatusLabel('booking', 'scheduled'); }, variant: 'info' },
    preparing: { get label() { return orderStatusLabel('booking', 'preparing'); }, variant: 'info' },
    prepared: { get label() { return orderStatusLabel('booking', 'prepared'); }, variant: 'success' },
    diner_arrived: { get label() { return orderStatusLabel('booking', 'diner_arrived'); }, variant: 'success' },
    dining: { get label() { return orderStatusLabel('booking', 'dining'); }, variant: 'success' },
    guest_left: { get label() { return orderStatusLabel('booking', 'guest_left'); }, variant: 'info' },
    no_show: { get label() { return orderStatusLabel('booking', 'no_show'); }, variant: 'danger' },
    completed: { get label() { return orderStatusLabel('booking', 'completed'); }, variant: 'success' },
    compensated: { get label() { return orderStatusLabel('booking', 'compensated'); }, variant: 'danger' },
    transfer_requested: { get label() { return orderStatusLabel('booking', 'transfer_requested'); }, variant: 'warning' },
    rejected: { get label() { return orderStatusLabel('booking', 'rejected'); }, variant: 'danger' },
    cancelled: { get label() { return orderStatusLabel('booking', 'cancelled'); }, variant: 'danger' },
    cancellation_pending: { get label() { return orderStatusLabel('booking', 'cancellation_pending'); }, variant: 'warning' },
    converted_to_delivery: { get label() { return orderStatusLabel('booking', 'converted_to_delivery'); }, variant: 'info' },
};

const BOOKING_STATUS_FILTERS = [
    { id: 'all', get label() { return i18n.t('Tất cả', { ns: 'legacy', keySeparator: false }); } },
    ...['waiting_approval', 'scheduled', 'preparing', 'prepared', 'diner_arrived', 'dining', 'completed', 'no_show', 'compensated', 'transfer_requested', 'rejected', 'cancelled', 'cancellation_pending']
        .map((id) => ({ id, get label() { return orderStatusLabel('booking', id); } })),
];

const bookingDisplayStatus = (booking) => booking?.booking_status === 'guest_left' ? 'diner_arrived' : (booking?.booking_status || 'waiting_info');

const getTodayDateKey = () => {
    const today = new Date();
    return `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
};

const I18nText = ({ translationKey }) => i18n.t(translationKey);

const OrdersPage = () => {
    const [searchParams, setSearchParams] = useSearchParams();
    const invoiceCode = searchParams.get('invoice') || '';
    const invoiceSearch = searchParams.get('invoice_search') || '';
    const activeLookup = invoiceCode || invoiceSearch;
    const lookupParams = invoiceCode ? { invoice: invoiceCode } : invoiceSearch ? { invoice_search: invoiceSearch } : undefined;
    const [orders, setOrders] = useState([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const [typeFilter, setTypeFilter] = useState('all');
    const [statusFilter, setStatusFilter] = useState('all');

    const [detailBill, setDetailBill] = useState(null); // bill đang xem chi tiết (null = đóng modal)
    const [errorMessage, setErrorMessage] = useState(null);
    const [searchBillId, setSearchBillId] = useState(activeLookup.replace(/\D/g, '').slice(0, 10));
    const [dateFilter, setDateFilter] = useState(() => activeLookup ? '' : getTodayDateKey());
    const [presenceBusy, setPresenceBusy] = useState(false);
    const [presenceMessage, setPresenceMessage] = useState('');
    const [presenceErrorOrderId, setPresenceErrorOrderId] = useState(null);
    const [deliveryReceiptBusy, setDeliveryReceiptBusy] = useState(false);
    const [cancelRequestBill, setCancelRequestBill] = useState(null);
    const [cancelRequestFields, setCancelRequestFields] = useState({ request_reason: '', bank_account_number: '', bank_name: '', account_holder_name: '' });
    const [cancelBusy, setCancelBusy] = useState(false);

    useEffect(() => {
        fetchOrders();
    }, [invoiceCode, invoiceSearch]);

    useEffect(() => {
        setSearchBillId(activeLookup.replace(/\D/g, '').slice(0, 10));
        setDateFilter(activeLookup ? '' : getTodayDateKey());
        setTypeFilter('all');
        setStatusFilter('all');
        setDetailBill(null);
    }, [invoiceCode, invoiceSearch]);

    useEffect(() => {
        if (activeLookup) {
            const bill = orders.find((item) => String(item.bill_id) === activeLookup);
            setDetailBill(bill || null);
        }
    }, [activeLookup, orders]);

    const fetchOrders = async () => {
        try {
            setLoading(true);
            setError(null);
            const response = await billService.getBills(lookupParams); // lấy tất cả loại đơn
            const rows = extractListData(response);
            setOrders(rows);
            return rows;
        } catch (err) {
            if (err.response?.status === 401) return;
            setError(err.response?.data?.message || 'Không thể tải lịch sử giao dịch. Vui lòng thử lại.');
            console.error(err);
            return [];
        } finally {
            setLoading(false);
        }
    };

    const confirmDeliveryReceived = async (deliveryId, orderId) => {
        if (deliveryReceiptBusy) return;
        try {
            setDeliveryReceiptBusy(true);
            await deliveryAPI.confirmReceived(deliveryId);
            const rows = await fetchOrders();
            const updated = rows.find(row => row.order_id === orderId);
            if (updated) setDetailBill(updated);
        } catch (err) {
            setErrorMessage(err.response?.data?.message || i18n.t('orders.deliveryReceiptFailed'));
        } finally {
            setDeliveryReceiptBusy(false);
        }
    };

    const handleTypeFilterChange = (id) => {
        setTypeFilter(id);
        setStatusFilter('all'); // reset bộ lọc trạng thái khi đổi loại đơn
    };

    const handleInvoiceSearchKeyDown = (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();

        const nextInvoice = searchBillId.trim();
        if (!nextInvoice && !activeLookup) {
            setDateFilter((current) => current || getTodayDateKey());
            return;
        }
        if (nextInvoice === activeLookup) return;

        const nextParams = new URLSearchParams(searchParams);
        nextParams.delete('invoice');
        if (nextInvoice) nextParams.set('invoice_search', nextInvoice);
        else nextParams.delete('invoice_search');
        setSearchParams(nextParams);
    };

    const getStatusText = (status) => DELIVERY_STATUS_INFO[status]?.label ?? status ?? '—';

    const getStatusColor = (status) => DELIVERY_STATUS_INFO[status]?.variant ?? 'warning';

    const formatDateTime = (dateString) => {
        if (!dateString) return '—';
        const date = new Date(dateString);
        const hours = date.getHours().toString().padStart(2, '0');
        const minutes = date.getMinutes().toString().padStart(2, '0');
        const day = date.getDate().toString().padStart(2, '0');
        const month = (date.getMonth() + 1).toString().padStart(2, '0');
        const year = date.getFullYear();
        return `${hours}:${minutes} ${day}/${month}/${year}`;
    };

    // Trích HH:MM từ giờ thuần, datetime có dấu cách, hoặc ISO.
    const formatTime = (value) => {
        if (!value) return '—';
        const time = String(value).trim();
        const match = time.match(/(?:^|[T\s])(\d{1,2}):(\d{2})(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/i);
        if (match) return `${match[1].padStart(2, '0')}:${match[2]}`;
        return time.substring(0, 5);
    };

    const getDateKey = (value) => {
        if (!value) return '';
        const text = String(value);
        if (/^\d{4}-\d{2}-\d{2}$/.test(text)) return text;
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) return '';
        const year = date.getFullYear();
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
    };

    const formatDateOnly = (value) => {
        const dateKey = getDateKey(value);
        if (!dateKey) return '—';
        const [year, month, day] = dateKey.split('-');
        return `${day}/${month}/${year}`;
    };

    const getLocalDate = (value) => {
        if (!value) return '';
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) return '';
        const year = date.getFullYear();
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
    };

    const getOrderFilterDate = (order) => order.order_type === 'booking_table' && !order.delivery
        ? getDateKey(order.booking_table?.booking_date)
        : getLocalDate(order.created_at);

    const getFilteredOrders = () => {
        let result = orders;
        if (typeFilter === 'booking_table') {
            result = result.filter(o => o.order_type === 'booking_table' && !o.delivery);
        } else if (typeFilter === 'delivery') {
            result = result.filter(o => o.order_type === 'delivery' || (o.order_type === 'booking_table' && !!o.delivery));
        }
        if (typeFilter === 'delivery' && statusFilter !== 'all') {
            result = result.filter(o => (o.delivery?.delivery_status || (o.booking_table ? 'waiting_approval' : null)) === statusFilter);
        }
        if (typeFilter === 'booking_table' && statusFilter !== 'all') {
            result = result.filter(o => bookingDisplayStatus(o.booking_table) === statusFilter || o.booking_table?.booking_status === statusFilter);
        }
        if (searchBillId.trim() && (!invoiceCode || searchBillId !== invoiceCode.replace(/\D/g, '').slice(0, 10))) {
            result = result.filter(o => [o.bill_id, o.order_id].some(code => String(code || '').includes(searchBillId.trim())));
        }
        if (dateFilter) {
            result = result.filter(o => getOrderFilterDate(o) === dateFilter);
        }
        return result;
    };

    const reportPresence = async (action, targetBill = detailBill) => {
        if (!targetBill || presenceBusy) return;
        setPresenceBusy(true); setPresenceMessage(''); setPresenceErrorOrderId(null);
        try {
            await bookingService.presence(targetBill.order_id, action);
            const updated = await fetchOrders();
            const refreshed = updated.find(row => row.order_id === targetBill.order_id) || targetBill;
            if (detailBill?.order_id === targetBill.order_id) setDetailBill(refreshed);
        } catch (requestError) {
            setPresenceMessage(requestError.response?.data?.message || i18n.t('orders.presenceFailed'));
            setPresenceErrorOrderId(targetBill.order_id);
        } finally { setPresenceBusy(false); }
    };

    const canReportBookingArrival = (bill) => {
        const booking = bill?.booking_table;
        return bill?.order_type === 'booking_table' && !!booking && bill.is_paid
            && ['scheduled', 'preparing', 'prepared', 'diner_arrived', 'dining'].includes(booking.booking_status)
            && getDateKey(booking.booking_date) === getTodayDateKey()
            && !booking.customer_arrival_reported_at && !booking.guest_arrived_at
            && !bill.booking_delivery_transfer && !bill.delivery;
    };

    const canReportBookingLeave = (bill) => {
        const booking = bill?.booking_table;
        return bill?.order_type === 'booking_table' && !!booking && bill.is_paid
            && !!booking.guest_arrived_at && !booking.customer_leave_reported_at
            && ['scheduled', 'preparing', 'prepared', 'diner_arrived', 'dining'].includes(booking.booking_status)
            && getDateKey(booking.booking_date) === getTodayDateKey()
            && !bill.booking_delivery_transfer && !bill.delivery;
    };

    const hasPendingArrivalReport = (bill) => !!bill.booking_table?.customer_arrival_reported_at
        && !bill.booking_table?.guest_arrived_at
        && ['scheduled', 'preparing', 'prepared'].includes(bill.booking_table?.booking_status);

    const hasPendingLeaveReport = (bill) => bill.booking_table?.booking_status === 'dining'
        && !!bill.booking_table?.customer_leave_reported_at;

    const requestCancel = async () => {
        if (!cancelRequestBill || cancelBusy) return;
        try {
            setCancelBusy(true);
            await refundAPI.request(cancelRequestBill.order_id, cancelRequestFields);
            setCancelRequestBill(null);
            setCancelRequestFields({ request_reason: '', bank_account_number: '', bank_name: '', account_holder_name: '' });
            const updated = await fetchOrders();
            const refreshed = updated.find(row => row.order_id === cancelRequestBill.order_id);
            setDetailBill(refreshed || detailBill);
        } catch (requestError) { setErrorMessage(requestError.response?.data?.message || i18n.t('refunds.adminActionFailed')); }
        finally { setCancelBusy(false); }
    };

    const exportInvoicePdf = async (bill) => {
        const pdfWindow = window.open('about:blank', '_blank');
        try {
            if (!pdfWindow) {
                throw new Error('The browser blocked the invoice tab.');
            }

            const status = pdfWindow.document.createElement('div');
            status.textContent = i18n.t('orders.exportingPdf');
            status.setAttribute('role', 'status');
            status.setAttribute('aria-live', 'polite');
            Object.assign(pdfWindow.document.body.style, {
                alignItems: 'center',
                background: '#f9fafb',
                color: '#374151',
                display: 'flex',
                fontFamily: 'Arial, sans-serif',
                justifyContent: 'center',
                margin: '0',
                minHeight: '100vh',
            });
            Object.assign(status.style, {
                fontSize: '18px',
                fontWeight: '600',
                textAlign: 'center',
            });
            pdfWindow.document.body.replaceChildren(status);
            pdfWindow.document.title = i18n.t('orders.exportingPdf');

            const response = await billService.exportPdf(bill.bill_id);
            const blob = response.data instanceof Blob
                ? response.data
                : new Blob([response.data], { type: 'application/pdf' });
            const url = window.URL.createObjectURL(blob);
            pdfWindow.location.replace(url);

            const cleanupTimer = window.setInterval(() => {
                if (pdfWindow.closed) {
                    window.clearInterval(cleanupTimer);
                    window.URL.revokeObjectURL(url);
                }
            }, 1000);
        } catch (err) {
            pdfWindow?.close();
            setErrorMessage(i18n.t("Không thể xuất hóa đơn PDF. Vui lòng thử lại.", { ns: 'legacy', keySeparator: false }));
            console.error(err);
        }
    };

    if (loading) return <Loading />;

    const formatted = getFilteredOrders();

    return (
        <div className="bg-gray-50 pb-6 sm:pb-8">
            <div className="max-w-6xl mx-auto px-4 sm:px-6">
                <div className="flex items-center justify-end mb-6 flex-wrap gap-3">
                    <div className="grid w-full grid-cols-1 gap-2 min-[375px]:grid-cols-[auto_1fr] min-[375px]:items-center sm:flex sm:w-auto sm:flex-wrap sm:items-center">
                        <span className="text-sm font-medium text-gray-600 whitespace-nowrap">{i18n.t("Tìm theo mã hóa đơn", { ns: 'legacy', keySeparator: false })}</span>
                        <input
                            type="text" inputMode="numeric" maxLength={10}
                            value={searchBillId}
                            onChange={e => setSearchBillId(e.target.value.replace(/\D/g, '').slice(0, 10))}
                            onKeyDown={handleInvoiceSearchKeyDown}
                            placeholder={i18n.t("Nhập mã hóa đơn...", { ns: 'legacy', keySeparator: false })}
                            className="border rounded px-3 py-2 text-sm w-full min-w-0 sm:w-48 focus:outline-none focus:border-red-600"
                        />
                        <label className="text-sm font-medium text-gray-600 whitespace-nowrap" htmlFor="order-date-filter">{i18n.t('common.dateLabel')} </label>
                        <input
                            id="order-date-filter"
                            type="date"
                            value={dateFilter}
                            onChange={e => setDateFilter(e.target.value)}
                            className="border rounded px-3 py-2 text-sm w-full min-w-0 sm:w-auto focus:outline-none focus:border-red-600"
                        />
                    </div>
                </div>

                {error && <ErrorMessage message={error} onClose={() => setError(null)} />}

                <div className="bg-white rounded-2xl shadow-sm border border-gray-100 border-t-4 border-t-red-600 p-4 sm:p-6 mb-8">
                    <h2 className="text-2xl font-bold mb-4">{i18n.t("Các đơn đã đặt", { ns: 'legacy', keySeparator: false })}</h2>

                    {/* Bộ lọc */}
                    <div className="flex flex-wrap items-center justify-between gap-4 mb-6 pb-4 border-b">
                        <div className="flex flex-wrap gap-2">
                            {TYPE_FILTERS.map(f => (
                                <button
                                    key={f.id}
                                    onClick={() => handleTypeFilterChange(f.id)}
                                    className={`px-3 sm:px-4 py-2 rounded text-sm sm:text-base font-semibold whitespace-nowrap ${typeFilter === f.id
                                        ? 'bg-red-600 text-white'
                                        : 'bg-white border border-gray-300 text-gray-700 hover:border-red-600'
                                        }`}
                                >
                                    {f.label}
                                </button>
                            ))}
                        </div>

                        {typeFilter === 'delivery' && (
                            <div className="flex flex-wrap gap-2">
                                {DELIVERY_STATUS_FILTERS.map(f => (
                                    <button
                                        key={f.id}
                                        onClick={() => setStatusFilter(f.id)}
                                        className={`px-3 sm:px-4 py-2 rounded text-sm sm:text-base font-semibold whitespace-nowrap ${statusFilter === f.id
                                            ? 'bg-red-600 text-white'
                                            : 'bg-white border border-gray-300 text-gray-700 hover:border-red-600'
                                            }`}
                                    >
                                        {f.label}
                                    </button>
                                ))}
                            </div>
                        )}

                        {typeFilter === 'booking_table' && (
                            <div className="flex flex-wrap gap-2">
                                {BOOKING_STATUS_FILTERS.map(f => (
                                    <button
                                        key={f.id}
                                        onClick={() => setStatusFilter(f.id)}
                                        className={`px-3 sm:px-4 py-2 rounded text-sm sm:text-base font-semibold whitespace-nowrap ${statusFilter === f.id
                                            ? 'bg-red-600 text-white'
                                            : 'bg-white border border-gray-300 text-gray-700 hover:border-red-600'
                                            }`}
                                    >
                                        {f.label}
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>

                    {formatted.length === 0 ? (
                        <EmptyState
                            icon="🧾"
                            title={i18n.t("Không có đơn hàng", { ns: 'legacy', keySeparator: false })}
                            description={orders.length === 0
                                ? i18n.t("Bạn chưa có đơn hàng nào.", { ns: 'legacy', keySeparator: false })
                                : i18n.t("Không tìm thấy đơn hàng phù hợp với bộ lọc.", { ns: 'legacy', keySeparator: false })}
                        />
                    ) : (
                        <div className="space-y-4">
                            {formatted.map((bill, idx) => {
                                const isBooking = bill.order_type === 'booking_table' && !bill.delivery;
                                const booking = bill.booking_table;
                                const delivery = bill.delivery;

                                return (
                                    <Card
                                        key={bill.bill_id || bill.order_id || idx}
                                        title={
                                            <div className="flex items-baseline flex-wrap">
                                                <span>{i18n.t("Đơn hàng", { ns: 'legacy', keySeparator: false }) + " "}{bill.order_stt || bill.order_id || ''} {i18n.t("ngày", { ns: 'legacy', keySeparator: false })}{' '}{formatDateOnly(bill.created_at)}</span>
                                                <span className="sm:ml-[2.5cm] w-full sm:w-auto text-sm font-normal text-gray-500">{i18n.t("Mã hóa đơn:", { ns: 'legacy', keySeparator: false }) + " "}{bill.bill_id || '—'}</span>
                                            </div>
                                        }
                                    >
            <div className="mb-3">
                                            <Badge variant="info">{isBooking ? i18n.t("Đặt bàn", { ns: 'legacy', keySeparator: false }) : i18n.t("Đặt ship", { ns: 'legacy', keySeparator: false })}</Badge>
                                        </div>

                                        {isBooking ? (
                                            <div className="grid grid-cols-2 md:grid-cols-5 gap-4 mb-4">
                                                <div>
                                                    <p className="text-sm text-gray-600">{i18n.t("Bàn", { ns: 'legacy', keySeparator: false })}</p>
                                                    <p className="font-semibold text-lg">
                                                        {booking?.table_numbers?.length > 0 ? booking.table_numbers.join(', ') : '—'}
                                                    </p>
                                                </div>
                                                <div>
                                                    <p className="text-sm text-gray-600">{i18n.t("Ngày", { ns: 'legacy', keySeparator: false })}</p>
                                                    <p className="font-semibold">{formatDateOnly(booking?.booking_date)}</p>
                                                </div>
                                                <div>
                                                    <p className="text-sm text-gray-600">{i18n.t("Giờ", { ns: 'legacy', keySeparator: false })}</p>
                                                    <p className="font-semibold">{formatTime(booking?.start_time)} - {formatTime(booking?.end_time)}</p>
                                                </div>
                                                <div>
                                                    <p className="text-sm text-gray-600">{i18n.t("Tổng tiền", { ns: 'legacy', keySeparator: false })}</p>
                                                    <p className="font-bold text-red-600">{formatCurrency(bill.subtotal_price || bill.total_price || 0)}</p>
                                                </div>
                                                <div>
                                                    <p className="text-sm text-gray-600 mb-1">{i18n.t("Trạng thái", { ns: 'legacy', keySeparator: false })}</p>
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <Badge variant={BOOKING_STATUS_INFO[bookingDisplayStatus(booking)]?.variant ?? 'warning'}>
                                                            {BOOKING_STATUS_INFO[bookingDisplayStatus(booking)]?.label ?? orderStatusLabel('booking', booking?.booking_status)}
                                                        </Badge>
                                                        {booking?.B_payment_status && booking.B_payment_status !== 'paid' && <Badge variant="warning">{i18n.t(`orders.paymentStatus.${booking.B_payment_status}`, { defaultValue: booking.B_payment_status })}</Badge>}
                                                    </div>
                                                </div>
                                            </div>
                                        ) : (
                                            <div className="grid grid-cols-2 md:grid-cols-4 gap-4 mb-4">
                                                <div>
                                                    <p className="text-sm text-gray-600">{i18n.t("Địa chỉ", { ns: 'legacy', keySeparator: false })}</p>
                                                    <p className="font-semibold truncate" title={delivery?.address}>{delivery?.address || '—'}</p>
                                                </div>
                                                <div>
                                                    <p className="text-sm text-gray-600">{i18n.t("Ngày đặt", { ns: 'legacy', keySeparator: false })}</p>
                                                    <p className="font-semibold">{formatDateTime(bill.created_at)}</p>
                                                </div>
                                                <div>
                                                    <p className="text-sm text-gray-600">{i18n.t("Tổng tiền", { ns: 'legacy', keySeparator: false })}</p>
                                                    <p className="font-bold text-red-600">{formatCurrency(bill.subtotal_price || bill.total_price || 0)}</p>
                                                </div>
                                                <div>
                                                    <p className="text-sm text-gray-600 mb-1">{i18n.t("Trạng thái", { ns: 'legacy', keySeparator: false })}</p>
                                                    <Badge variant={getStatusColor(delivery?.delivery_status)}>
                                                        {getStatusText(delivery?.delivery_status)}
                                                    </Badge>
                                                </div>
                                            </div>
                                        )}

                                        <div className="flex flex-wrap gap-2 mt-4 pt-4 border-t">
                                            <button
                                                onClick={() => setDetailBill(bill)}
                                                className="px-4 py-2 text-sm font-bold rounded border-2 border-red-600 text-red-600 bg-white hover:bg-red-600 hover:text-white transition"
                                            >{i18n.t("Xem chi tiết hóa đơn", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                            {!isBooking && delivery?.delivery_status === 'awaiting_customer' && <button type="button" disabled={deliveryReceiptBusy} onClick={() => confirmDeliveryReceived(delivery.delivery_id, bill.order_id)} className="min-h-11 rounded bg-green-700 px-4 py-2 text-sm font-semibold text-white hover:bg-green-800 disabled:opacity-50">{i18n.t('orders.confirmDeliveryReceived')}</button>}
                                            <SaveInvoiceMenu billId={bill.bill_id} disabled={!bill.is_paid} onPdf={() => exportInvoicePdf(bill)} onError={setErrorMessage} />
                                            {isBooking && canReportBookingArrival(bill) && <button type="button" disabled={presenceBusy} onClick={() => reportPresence('arrived', bill)} className="ml-auto min-h-11 rounded border border-green-700 bg-white px-4 py-2 text-sm font-semibold text-green-700 hover:bg-green-50 disabled:cursor-wait disabled:opacity-60 dark:bg-gray-900 dark:hover:bg-green-950">{i18n.t('orders.arrived')}</button>}
                                            {isBooking && canReportBookingLeave(bill) && <button type="button" disabled={presenceBusy} onClick={() => reportPresence('wants_to_leave', bill)} className="ml-auto min-h-11 rounded border border-gray-700 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 disabled:cursor-wait disabled:opacity-60 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-gray-800">{i18n.t('orders.wantsToLeave')}</button>}
                                            {isBooking && hasPendingArrivalReport(bill) && <p role="status" className="ml-auto self-center text-sm text-green-700 dark:text-green-300">{i18n.t('orders.arrivalReported')}</p>}
                                            {isBooking && hasPendingLeaveReport(bill) && <p role="status" className="ml-auto self-center text-sm text-gray-700 dark:text-gray-300">{i18n.t('orders.leaveReported')}</p>}
                                            {isBooking && presenceErrorOrderId === bill.order_id && <p role="alert" className="w-full text-right text-sm text-red-700 dark:text-red-300">{presenceMessage}</p>}
                                            {isBooking && bill.is_paid && ['waiting_approval', 'scheduled'].includes(booking?.booking_status) && !booking?.preparation_started_at && !bill.stock_deducted_at && !bill.refund_request && (
                                                <div className="ml-auto flex flex-wrap justify-end gap-2">
                                                    <button type="button" onClick={() => { setCancelRequestBill(bill); setCancelRequestFields({ request_reason: '', bank_account_number: '', bank_name: '', account_holder_name: '' }); }} className="min-h-11 rounded border border-red-700 px-4 text-sm font-semibold text-red-700">{i18n.t('orders.cancelBooking')}</button>
                                                </div>
                                            )}
                                        </div>
                                    </Card>
                                );
                            })}
                        </div>
                    )}
                </div>
            </div>

            {/* Modal chi tiết hóa đơn - dùng chung component Modal (đã có sẵn chống đóng nhầm khi kéo chuột) */}
            {detailBill && (
                <Modal
                    isOpen={true}
                    title={`${i18n.t("Chi tiết đơn hàng", { ns: 'legacy', keySeparator: false })} ${detailBill.bill_id || detailBill.order_id}`}
                    onClose={() => setDetailBill(null)}
                    showHeaderClose
                    className="max-w-3xl"
                >
                    {detailBill.order_type === 'booking_table' && detailBill.booking_table && (
                        <div className="bg-gray-50 rounded p-3 mb-4 text-sm space-y-1">
                            <div className="font-bold text-gray-800 mb-2 border-b pb-1">{i18n.t("Đặt bàn", { ns: 'legacy', keySeparator: false })}</div>
                            <div><span className="text-gray-600">{i18n.t("Bàn:", { ns: 'legacy', keySeparator: false })}</span> <span className="font-semibold">{detailBill.booking_table.table_numbers?.join(', ') || '—'}</span></div>
                            <div><span className="text-gray-600">{i18n.t('common.dateLabel')}</span> <span className="font-semibold">{formatDateOnly(detailBill.booking_table.booking_date)}</span></div>
                            {detailBill.guest_count && <div><span className="text-gray-600">{i18n.t('seating.guests')}:</span> <span className="font-semibold">{detailBill.guest_count} · {i18n.t(detailBill.seating_together ? 'seating.together' : 'seating.split')}</span></div>}
                            <div><span className="text-gray-600">{i18n.t("Giờ:", { ns: 'legacy', keySeparator: false })}</span> <span className="font-semibold">{formatTime(detailBill.booking_table.start_time)} - {formatTime(detailBill.booking_table.end_time)}</span></div>
                        </div>
                    )}
                    {detailBill.delivery && (detailBill.order_type === 'delivery' || detailBill.booking_delivery_transfer) && (
                        <div className="bg-gray-50 rounded p-3 mb-4 text-sm space-y-1">
                            <div className="font-bold text-gray-800 mb-2 border-b pb-1">{i18n.t("Đặt ship", { ns: 'legacy', keySeparator: false })}</div>
                            <div><span className="text-gray-600">{i18n.t("Địa chỉ giao:", { ns: 'legacy', keySeparator: false })}</span> <span className="font-semibold">{detailBill.delivery.address || '—'}</span></div>
                            <div>{i18n.t('Trạng thái giao hàng', { ns: 'legacy', keySeparator: false })}: {orderStatusLabel('delivery', detailBill.delivery.delivery_status)}</div>
                            {detailBill.delivery.delivery_status === 'awaiting_customer' && <button type="button" disabled={deliveryReceiptBusy} onClick={() => confirmDeliveryReceived(detailBill.delivery.delivery_id, detailBill.order_id)} className="mt-2 min-h-11 rounded bg-green-700 px-4 py-2 font-semibold text-white hover:bg-green-800 disabled:opacity-50">{i18n.t('orders.confirmDeliveryReceived')}</button>}
                        </div>
                    )}

                    {detailBill.booking_delivery_transfer && detailBill.delivery && (
                        <div className="rounded border border-indigo-200 bg-indigo-50 p-3 mb-4 text-sm text-gray-800 dark:border-indigo-700 dark:bg-indigo-950 dark:text-indigo-100">
                            <div className="font-bold mb-1">{i18n.t('Yêu cầu chuyển sang giao hàng', { ns: 'legacy', keySeparator: false })}</div>
                            <p>{i18n.t('Trạng thái', { ns: 'legacy', keySeparator: false })}: {i18n.t(`bookingTransfer.${detailBill.booking_delivery_transfer.status}`, { defaultValue: detailBill.booking_delivery_transfer.status })}</p>
                            <p>{i18n.t('Địa chỉ giao:', { ns: 'legacy', keySeparator: false })} {detailBill.booking_delivery_transfer.address}</p>
                            <p>{i18n.t('orders.transferReason')}: {detailBill.booking_delivery_transfer.request_reason || '—'}</p>
                            <p>{i18n.t('orders.estimatedDeliveryStart')}: {formatDateTime(detailBill.booking_delivery_transfer.estimated_delivery_start_at)}</p>
                            <p>{i18n.t('orders.estimatedDeliveryArrival')}: {formatDateTime(detailBill.booking_delivery_transfer.estimated_arrival_at)}</p>
                            {detailBill.delivery && <p>{i18n.t('Trạng thái giao hàng', { ns: 'legacy', keySeparator: false })}: {orderStatusLabel('delivery', detailBill.delivery.delivery_status)}</p>}
                            {detailBill.booking_delivery_transfer.decision_reason && <p>{detailBill.booking_delivery_transfer.decision_reason}</p>}
                        </div>
                    )}

                    {detailBill.order_type === 'booking_table' && detailBill.is_paid && ['waiting_approval', 'scheduled'].includes(detailBill.booking_table?.booking_status) && !detailBill.booking_table?.preparation_started_at && !detailBill.stock_deducted_at && !detailBill.refund_request && (
                        <section className="mb-4 flex justify-end">
                            <button type="button" onClick={() => { setCancelRequestBill(detailBill); setCancelRequestFields({ request_reason: '', bank_account_number: '', bank_name: '', account_holder_name: '' }); }} className="min-h-11 rounded border border-red-700 px-4 font-semibold text-red-700">{i18n.t('orders.cancelBooking')}</button>
                        </section>
                    )}

                    {cancelRequestBill && <div className="fixed inset-0 z-[70] flex items-center justify-center bg-black/50 p-3">
                        <section role="dialog" aria-modal="true" className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-xl bg-white p-5 dark:bg-gray-900">
                            <h3 className="text-lg font-bold">{i18n.t('orders.cancelBooking')}</h3>
                            {['bank_account_number', 'bank_name', 'account_holder_name', 'request_reason'].map((field) => <label key={field} className="mt-3 block text-sm font-semibold">{i18n.t(`refunds.${field === 'request_reason' ? 'reason' : field}`)}
                                {field === 'request_reason' ? <textarea required minLength={3} maxLength={500} rows={3} value={cancelRequestFields[field]} onChange={event => setCancelRequestFields(current => ({ ...current, [field]: event.target.value }))} className="mt-1 w-full rounded border bg-white p-3 dark:border-gray-700 dark:bg-gray-800" /> : <input required maxLength={field === 'bank_account_number' ? 40 : 120} value={cancelRequestFields[field]} onChange={event => setCancelRequestFields(current => ({ ...current, [field]: event.target.value }))} className="mt-1 min-h-11 w-full rounded border bg-white px-3 dark:border-gray-700 dark:bg-gray-800" />}
                            </label>)}
                            <div className="mt-4 flex justify-end gap-2"><button type="button" onClick={() => setCancelRequestBill(null)} className="min-h-11 rounded border px-4">{i18n.t('common.close')}</button><button type="button" disabled={cancelBusy || cancelRequestFields.bank_account_number.trim().length < 5 || cancelRequestFields.bank_name.trim().length < 2 || cancelRequestFields.account_holder_name.trim().length < 2 || cancelRequestFields.request_reason.trim().length < 3} onClick={requestCancel} className="min-h-11 rounded bg-red-700 px-4 text-white disabled:opacity-50">{i18n.t('orders.submitCancel')}</button></div>
                        </section>
                    </div>}

                    <table className="w-full text-sm bg-white border border-gray-300 border-t-4 border-t-red-600">
                        <thead>
                            <tr>
                                <th className="text-left py-2 px-3 font-semibold text-gray-700 border border-gray-300">{i18n.t("Món", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="text-center py-2 px-3 font-semibold text-gray-700 border border-gray-300">SL</th>
                                <th className="text-right py-2 px-3 font-semibold text-gray-700 border border-gray-300">{i18n.t("Thành tiền", { ns: 'legacy', keySeparator: false })}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {(detailBill.items || []).map((item, i) => (
                                <tr key={i}>
                                    <td className="py-2 px-3 border border-gray-300">
                                        <div>{translateDishName(item.dish || item)}</div>
                                        {item.has_price_options && item.price_tier && (
                                            <div className="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                                {i18n.t('pricing.selectedPortion', { portion: i18n.t(`pricing.portion${item.price_tier === 'low' ? 'Low' : item.price_tier === 'high' ? 'High' : 'Standard'}`) })}
                                            </div>
                                        )}
                                    </td>
                                    <td className="py-2 px-3 text-center border border-gray-300">{item.quantity}</td>
                                    <td className="py-2 px-3 text-right font-bold text-red-600 border border-gray-300">
                                        {formatCurrency(Number(item.unit_price) * item.quantity)}</td>
                                </tr>
                            ))}
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colSpan={2} className="py-2 px-3 font-bold border border-gray-300"><I18nText translationKey="orders.total" /></td>
                                <td className="py-2 px-3 text-right font-bold text-red-600 border border-gray-300">
                                    {formatCurrency(detailBill.subtotal_price || detailBill.total_price || 0)}</td>
                            </tr>
                            {detailBill.sale_off_percentage != null && (
                                <tr>
                                    <td colSpan={2} className="py-2 px-3 font-bold border border-gray-300 text-orange-500">{i18n.t("Giảm giá sự kiện:", { ns: 'legacy', keySeparator: false })}</td>
                                    <td className="py-2 px-3 text-right font-bold text-orange-500 border border-gray-300">
                                        {Number(detailBill.sale_off_percentage)}%
                                    </td>
                                </tr>
                            )}
                            {detailBill.payment_method === 'vnpay' && detailBill.sale_off_percentage == null && (Number(detailBill.subtotal_price || 0) > Number(detailBill.total_price)) && (
                                <tr>
                                    <td colSpan={2} className="py-2 px-3 font-bold border border-gray-300 text-orange-500">{i18n.t("Giảm giá VNPay:", { ns: 'legacy', keySeparator: false })}</td>
                                    <td className="py-2 px-3 text-right font-bold text-orange-500 border border-gray-300">
                                        -{formatCurrency((detailBill.subtotal_price || 0) - (detailBill.total_price || 0))}</td>
                                </tr>
                            )}
                            <tr>
                                <td colSpan={2} className="py-2 px-3 font-bold border border-gray-300 text-red-600">
                                    {detailBill.payment_method === 'vnpay' ? i18n.t("Số tiền đã trả:", { ns: 'legacy', keySeparator: false }) : i18n.t("Số tiền cần trả:", { ns: 'legacy', keySeparator: false })}
                                </td>
                                <td className="py-2 px-3 text-right font-bold text-red-600 border border-gray-300">
                                        {formatCurrency(detailBill.total_price || 0)}</td>
                            </tr>
                            {detailBill.refund_request && <tr>
                                <td colSpan={2} className="py-2 px-3 font-semibold border border-gray-300 text-amber-800">{i18n.t('orders.refundState')}: {i18n.t(`refunds.statuses.${detailBill.refund_request.status}`, { defaultValue: detailBill.refund_request.status })}</td>
                                <td className="py-2 px-3 text-right font-semibold border border-gray-300 text-amber-800">{i18n.t('orders.refundAmount')}: {formatCurrency(detailBill.refund_request.amount)}</td>
                            </tr>}
                        </tfoot>
                    </table>
                </Modal>
            )}

            <Modal
                isOpen={!!errorMessage}
                title={i18n.t("Thông báo", { ns: 'legacy', keySeparator: false })}
                onClose={() => setErrorMessage(null)}
                cancelText="Đóng"
            >
                <p className="text-gray-700">{errorMessage}</p>
            </Modal>
        </div>
    );
};

export default OrdersPage;
