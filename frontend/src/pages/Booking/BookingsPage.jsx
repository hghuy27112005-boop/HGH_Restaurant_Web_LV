import { refundPaymentStatus } from '../../utils/refundPaymentStatus';
import SeatingSelection from '../../components/SeatingSelection';
import { SeatingSummary, defaultSeatingPreferences } from '../../components/SeatingPicker';
import { selectionDetails } from '../../utils/seating';
import { useRestaurantGallery } from '../../components/RestaurantGallery';
import { formatCurrency } from '../../utils/formatCurrency.js';
import React, { useState, useEffect, useRef } from 'react';
import { bookingService, billService, vnpayService, extractListData, userAPI, orderService, serverTimeAPI, promotionAPI, seatingAPI, refundAPI, bookingDeliveryTransferAPI, shippingAPI } from '../../services/api';
import { Loading, ErrorMessage, Card, Badge, EmptyState, Modal } from '../../components/Shared';
import { useAuthContext } from '../../context/AuthContext';
import IngredientLimitModal from '../../components/IngredientLimitModal';
import { translateIngredients } from '../Menu/DishDetailPage';
import { getCartKey, getSessionKey, hydrateLegacyCartNames } from '../../utils/cartStorage';
import { earliestBookingArrivalForDate, preparationMinutesForPortions } from '../../utils/orderSchedule';
import EditBookingModal from './EditBookingModal';
import { getModifySuccessMessage } from '../../i18nMessageFormatters';
import { translateDishName } from '../../dishTranslations';
import i18n from '../../i18n';


const MAX_ITEM_QUANTITY = 50; // giới hạn số lượng mỗi dòng trong giỏ

// Trạng thái đơn đặt bàn (khớp enum booking_status ở backend)
const BOOKING_STATUS_INFO = {
    waiting_info: { get label() { return i18n.t("⏳ Chờ thanh toán", { ns: 'legacy', keySeparator: false }); }, variant: 'warning' },
    waiting_approval: { get label() { return i18n.t('orders.status.booking.waiting_approval'); }, variant: 'warning' },
    scheduled: { get label() { return i18n.t('orders.status.booking.scheduled'); }, variant: 'info' },
    preparing: { get label() { return i18n.t("🍳 Đang chuẩn bị", { ns: 'legacy', keySeparator: false }); }, variant: 'info' },
    prepared: { get label() { return i18n.t('orders.status.booking.prepared'); }, variant: 'success' },
    completed: { get label() { return i18n.t("✓ Đã hoàn thành", { ns: 'legacy', keySeparator: false }); }, variant: 'success' },
    diner_arrived: { get label() { return i18n.t('orders.status.booking.diner_arrived'); }, variant: 'success' },
    dining: { get label() { return i18n.t('orders.status.booking.dining'); }, variant: 'success' },
    no_show: { get label() { return i18n.t("Khách bỏ đơn", { ns: 'legacy', keySeparator: false }); }, variant: 'danger' },
    compensated: { get label() { return i18n.t('orders.status.booking.compensated'); }, variant: 'danger' },
    transfer_requested: { get label() { return i18n.t('orders.status.booking.transfer_requested'); }, variant: 'warning' },
    cancellation_pending: { get label() { return i18n.t('orders.status.booking.cancellation_pending'); }, variant: 'warning' },
    rejected: { get label() { return i18n.t('orders.status.booking.rejected'); }, variant: 'danger' },
    cancelled: { get label() { return i18n.t("✕ Đã hủy", { ns: 'legacy', keySeparator: false }); }, variant: 'danger' },
};

const BOOKING_STATUS_FILTERS = [
    { id: 'all', get label() { return i18n.t("Tất cả", { ns: 'legacy', keySeparator: false }); } },
    // Không có nút "Chờ thanh toán": đơn chưa thanh toán chưa có Bill nên không hiện ở danh sách của khách.
    { id: 'waiting_approval', get label() { return i18n.t('orders.status.booking.waiting_approval'); } },
    { id: 'scheduled', get label() { return i18n.t('orders.status.booking.scheduled'); } },
    { id: 'preparing', get label() { return i18n.t('orders.status.booking.preparing'); } },
    { id: 'prepared', get label() { return i18n.t('orders.status.booking.prepared'); } },
    { id: 'diner_arrived', get label() { return i18n.t('orders.status.booking.diner_arrived'); } },
    { id: 'dining', get label() { return i18n.t('orders.status.booking.dining'); } },
    { id: 'no_show', get label() { return i18n.t('orders.status.booking.no_show'); } },
    { id: 'compensated', get label() { return i18n.t('orders.status.booking.compensated'); } },
    { id: 'transfer_requested', get label() { return i18n.t('orders.status.booking.transfer_requested'); } },
    { id: 'completed', get label() { return i18n.t('orders.status.booking.completed'); } },
    { id: 'rejected', get label() { return i18n.t('orders.status.booking.rejected'); } },
    { id: 'cancelled', get label() { return i18n.t('orders.status.booking.cancelled'); } },
    { id: 'cancellation_pending', get label() { return i18n.t('orders.status.booking.cancellation_pending'); } },
];

const bookingDisplayStatus = (booking) => booking?.booking_status === 'guest_left' ? 'diner_arrived' : booking?.booking_status;

const getTodayDateKey = () => {
    const today = new Date();
    return `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
};

const BookingsPage = () => {
    const restaurantGallery = useRestaurantGallery();
    const [bookings, setBookings] = useState([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);

    // Cart states
    const [bookingCart, setBookingCart] = useState([]);

    const [wizardStep, setWizardStep] = useState(1);

    // Checkout uses VNPay only.
    const [payingWith, setPayingWith] = useState(null);
    const [createdOrderId, setCreatedOrderId] = useState(null);
    const [createdBillId, setCreatedBillId] = useState(null);
    const [isBookingConfirmModalOpen, setBookingConfirmModalOpen] = useState(false);
    const [bookingConfirmModalStep, setBookingConfirmModalStep] = useState(1);
    const [bookingConfirming, setBookingConfirming] = useState(false);
    const [bookingConfirmError, setBookingConfirmError] = useState(null);

    const { user, fetchUser } = useAuthContext();
    const [ingredientError, setIngredientError] = useState(null);
    const [stockError, setStockError] = useState(null);
    const [searchBillId, setSearchBillId] = useState('');
    const [arrivalDateFilter, setArrivalDateFilter] = useState(getTodayDateKey);
    const [filter, setFilter] = useState('all');
    const [cancelModalOpen, setCancelModalOpen] = useState(false);
    const [cancelingBill, setCancelingBill] = useState(null);
    const [cancelErrorMessage, setCancelErrorMessage] = useState(null);
    const [refundRequestReason, setRefundRequestReason] = useState('');
    const [refundBankAccount, setRefundBankAccount] = useState('');
    const [refundBankName, setRefundBankName] = useState('');
    const [refundAccountHolder, setRefundAccountHolder] = useState('');
    const [cancelAttemptsLeft, setCancelAttemptsLeft] = useState(0); // số lượt hủy còn lại lúc mở modal xác nhận
    const [checkingCancel, setCheckingCancel] = useState(false); // đang hỏi server số lượt, khóa nút tránh bấm đúp

    // Chỉnh sửa đơn đặt bàn đã thanh toán
    const [editModalOpen, setEditModalOpen] = useState(false);
    const [editingBill, setEditingBill] = useState(null);
    const [modifyAttemptsLeft, setModifyAttemptsLeft] = useState(0); // số lượt sửa còn lại lúc mở modal
    const [checkingModify, setCheckingModify] = useState(false); // đang hỏi server số lượt, khóa nút tránh bấm đúp
    const [modifyErrorMessage, setModifyErrorMessage] = useState(null);
    const [modifySuccessMessage, setModifySuccessMessage] = useState(null);
    const [transferRequestBill, setTransferRequestBill] = useState(null);
    const [transferAddress, setTransferAddress] = useState('');
    const [transferReason, setTransferReason] = useState('');
    const [transferBusy, setTransferBusy] = useState(false);
    const [transferLocationBusy, setTransferLocationBusy] = useState(false);
    const [transferLocationMessage, setTransferLocationMessage] = useState('');
    const [transferPreview, setTransferPreview] = useState(null);
    const [transferPreviewAddress, setTransferPreviewAddress] = useState('');
    const [transferPreviewBusy, setTransferPreviewBusy] = useState(false);
    const [transferPreviewMessage, setTransferPreviewMessage] = useState('');
    const transferPreviewTimerRef = useRef(null);
    const transferPreviewRequestRef = useRef(0);
    const [presenceBusyOrderId, setPresenceBusyOrderId] = useState(null);
    const [presenceError, setPresenceError] = useState({ orderId: null, message: '' });

    // Thông báo / xác nhận dạng modal (thay cho alert / window.confirm)
    const [alertMessage, setAlertMessage] = useState('');
    const [confirmState, setConfirmState] = useState(null); // { message, onConfirm } | null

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

    // Sale-off event states
    const [saleOffEvent, setSaleOffEvent] = useState(null); // null = không có sự kiện đang diễn ra
    const [useSaleOff, setUseSaleOff] = useState(true); // mặc định bật khi có sự kiện

    // Booking Form State
    const [bookingDate, setBookingDate] = useState('');
    const [startH, setStartH] = useState('07');
    const [startM, setStartM] = useState('00');
    const [endH, setEndH] = useState('');
    const [endM, setEndM] = useState('');

    const [seatingPreferences, setSeatingPreferences] = useState(defaultSeatingPreferences);
    const [selectedTables, setSelectedTables] = useState([]);


    // Giờ server thật (offset giữa giờ server và giờ máy khách, tính 1 lần khi tải trang)
    const [serverOffsetMs, setServerOffsetMs] = useState(0);
    const getServerNow = () => new Date(Date.now() + serverOffsetMs);

    // Lưu trạng thái đã xác nhận vào sessionStorage (bao gồm cart + info)
    const saveCheckoutSession = (stage, formData) => {
        const fullData = {
            stage,
            bookingCart: bookingCart, // Lưu cart vào session
            ...formData,
        };
        sessionStorage.setItem(getSessionKey('booking'), JSON.stringify(fullData));
    };

    // Xóa session khi hoàn tất / hủy
    const clearCheckoutSession = () => {
        sessionStorage.removeItem(getSessionKey('booking'));
    };

    useEffect(() => {
        fetchBookings();
        const cart = JSON.parse(localStorage.getItem(getCartKey('booking'))) || [];
        let cartToRestore = cart;

        // Khôi phục session nếu đã xác nhận thông tin trước đó
        const savedSession = sessionStorage.getItem(getSessionKey('booking'));
        if (savedSession) {
            try {
                const session = JSON.parse(savedSession);
                if (session.stage === 'payment') {
                    setWizardStep(3);
                    if (session.bookingDate) setBookingDate(session.bookingDate);
                    if (session.startH) setStartH(session.startH);
                    if (session.startM) setStartM(session.startM);
                    if (session.endH) setEndH(session.endH);
                    if (session.endM) setEndM(session.endM);
                    if (session.seatingPreferences) setSeatingPreferences(session.seatingPreferences);
                    if (session.selectedTables) setSelectedTables(session.selectedTables);
                    if (session.orderId) setCreatedOrderId(session.orderId);
                    // 🔑 Restore cart từ session (trong case quay lại từ VNPay)
                    if (session.bookingCart && session.bookingCart.length > 0) {
                        cartToRestore = session.bookingCart;
                    }
                    // Quay lại từ VNPay (hoặc tải lại trang) khi đã có đơn chờ thanh toán:
                    // giữ đơn và mở lại modal chọn phương thức thanh toán, giống trang Giao hàng.
                    if (session.orderId) {
                        setBookingConfirmModalStep(2);
                        setBookingConfirmModalOpen(true);
                    }
                }
            } catch (e) {
                sessionStorage.removeItem(getSessionKey('booking'));
            }
        } else {
            // Set default date to today only nếu không có session
            const now = new Date();
            const today = new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().split('T')[0];
            setBookingDate(today);
        }
        hydrateLegacyCartNames(cartToRestore).then((hydratedCart) => {
            setBookingCart(hydratedCart);
            localStorage.setItem(getCartKey('booking'), JSON.stringify(hydratedCart));
        });
    }, []);

    useEffect(() => {
        if (!error) return;
        const timer = setTimeout(() => setError(null), 4000);
        return () => clearTimeout(timer);
    }, [error]);

    // Khi bấm Back từ VNPay, trình duyệt có thể khôi phục nguyên trang từ bfcache
    // (state cũ, không chạy lại mount) -> payingWith vẫn kẹt 'vnpay'. Reset để dùng lại được.
    useEffect(() => {
        const handlePageShow = (event) => {
            if (event.persisted) {
                setPayingWith(null);
            }
        };
        window.addEventListener('pageshow', handlePageShow);
        return () => window.removeEventListener('pageshow', handlePageShow);
    }, []);

    // Kiểm tra có sự kiện giảm giá nào đang diễn ra không — chỉ gọi khi vào tới
    // bước chọn phương thức thanh toán (bookingConfirmModalStep === 2), không cần gọi sớm hơn.
    useEffect(() => {
        if (isBookingConfirmModalOpen && bookingConfirmModalStep === 2) {
            setUseSaleOff(true); // mặc định bật lại mỗi lần vào bước thanh toán
            (async () => {
                try {
                    const res = await promotionAPI.getActive();
                    const list = extractListData(res);
                    setSaleOffEvent(list.length > 0 ? list[0] : null);
                } catch (err) {
                    console.warn('Không thể kiểm tra sự kiện giảm giá:', err);
                    setSaleOffEvent(null);
                }
            })();
        }
    }, [isBookingConfirmModalOpen, bookingConfirmModalStep]);

    // Số tiền thực tế sẽ dùng để thanh toán, có tính giảm giá sự kiện nếu đang bật
    const getEffectiveTotal = () => {
        if (saleOffEvent && useSaleOff) {
            const pct = Number(saleOffEvent.sale_off_percentage);
            return Math.round(cartTotal * (1 - pct / 100));
        }
        return cartTotal;
    };

    useEffect(() => {
        const fetchServerTime = async () => {
            try {
                const res = await serverTimeAPI.get();
                const serverNowMs = new Date(res.data.now).getTime();
                setServerOffsetMs(serverNowMs - Date.now());
            } catch (err) {
                console.warn('Không thể lấy giờ server, tạm dùng giờ máy khách:', err);
            }
        };
        fetchServerTime();
    }, []);


    const cartTotal = bookingCart.reduce((sum, item) => sum + (item.price * item.quantity), 0);
    const bookingPortionCount = bookingCart.reduce((sum, item) => sum + (Number(item.quantity) || 0), 0);
    const bookingPrepMinutes = preparationMinutesForPortions(bookingPortionCount);
    const earliestBookingStart = earliestBookingArrivalForDate(getServerNow(), bookingDate || getDateKey(getServerNow()), bookingPrepMinutes);
    const earliestBookingLabel = earliestBookingStart.toLocaleString(i18n.resolvedLanguage === 'en' ? 'en-US' : 'vi-VN', {
        dateStyle: 'short', timeStyle: 'short',
    });

    const renderCartItemName = (item) => {
        const dishName = item.name || item.dish_name || 'N/A';

        return (
            <>
                <div>{translateDishName(item.dish_name_en ? { dish_name: dishName, dish_name_en: item.dish_name_en } : dishName)}</div>
                {item.has_price_options && item.price_tier && (
                    <div className="mt-1 text-xs text-gray-500 dark:text-gray-300">{i18n.t('pricing.selectedPortion', { portion: i18n.t(`pricing.portion${item.price_tier === 'low' ? 'Low' : item.price_tier === 'high' ? 'High' : 'Standard'}`) })}</div>
                )}
            </>
        );
    };

    // Ngày nhỏ nhất/lớn nhất được phép chọn (theo giờ server, khớp giới hạn backend 60 ngày)
    const toLocalDateStr = (d) => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().split('T')[0];
    const minBookingDateStr = toLocalDateStr(getServerNow());
    const maxBookingDateStr = toLocalDateStr(new Date(getServerNow().getTime() + 60 * 24 * 60 * 60 * 1000));
    const selectedBookingStart = bookingDate && /^\d{1,2}$/.test(startH) && /^\d{1,2}$/.test(startM)
        ? new Date(`${bookingDate}T${String(Number(startH)).padStart(2, '0')}:${String(Number(startM)).padStart(2, '0')}:00`)
        : null;
    const bookingStartTooEarly = selectedBookingStart && selectedBookingStart < earliestBookingStart;
    const lockBookingCartQuantities = wizardStep !== 1 || !!createdOrderId;

    const handleNextStep = async () => {
        if (bookingCart.length === 0) {
            setAlertMessage(i18n.t("Vui lòng thêm ít nhất một món vào giỏ để tiếp tục đặt bàn.", { ns: 'legacy', keySeparator: false }));
            return;
        }
        if (wizardStep === 1) {
            if (!bookingDate || !startH || !startM || !endH || !endM) {
                setAlertMessage(i18n.t("Vui lòng chọn ngày và nhập đầy đủ giờ đến, giờ về.", { ns: 'legacy', keySeparator: false }));
                return;
            }

            // Kiểm tra ngày đặt: không được ở quá khứ, không vượt quá 60 ngày tới (khớp giới hạn backend)
            if (bookingDate < minBookingDateStr) {
                setAlertMessage(i18n.t("Không thể đặt bàn cho ngày trong quá khứ.", { ns: 'legacy', keySeparator: false }));
                return;
            }
            if (bookingDate > maxBookingDateStr) {
                setAlertMessage(i18n.t("Bạn chỉ có thể đặt bàn trong vòng 60 ngày tới.", { ns: 'legacy', keySeparator: false }));
                return;
            }

            const hrRegex = /^([0-1]?[0-9]|2[0-3])$/;
            const minRegex = /^[0-5]?[0-9]$/;
            if (!hrRegex.test(startH) || !minRegex.test(startM) || !hrRegex.test(endH) || !minRegex.test(endM)) {
                setAlertMessage(i18n.t("Định dạng giờ không hợp lệ.", { ns: 'legacy', keySeparator: false }));
                return;
            }

            const sH = parseInt(startH);
            const sM = parseInt(startM);
            const eH = parseInt(endH);
            const eM = parseInt(endM);

            const startMinutes = sH * 60 + sM;
            const endMinutes = eH * 60 + eM;

            if (startMinutes < 7 * 60) {
                setAlertMessage(i18n.t("Giờ mở cửa là từ 07:00 sáng. Vui lòng chọn giờ khác.", { ns: 'legacy', keySeparator: false }));
                return;
            }
            if (endMinutes > 22 * 60) {
                setAlertMessage(i18n.t("Giờ đóng cửa là 22:00. Vui lòng nhập giờ về không quá 22:00.", { ns: 'legacy', keySeparator: false }));
                return;
            }
            if (endMinutes <= startMinutes) {
                setAlertMessage(i18n.t("Giờ về phải sau giờ đến.", { ns: 'legacy', keySeparator: false }));
                return;
            }
            if (endMinutes - startMinutes > 90) {
                setAlertMessage(i18n.t("Chỉ được đặt bàn tối đa 90 phút. Vui lòng chỉnh lại thời gian.", { ns: 'legacy', keySeparator: false }));
                return;
            }

            // Món đặt trước cần đủ thời gian chuẩn bị dự tính theo tổng số phần.
            const bookingDateTime = new Date(`${bookingDate}T${String(sH).padStart(2, '0')}:${String(sM).padStart(2, '0')}:00`);
            const minAllowedDateTime = earliestBookingStart;
            if (bookingDateTime < minAllowedDateTime) {
                setAlertMessage(i18n.t("Món đặt trước cần đủ thời gian chuẩn bị. Giờ đến sớm nhất có thể chọn:", { ns: 'legacy', keySeparator: false }) + ` ${earliestBookingLabel}`);
                return;
            }

            setWizardStep(2);
        } else if (wizardStep === 2) {
            const details = selectionDetails(selectedTables, restaurantGallery.data.tables, seatingPreferences.guest_count, seatingPreferences.together, seatingPreferences.floor_mode === 'required' ? seatingPreferences.floor : null);
            if (!details.valid) { setAlertMessage(i18n.t(details.redundant ? 'seating.redundantError' : 'seating.invalid')); return; }
            try {
                const { data } = await seatingAPI.review({ ...seatingPreferences, tables: selectedTables, date: bookingDate, portion_count: bookingPortionCount,
                    start_time: `${String(startH).padStart(2, '0')}:${String(startM).padStart(2, '0')}`,
                    end_time: `${String(endH).padStart(2, '0')}:${String(endM).padStart(2, '0')}`, order_id: createdOrderId });
                if (selectedTables.some((number) => data.occupied_tables.includes(number))) {
                    setSelectedTables(selectedTables.filter((number) => !data.occupied_tables.includes(number)));
                    setAlertMessage(i18n.t('seating.occupied')); return;
                }
                if (!data.allowed) { setAlertMessage(i18n.t(`seating.reviewReason_${data.reason}`)); return; }
                setWizardStep(3);
            } catch { setAlertMessage(i18n.t('seating.error')); }
        } else if (wizardStep === 3) {
            const details = selectionDetails(selectedTables, restaurantGallery.data.tables, seatingPreferences.guest_count, seatingPreferences.together, seatingPreferences.floor_mode === 'required' ? seatingPreferences.floor : null);
            if (!details.valid) { setWizardStep(2); setAlertMessage(i18n.t(details.redundant ? 'seating.redundantError' : 'seating.invalid')); return; }
            // Before opening confirmation modal, check overlap one more time
            try {
                await bookingService.checkOverlap({
                    date: bookingDate,
                    start_time: `${String(startH).padStart(2, '0')}:${String(startM).padStart(2, '0')}`,
                    end_time: `${String(endH).padStart(2, '0')}:${String(endM).padStart(2, '0')}`,
                    tables: selectedTables
                });
            } catch (conflictErr) {
                setAlertMessage(conflictErr.response?.data?.message || 'Bàn bạn chọn đã bị chiếm dụng. Vui lòng đặt lại.');
                return;
            }

            setBookingConfirmModalOpen(true);
            setBookingConfirmModalStep(1);
            setBookingConfirmError(null);
        }
    };

    const handlePrevStep = () => {
        if (wizardStep > 1) {
            setWizardStep(wizardStep - 1);
        }
    };

    const handleConfirmBookingModal = async () => {
        if (bookingCart.length === 0) {
            setBookingConfirmError(i18n.t("Vui lòng thêm ít nhất một món vào giỏ để tiếp tục đặt bàn.", { ns: 'legacy', keySeparator: false }));
            return;
        }
        setBookingConfirming(true);
        setBookingConfirmError(null);

        try {
            // Kiểm tra overlap một lần nữa ngay trước khi tạo bill để tránh race-condition
            try {
                await bookingService.checkOverlap({
                    date: bookingDate,
                    start_time: `${String(startH).padStart(2, '0')}:${String(startM).padStart(2, '0')}`,
                    end_time: `${String(endH).padStart(2, '0')}:${String(endM).padStart(2, '0')}`,
                    tables: selectedTables
                });
            } catch (conflictErr) {
                setBookingConfirmError(conflictErr.response?.data?.message || 'Bàn bạn chọn đã bị chiếm dụng. Vui lòng đặt lại.');
                setBookingConfirming(false);
                return;
            }

            const orderData = {
                order_type: 'booking_table',
                booking_table: {
                    tables: selectedTables,
                    guest_count: Number(seatingPreferences.guest_count),
                    together: seatingPreferences.together,
                    required_floor: seatingPreferences.floor_mode === 'required' ? seatingPreferences.floor : null,
                    start_date: bookingDate,
                    start_time: `${String(startH).padStart(2, '0')}:${String(startM).padStart(2, '0')}`,
                    end_time: `${String(endH).padStart(2, '0')}:${String(endM).padStart(2, '0')}`
                },
                items: bookingCart.map(item => ({
                    dish_id: item.dish_id,
                    quantity: item.quantity,
                    price_tier: item.price_tier ?? 'standard',
                })),
            };

            // Gọi DUY NHẤT billService.storeBill — tạo Order + BookingTable + Bill trong 1 transaction
            const billRes = await billService.storeBill(orderData);
            const { bill_id, order_id } = billRes.data.data;

            setCreatedOrderId(order_id);
            setCreatedBillId(bill_id);

            saveCheckoutSession('payment', {
                bookingDate,
                startH,
                startM,
                endH,
                endM,
                seatingPreferences,
                selectedTables,
                orderId: order_id,
            });

            setBookingConfirmModalStep(2);
        } catch (err) {
            const data = err.response?.data;
            if (err.response?.status === 422 && data?.over_limit) {
                // Lỗi nguyên liệu: đóng modal xác nhận, hiện modal chi tiết.
                // Đơn chưa được tạo (backend chặn trước khi tạo) nên không cần dọn gì.
                handleCloseBookingConfirmModal();
                setIngredientError({
                    overLimit: data.over_limit || [],
                });
                return;
            }

            setBookingConfirmError(err.response?.status >= 500 || !err.response
                ? i18n.t('seating.checkoutRetry') : data?.message || i18n.t('seating.checkoutRetry'));
        } finally {
            setBookingConfirming(false);
        }
    };

    const handleCloseBookingConfirmModal = () => {
        setBookingConfirmModalOpen(false);
        setBookingConfirmModalStep(1);
        setBookingConfirmError(null);
        setBookingConfirming(false);
        setPayingWith(null);
    };


    // Đóng modal sau khi Bill đã được tạo (bước 2) = coi như hủy thanh toán.
    // Xóa Order sẽ cascade xóa Bill + BookingTable liên quan (FK onDelete cascade),
    // nên chỉ cần gọi 1 lệnh xóa duy nhất.
    const handleClosePaymentModal = async () => {
        setBookingConfirmModalOpen(false);
        setBookingConfirmModalStep(1);
        setBookingConfirmError(null);
        setBookingConfirming(false);
        setPayingWith(null);

        if (createdOrderId) {
            try {
                await orderService.deleteOrder(createdOrderId);
            } catch (err) {
                console.warn('Không thể xóa đơn khi huỷ thanh toán:', err);
            }
        }

        clearCheckoutSession();
        setWizardStep(1);
        setCreatedOrderId(null);
        setCreatedBillId(null);
        setSelectedTables([]);
        setSeatingPreferences(defaultSeatingPreferences);
    };

    // Bấm ra ngoài modal không còn tác dụng gì cả — chỉ có thể thoát bằng các nút bên trong modal.
    const handleBackdropClick = () => { };

    const handleVnpayPayment = async () => {
        if (payingWith) return;
        if (!createdOrderId) {
            setBookingConfirmError(i18n.t("Không tìm thấy đơn hàng để thanh toán. Vui lòng thử lại.", { ns: 'legacy', keySeparator: false }));
            return;
        }

        setPayingWith('vnpay');
        try {
            const vnpayRes = await vnpayService.createPaymentUrl({
                order_id: createdOrderId,
                amount: getEffectiveTotal(),
                order_type: 'booking_table',
                use_sale_off: !!(saleOffEvent && useSaleOff),
            });
            window.location.href = vnpayRes.data.payment_url;
        } catch (err) {
            const data = err.response?.data;
            if (err.response?.status === 422 && data?.stock_status) {
                setStockError(data);
            } else {
                setBookingConfirmError(data?.message || 'Lỗi khởi tạo VNPay.');
            }
            setPayingWith(null);
        }
    };

    // Giảm số lượng món trong giỏ. Nếu giỏ về rỗng, coi như hủy sạch:
    // - Nếu đã có Order/Bill (createdOrderId) → xóa Order (cascade xóa Bill + BookingTable), im lặng không alert.
    // - Reset toàn bộ wizard về bước 1, xóa session, để lần thêm món tiếp theo là làm lại từ đầu.
    const handleCartQuantityChange = async (idx, amount) => {
        if (lockBookingCartQuantities) return;
        const updated = bookingCart
            .map((item, i) => {
                if (i !== idx) return item;
                const newQty = Math.min(MAX_ITEM_QUANTITY, item.quantity + amount);
                if (newQty < 0) return item;
                return { ...item, quantity: newQty };
            })
            .filter(item => item.quantity > 0);

        localStorage.setItem(getCartKey('booking'), JSON.stringify(updated));
        setBookingCart(updated);

        if (updated.length === 0) {
            if (createdOrderId) {
                try {
                    await orderService.deleteOrder(createdOrderId);
                } catch (err) {
                    console.warn('Không thể xóa đơn khi giỏ hàng trống:', err);
                }
            }

            clearCheckoutSession();
            setWizardStep(1);
            setCreatedOrderId(null);
            setCreatedBillId(null);
            setSelectedTables([]);
            setSeatingPreferences(defaultSeatingPreferences);
        }
    };

    const canCancelBooking = (bill) => {
        const booking = bill.booking_table;
        if (!booking) return false;
        if (booking.B_payment_status === 'refund_pending') return false;
        if (!['waiting_approval', 'scheduled'].includes(booking.booking_status)) return false;
        if (booking.transfer_requested_at || bill.booking_delivery_transfer || bill.delivery) return false;
        if (booking.preparation_started_at || bill.stock_deducted_at || bill.refund_request) return false;
        return true;
    };

    const canTransferBooking = (bill) => {
        const booking = bill.booking_table;
        return !!booking && bill.is_paid && ['scheduled', 'preparing', 'prepared'].includes(booking.booking_status)
            && !booking.transfer_requested_at && !bill.booking_delivery_transfer && !bill.delivery
            && new Date(booking.delivery_transfer_deadline_at) > getServerNow();
    };

    const canReportBookingArrival = (bill) => {
        const booking = bill.booking_table;
        return !!booking && bill.is_paid
            && ['scheduled', 'preparing', 'prepared', 'diner_arrived', 'dining'].includes(booking.booking_status)
            && getDateKey(booking.booking_date) === getTodayDateKey()
            && !booking.customer_arrival_reported_at && !booking.guest_arrived_at
            && !bill.booking_delivery_transfer && !bill.delivery;
    };

    const canReportBookingLeave = (bill) => {
        const booking = bill.booking_table;
        return !!booking && bill.is_paid && !!booking.guest_arrived_at
            && !booking.customer_leave_reported_at
            && getDateKey(booking.booking_date) === getTodayDateKey()
            && ['scheduled', 'preparing', 'prepared', 'diner_arrived', 'dining'].includes(booking.booking_status)
            && !bill.booking_delivery_transfer && !bill.delivery;
    };

    const hasPendingLeaveReport = (bill) => bill.booking_table?.booking_status === 'dining'
        && !!bill.booking_table?.customer_leave_reported_at;

    const reportBookingPresence = async (bill, action) => {
        if (!bill?.order_id || presenceBusyOrderId) return;
        setPresenceBusyOrderId(bill.order_id);
        setPresenceError({ orderId: null, message: '' });
        try {
            await bookingService.presence(bill.order_id, action);
            await fetchBookings();
        } catch (err) {
            setPresenceError({ orderId: bill.order_id, message: err.response?.data?.message || i18n.t('orders.presenceFailed') });
        } finally {
            setPresenceBusyOrderId(null);
        }
    };

    const handleDeleteOrderClick = () => {
        setConfirmState({
            message: 'Bạn có chắc muốn xóa đơn hàng? Hành động này sẽ xóa toàn bộ món, đơn và thông tin đặt bàn.',
            onConfirm: async () => {
                setConfirmState(null);

                // Nếu đã tạo order trên server, xóa order (cascades booking_table, order_items, bills)
                if (createdOrderId) {
                    try {
                        await orderService.deleteOrder(createdOrderId);
                    } catch (err) {
                        setError(err.response?.data?.message || 'Lỗi khi xóa đơn hàng');
                        return;
                    }
                }

                // Dọn local state/session
                localStorage.removeItem(getCartKey('booking'));
                clearCheckoutSession();
                setBookingCart([]);
                setCreatedOrderId(null);
                setCreatedBillId(null);
                setSelectedTables([]);
                setSeatingPreferences(defaultSeatingPreferences);
                setWizardStep(1);
            },
        });
    };

    // Bấm "Hủy đơn hàng": lấy số lượt hủy mới nhất từ server (không dùng bản cache ở AuthContext vì có thể cũ / chưa reset tuần).
    // Hết lượt thì báo lỗi luôn, còn lượt thì mở modal xác nhận.
    const handleCancelClick = async (bill) => {
        if (checkingCancel) return;
        if (bill.booking_table?.B_payment_status === 'refund_pending') {
            window.location.href = '/profile/refunds';
            return;
        }
        setCheckingCancel(true);
        try {
            const res = await userAPI.getProfile();
            const left = Number(res.data?.data?.cancel_attempts_left ?? 0);
            if (left <= 0) {
                setCancelErrorMessage(i18n.t("Bạn đã hết lượt hủy đơn trong tuần này (tối đa 2 lượt/tuần, tính chung cho cả đặt bàn và đặt ship). Lượt hủy sẽ được làm mới vào thứ Hai tuần sau.", { ns: 'legacy', keySeparator: false }));
                return;
            }
            setCancelAttemptsLeft(left);
            setCancelingBill(bill);
            setCancelModalOpen(true);
        } catch (err) {
            setCancelErrorMessage(err.response?.data?.message || 'Không thể kiểm tra số lượt hủy đơn. Vui lòng thử lại.');
        } finally {
            setCheckingCancel(false);
        }
    };

    // Bấm "Chỉnh sửa thông tin": lấy số lượt sửa mới nhất từ server (không dùng bản cache ở AuthContext).
    // Hết lượt thì báo lỗi luôn, còn lượt thì mở modal chỉnh sửa.
    const handleEditClick = async (bill) => {
        if (checkingModify) return;
        setCheckingModify(true);
        try {
            const res = await userAPI.getProfile();
            const left = Number(res.data?.data?.modify_attempts_left ?? 0);
            if (left <= 0) {
                setModifyErrorMessage(i18n.t("Bạn đã hết lượt chỉnh sửa đơn trong tuần này (tối đa 2 lượt/tuần). Lượt chỉnh sửa sẽ được làm mới vào thứ Hai tuần sau.", { ns: 'legacy', keySeparator: false }));
                return;
            }
            setModifyAttemptsLeft(left);
            setEditingBill(bill);
            setEditModalOpen(true);
        } catch (err) {
            setModifyErrorMessage(err.response?.data?.message || 'Không thể kiểm tra số lượt chỉnh sửa. Vui lòng thử lại.');
        } finally {
            setCheckingModify(false);
        }
    };

    // Lưu thành công: đóng modal, chuyển bộ lọc ngày sang ngày mới của đơn (nếu không thì đơn sửa sang
    // ngày khác sẽ biến mất khỏi danh sách đang lọc), tải lại danh sách rồi báo thành công.
    const handleEditSaved = async ({ date, attemptsLeft }) => {
        setEditModalOpen(false);
        setEditingBill(null);
        if (date) setArrivalDateFilter(date);
        setFilter('all');
        await fetchBookings();
        setModifySuccessMessage(getModifySuccessMessage('booking', attemptsLeft));
    };

    const confirmCancelOrder = async () => {
        if (!cancelingBill) return;
        try {
            if (cancelingBill.payment_method !== 'vnpay') {
                setAlertMessage(i18n.t("Không thể hủy đơn hàng này do phương thức thanh toán không hợp lệ.", { ns: 'legacy', keySeparator: false }));
                return;
            }
            const response = await refundAPI.request(cancelingBill.order_id, { request_reason: refundRequestReason.trim(), bank_account_number: refundBankAccount.trim(), bank_name: refundBankName.trim(), account_holder_name: refundAccountHolder.trim() });
            await fetchBookings();
            setAlertMessage(response.data?.message || i18n.t('refunds.statuses.pending'));
        } catch (err) {
            setCancelErrorMessage(err.response?.data?.message || i18n.t('apiErrors.networkError'));
        } finally {
            setCancelModalOpen(false);
            setCancelingBill(null);
            setRefundRequestReason('');
            setRefundBankAccount(''); setRefundBankName(''); setRefundAccountHolder('');
        }
    };

    const submitTransferRequest = async () => {
        if (!transferRequestBill || transferBusy || !transferAddress.trim() || transferReason.trim().length < 3 || !transferPreview || transferPreviewAddress !== transferAddress.trim()) return;
        setTransferBusy(true);
        try {
            await bookingDeliveryTransferAPI.request({
                order_id: transferRequestBill.order_id,
                address: transferAddress.trim(),
                reason: transferReason.trim(),
                destination_lat: transferPreview.lat,
                destination_lng: transferPreview.lng,
            });
            setTransferRequestBill(null); await fetchBookings();
        } catch (err) { setAlertMessage(err.response?.data?.message || i18n.t('orders.transferFailed')); }
        finally { setTransferBusy(false); }
    };

    const previewTransferRoute = async (address = transferAddress.trim(), coordinates = null) => {
        if (!address) return null;
        const requestId = ++transferPreviewRequestRef.current;
        setTransferPreviewBusy(true);
        setTransferPreview(null);
        setTransferPreviewAddress('');
        setTransferPreviewMessage('');
        try {
            const coordinateMatch = address.match(/^\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*$/);
            const lat = coordinates?.lat ?? (coordinateMatch ? Number(coordinateMatch[1]) : null);
            const lng = coordinates?.lng ?? (coordinateMatch ? Number(coordinateMatch[2]) : null);
            const response = lat !== null && lng !== null
                ? await shippingAPI.previewByCoordinates(lat, lng, null, 0)
                : await shippingAPI.preview(address, null, 0);
            const result = response.data?.data;
            if (!result || !Number.isFinite(Number(result.distance_km)) || !Number.isFinite(Number(result.duration_minutes)) || !Number.isFinite(Number(result.shipping_fee))) {
                throw new Error(i18n.t('orders.transferRouteFailed'));
            }
            const preview = { ...result, lat: Number(result.lat ?? lat), lng: Number(result.lng ?? lng) };
            if (requestId !== transferPreviewRequestRef.current) return null;
            const resolvedAddress = coordinates && result.address ? result.address : address;
            setTransferPreview(preview);
            setTransferPreviewAddress(resolvedAddress);
            setTransferPreviewMessage('');
            if (coordinates && result.address) setTransferAddress(result.address);
            return result;
        } catch (err) {
            if (requestId === transferPreviewRequestRef.current) {
                setTransferPreviewMessage(err.response?.data?.message || err.message || i18n.t('orders.transferRouteFailed'));
            }
            return null;
        } finally {
            if (requestId === transferPreviewRequestRef.current) setTransferPreviewBusy(false);
        }
    };

    const useCurrentTransferLocation = () => {
        if (transferLocationBusy) return;
        setTransferLocationMessage('');
        if (!navigator.geolocation) { setTransferLocationMessage(i18n.t('orders.locationUnsupported')); return; }
        setTransferLocationBusy(true);
        navigator.geolocation.getCurrentPosition(async ({ coords }) => {
            try {
                const coordinatesAddress = `${coords.latitude.toFixed(6)}, ${coords.longitude.toFixed(6)}`;
                setTransferAddress(coordinatesAddress);
                const result = await previewTransferRoute(coordinatesAddress, { lat: coords.latitude, lng: coords.longitude });
                setTransferLocationMessage(result ? i18n.t('orders.transferLocationResolved') : '');
            } catch (err) {
                setTransferLocationMessage(err.response?.data?.message || err.message || i18n.t('orders.locationFailed'));
            } finally { setTransferLocationBusy(false); }
        }, () => {
            setTransferLocationMessage(i18n.t('orders.locationFailed'));
            setTransferLocationBusy(false);
        });
    };

    const fetchBookings = async () => {
        try {
            setLoading(true);
            setError(null);
            const response = await bookingService.getBookings();
            setBookings(extractListData(response));
        } catch (err) {
            if (err.response?.status === 401) return;
            setError(err.response?.data?.message || 'Không thể tải danh sách đặt bàn. Vui lòng thử lại.');
            console.error(err);
        } finally {
            setLoading(false);
        }
    };

    if (loading) return <Loading />;

    // Extract HH:MM from any format: "HH:MM", "YYYY-MM-DD HH:MM:SS", or "YYYY-MM-DDTHH:MM:SS.000Z"
    const formatTime = (t) => {
        if (!t) return '';
        // ISO format with T: "2026-06-20T07:30:00..."
        if (t.includes('T')) {
            return t.split('T')[1].substring(0, 5);
        }
        // Space-separated datetime: "2026-06-20 07:30:00"
        if (t.includes(' ') && t.length > 8) {
            return t.split(' ')[1].substring(0, 5);
        }
        // Pure time: "07:30" or "07:30:00"
        return t.substring(0, 5);
    };

    const formatted = bookings.filter(bill =>
        (!searchBillId.trim() || [bill.bill_id, bill.order_id].some(code => String(code || '').includes(searchBillId.trim()))) &&
        (!arrivalDateFilter || getDateKey(bill.booking_table?.booking_date) === arrivalDateFilter) &&
        !bill.delivery && (filter === 'all' || bill.booking_table?.booking_status === filter)
    );

    return (
        <div className="bg-gray-50 pb-6 sm:pb-8">
            <div className="max-w-6xl mx-auto px-4 sm:px-6">

                {error && <ErrorMessage message={error} onClose={() => setError(null)} />}

                <div className="bg-white rounded-2xl shadow-sm border border-gray-100 border-t-4 border-t-red-600 p-4 sm:p-6 mb-8">
                    <h2 className="text-2xl font-bold mb-4">{" " + i18n.t("Góc đặt bàn", { ns: 'legacy', keySeparator: false })}</h2>

                    {bookingCart.length === 0 ? (
                        <div className="px-4 py-8 text-center text-gray-500 dark:text-gray-300" role="status">
                            <i className="fas fa-shopping-basket mb-3 block text-4xl text-gray-300 dark:text-gray-500" aria-hidden="true"></i>
                            <p className="text-lg">{i18n.t("Quầy đang trống, vui lòng quay lại Menu thêm món vào giỏ hàng.", { ns: 'legacy', keySeparator: false })}</p>
                            <button type="button" onClick={() => { window.location.href = '/menu'; }} className="mt-4 min-h-11 rounded bg-red-600 px-4 py-2 font-semibold text-white transition hover:bg-red-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900">{i18n.t("Đến Menu", { ns: 'legacy', keySeparator: false })}</button>
                        </div>
                    ) : <div>
                        <div className="grid md:grid-cols-2 gap-6 md:gap-8">
                            <div>
                                <h3 className="font-semibold mb-2">{i18n.t("Món đã chọn:", { ns: 'legacy', keySeparator: false })}</h3>
                                <table className="w-full mb-4 text-sm bg-white border border-gray-300 border-t-4 border-t-red-600">
                                    <thead>
                                        <tr>
                                            <th className="text-left py-2 px-3 font-semibold text-gray-700 border border-gray-300">{i18n.t("Món", { ns: 'legacy', keySeparator: false })}</th>
                                            <th className="text-center py-2 px-3 font-semibold text-gray-700 border border-gray-300">{i18n.t("Số lượng", { ns: 'legacy', keySeparator: false })}</th>
                                            <th className="text-right py-2 px-3 font-semibold text-gray-700 border border-gray-300">{i18n.t("Thành tiền", { ns: 'legacy', keySeparator: false })}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {bookingCart.map((item, idx) => (
                                            <tr key={idx}>
                                                <td className="py-2 px-3 border border-gray-300">{renderCartItemName(item)}</td>
                                                <td className="py-2 px-3 border border-gray-300">
                                                    <div className="flex items-center justify-center gap-2">
                                                        <button type="button" onClick={() => handleCartQuantityChange(idx, -1)} disabled={lockBookingCartQuantities} className="min-h-9 min-w-9 rounded-full border border-red-600 font-bold text-red-600 hover:bg-red-600 hover:text-white disabled:cursor-not-allowed disabled:opacity-40" aria-label={i18n.t('Giảm số lượng', { ns: 'legacy', keySeparator: false })}>−</button>
                                                        <span className="min-w-6 text-center font-semibold">{item.quantity}</span>
                                                        <button type="button" onClick={() => handleCartQuantityChange(idx, 1)} disabled={lockBookingCartQuantities || item.quantity >= MAX_ITEM_QUANTITY} className="min-h-9 min-w-9 rounded-full border border-red-600 font-bold text-red-600 hover:bg-red-600 hover:text-white disabled:cursor-not-allowed disabled:opacity-40" aria-label={i18n.t('Tăng số lượng', { ns: 'legacy', keySeparator: false })}>+</button>
                                                    </div>
                                                </td>
                                                <td className="py-2 px-3 text-right font-bold text-red-600 border border-gray-300">
                                                    {formatCurrency((item.price * item.quantity))}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <td colSpan={2} className="py-2 px-3 font-bold text-lg border border-gray-300">{i18n.t("Tổng tiền món:", { ns: 'legacy', keySeparator: false })}</td>
                                            <td className="py-2 px-3 text-right font-bold text-lg text-red-600 border border-gray-300">
                                                {formatCurrency(cartTotal)}</td>
                                        </tr>
                                    </tfoot>
                                </table>
                                <button
                                    onClick={handleDeleteOrderClick}
                                    className="mt-4 px-4 py-2 text-sm font-bold rounded border-2 border-red-600 text-red-600 bg-white hover:bg-red-600 hover:text-white transition"
                                >{i18n.t("Xóa đơn hàng", { ns: 'legacy', keySeparator: false }) + " "}</button>
                            </div>

                            <div>
                                <div className="border border-red-200 rounded-2xl p-4 sm:p-5 bg-white shadow-sm">
                                    <div className="flex justify-between mb-6 relative">
                                        <div className="absolute top-1/2 left-0 w-full h-1 bg-gray-200 -z-10 -translate-y-1/2"></div>
                                        {[1, 2, 3].map(step => (
                                            <div key={step} className={`w-8 h-8 rounded-full flex items-center justify-center font-bold text-sm ${wizardStep === step ? 'bg-red-600 text-white border-2 border-red-600' : wizardStep > step ? 'bg-red-200 text-red-800 border-2 border-red-200' : 'bg-white text-gray-400 border-2 border-gray-200'}`}>
                                                {step}
                                            </div>
                                        ))}
                                    </div>

                                    {/* Step 1: Date & Time */}
                                    {wizardStep === 1 && (
                                        <div className="animate-fade-in">
                                            <h3 className="font-bold text-lg text-red-600 mb-2">{i18n.t("Bước 1: Ngày & Giờ", { ns: 'legacy', keySeparator: false })}</h3>
                                            <p className="text-gray-600 mb-4 text-sm">{i18n.t("Giờ hoạt động: 07:00 - 22:00.", { ns: 'legacy', keySeparator: false }) + " "}<strong className="text-red-600">{i18n.t("Lưu ý chỉ được đặt bàn tối đa 90'.", { ns: 'legacy', keySeparator: false })}</strong></p>
                                            <div className="space-y-4 mb-6">
                                                <p className="text-xs text-gray-500 dark:text-gray-400"><span className="font-semibold">{i18n.t("Sớm nhất:", { ns: 'legacy', keySeparator: false })}</span> {earliestBookingLabel} {i18n.t("— muộn nhất: 22:00", { ns: 'legacy', keySeparator: false })}<span className="ml-1">({i18n.t("Thời gian này chỉ là ước tính.", { ns: 'legacy', keySeparator: false })})</span></p>
                                                <div>
                                                    <label className="block text-sm font-semibold mb-1">{i18n.t("Ngày đặt", { ns: 'legacy', keySeparator: false })}</label>
                                                    <input type="date" min={minBookingDateStr} max={maxBookingDateStr} value={bookingDate} onChange={e => setBookingDate(e.target.value)} className="w-full border p-2 rounded" />
                                                </div>
                                                <div className="grid grid-cols-2 gap-4">
                                                    <div>
                                                        <label className="block text-sm font-semibold mb-1">{i18n.t("Giờ đến", { ns: 'legacy', keySeparator: false })}</label>
                                                        <div className="flex items-center gap-1 border p-2 rounded bg-white w-fit focus-within:ring-2 focus-within:ring-red-500">
                                                            <input type="text" maxLength="2" inputMode="numeric" placeholder="07" value={startH} onChange={e => setStartH(e.target.value.replace(/\D/g, ''))} className="w-10 text-center outline-none bg-transparent" />
                                                            <span className="font-bold text-gray-500">:</span>
                                                            <input type="text" maxLength="2" inputMode="numeric" placeholder="00" value={startM} onChange={e => setStartM(e.target.value.replace(/\D/g, ''))} className="w-10 text-center outline-none bg-transparent" />
                                                        </div>
                                                    </div>
                                                    <div>
                                                        <label className="block text-sm font-semibold mb-1">{i18n.t("Giờ về", { ns: 'legacy', keySeparator: false })}</label>
                                                        <div className="flex items-center gap-1 border p-2 rounded bg-white w-fit focus-within:ring-2 focus-within:ring-red-500">
                                                            <input type="text" maxLength="2" inputMode="numeric" placeholder="08" value={endH} onChange={e => setEndH(e.target.value.replace(/\D/g, ''))} className="w-10 text-center outline-none bg-transparent" />
                                                            <span className="font-bold text-gray-500">:</span>
                                                            <input type="text" maxLength="2" inputMode="numeric" placeholder="30" value={endM} onChange={e => setEndM(e.target.value.replace(/\D/g, ''))} className="w-10 text-center outline-none bg-transparent" />
                                                        </div>
                                                    </div>
                                                </div>
                                                {bookingStartTooEarly && <p className="text-sm font-medium text-red-700 dark:text-red-300" role="alert">
                                                    {i18n.t("Món đặt trước cần đủ thời gian chuẩn bị. Giờ đến sớm nhất có thể chọn:", { ns: 'legacy', keySeparator: false })} {earliestBookingLabel}
                                                </p>}
                                            </div>
                                        </div>
                                    )}

                                    {wizardStep === 2 && <SeatingSelection gallery={restaurantGallery} date={bookingDate}
                                        startTime={`${String(startH).padStart(2, '0')}:${String(startM).padStart(2, '0')}`}
                                        endTime={`${String(endH).padStart(2, '0')}:${String(endM).padStart(2, '0')}`}
                                        portionCount={bookingPortionCount}
                                        orderId={createdOrderId} preferences={seatingPreferences} onPreferencesChange={setSeatingPreferences}
                                        selected={selectedTables} onSelectionChange={setSelectedTables} />}

                                    {/* Step 3: Confirm */}
                                    {wizardStep === 3 && (
                                        <div className="animate-fade-in">
                                            <h3 className="font-bold text-lg text-red-600 mb-2">{i18n.t('seating.step3')}</h3>
                                            <SeatingSummary numbers={selectedTables} tables={restaurantGallery.data.tables} preferences={seatingPreferences} />
                                            <div className="bg-white p-4 border rounded-lg mb-6 text-sm space-y-2">
                                                <div className="flex justify-between border-b pb-2">
                                                    <span className="text-gray-600">{i18n.t("Ngày đặt:", { ns: 'legacy', keySeparator: false })}</span>
                                                    <span className="font-bold">{bookingDate}</span>
                                                </div>
                                                <div className="flex justify-between border-b pb-2">
                                                    <span className="text-gray-600">{i18n.t("Thời gian:", { ns: 'legacy', keySeparator: false })}</span>
                                                    <span className="font-bold">{String(startH).padStart(2, '0')}:{String(startM).padStart(2, '0')} - {String(endH).padStart(2, '0')}:{String(endM).padStart(2, '0')}</span>
                                                </div>
                                                <div className="flex justify-between">
                                                    <span className="text-gray-600">{i18n.t("Bàn đã chọn:", { ns: 'legacy', keySeparator: false })}</span>
                                                    <span className="font-bold text-red-600">{i18n.t("Bàn", { ns: 'legacy', keySeparator: false }) + " "}{selectedTables.join(', ')}</span>
                                                </div>
                                            </div>
                                        </div>
                                    )}

                                    <div className="flex justify-between mt-4 border-t pt-4">
                                        <button
                                            onClick={handlePrevStep}
                                            className={`px-4 py-2 rounded border border-gray-300 text-black bg-white text-sm font-semibold ${wizardStep === 1 ? 'invisible' : ''}`}
                                        >{i18n.t("Quay lại", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                        <button
                                            onClick={handleNextStep}
                                            disabled={bookingCart.length === 0 || (wizardStep > 1 && selectionDetails(selectedTables, restaurantGallery.data.tables, seatingPreferences.guest_count, seatingPreferences.together, seatingPreferences.floor_mode === 'required' ? seatingPreferences.floor : null).redundant)}
                                            className="bg-red-600 text-white px-6 py-2 rounded font-bold hover:bg-red-700 disabled:opacity-50 disabled:cursor-not-allowed"
                                        >
                                            {wizardStep === 3 ? i18n.t("Xác nhận đặt bàn và thanh toán ngay", { ns: 'legacy', keySeparator: false }) : i18n.t("Tiếp tục", { ns: 'legacy', keySeparator: false })}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>}

                    {isBookingConfirmModalOpen && (
                        <div className="fixed inset-0 z-50 flex items-center justify-center bg-gray-400/40 px-4" onClick={handleBackdropClick}>
                            <div className="w-full max-w-2xl max-h-[90dvh] overflow-y-auto bg-white rounded-xl shadow-2xl" onClick={e => e.stopPropagation()}>
                                <div className="bg-red-600 text-white px-6 py-4 flex items-center justify-between">
                                    <div>
                                        <div className="text-lg font-bold">{i18n.t("Xác nhận đặt bàn và thanh toán", { ns: 'legacy', keySeparator: false })}</div>
                                    </div>
                                </div>

                                <div className="p-6">
                                    {bookingConfirmModalStep === 1 ? (
                                        <>
                                            <div className="mb-4">
                                                <p className="text-gray-700">{i18n.t("Bạn có chắc muốn xác nhận thông tin đặt bàn và thanh toán ngay không?", { ns: 'legacy', keySeparator: false })}</p>
                                            </div>
                                            <div className="mb-4 text-sm text-gray-600 bg-yellow-50 border border-yellow-200 p-4 rounded">{i18n.t("Nếu quá trình thanh toán bị ngắt quãng, đơn hàng của bạn sẽ bị hủy bỏ.", { ns: 'legacy', keySeparator: false }) + " "}</div>
                                            {bookingConfirmError && (
                                                <div className="mb-4 text-base font-semibold text-red-700 bg-red-100 border border-red-200 p-3 rounded">
                                                    {bookingConfirmError}
                                                </div>
                                            )}
                                            <div className="flex justify-end gap-3">
                                                    <>
                                                        <button
                                                            onClick={handleCloseBookingConfirmModal}
                                                            className="px-4 py-2 rounded border border-gray-300 text-black bg-white text-sm font-semibold"
                                                        >{i18n.t("Quay lại", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                                        <button
                                                            onClick={handleConfirmBookingModal}
                                                            className="px-5 py-2 rounded bg-red-600 text-white font-bold hover:bg-red-700 disabled:opacity-50"
                                                            disabled={bookingConfirming}
                                                        >
                                                            {bookingConfirming ? i18n.t("Đang xác nhận...", { ns: 'legacy', keySeparator: false }) : i18n.t("Xác nhận và tiếp tục", { ns: 'legacy', keySeparator: false })}
                                                        </button>
                                                    </>
                                            </div>
                                        </>
                                    ) : (
                                        <>
                                            <div className="mb-4 text-gray-700">
                                                <p className="font-semibold mb-2">{i18n.t("Chọn phương thức thanh toán", { ns: 'legacy', keySeparator: false })}</p>
                                                <p className="text-sm text-gray-500">{i18n.t("Mọi thông tin đặt bàn đã được chốt. Nếu đóng modal, đơn sẽ bị hủy.", { ns: 'legacy', keySeparator: false })}</p>
                                            </div>
                                            {bookingConfirmError && (
                                                <div className="mb-4 text-sm text-red-700 bg-red-100 border border-red-200 p-3 rounded">
                                                    {bookingConfirmError}
                                                </div>
                                            )}
                                            {saleOffEvent && (
                                                <div className="flex items-center justify-between mb-4 px-1">
                                                    <div>
                                                        <p className="font-semibold text-gray-700">{i18n.t("Sử dụng giảm giá của sự kiện", { ns: 'legacy', keySeparator: false })}</p>
                                                        <p className="text-xs text-gray-500">{i18n.t("Giảm", { ns: 'legacy', keySeparator: false }) + " "}{Number(saleOffEvent.sale_off_percentage)}{i18n.t("% — còn", { ns: 'legacy', keySeparator: false }) + " "}{formatCurrency(getEffectiveTotal())}</p>
                                                    </div>
                                                    <button
                                                        type="button"
                                                        onClick={() => setUseSaleOff(v => !v)}
                                                        className={`relative inline-flex items-center w-14 h-7 rounded-full border-2 border-white shadow-inner transition-colors duration-200 ${useSaleOff ? 'bg-green-500' : 'bg-gray-400'}`}
                                                    >
                                                        <span
                                                            className={`inline-block w-5 h-5 bg-white rounded-full shadow transform transition-transform duration-200 ${useSaleOff ? 'translate-x-1' : 'translate-x-8'}`}
                                                        />
                                                    </button>
                                                </div>
                                            )}
                                            <div className="space-y-3 mb-6">
                                                <button
                                                    onClick={handleVnpayPayment}
                                                    disabled={!!payingWith}
                                                    className={`w-full flex items-center justify-center gap-2 px-5 py-3 rounded font-bold transition ${payingWith === 'vnpay' ? 'bg-blue-600 text-white cursor-not-allowed' : 'bg-blue-600 text-white hover:bg-blue-700'}`}
                                                >
                                                    {payingWith === 'vnpay' ? i18n.t("Đang chuyển tới VNPay...", { ns: 'legacy', keySeparator: false }) : i18n.t("Thanh toán bằng VNPay", { ns: 'legacy', keySeparator: false })}
                                                </button>

                                            </div>
                                            <div className="flex justify-end">
                                                <button
                                                    onClick={handleClosePaymentModal}
                                                    className="px-4 py-2 rounded border border-gray-300 text-black bg-white text-sm font-semibold"
                                                >{i18n.t("Đóng", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                            </div>
                                        </>
                                    )}
                                </div>
                            </div>
                        </div>
                    )}
                </div>

                {/* Cancel Order Modal */}
                {cancelModalOpen && (
                    <div className="fixed inset-0 z-50 flex items-center justify-center" style={{ backgroundColor: 'rgba(0,0,0,0.5)' }}>
                        <div className="bg-white rounded-lg w-full max-w-md max-h-[90vh] overflow-y-auto dark:bg-gray-900">
                            <div className="bg-red-600 text-white font-bold text-lg text-center py-3">{i18n.t("Hủy đơn hàng", { ns: 'legacy', keySeparator: false })}</div>
                            <div className="p-6">
                                <p className="text-gray-700 text-center mb-3">{i18n.t("Bạn có chắc muốn hủy đơn hàng", { ns: 'legacy', keySeparator: false }) + " "}{cancelingBill?.order_stt || cancelingBill?.order_id}{" " + i18n.t("không?", { ns: 'legacy', keySeparator: false }) + " "}</p>
                                <p className="mb-4 rounded border border-amber-200 bg-amber-50 p-3 text-center text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">{i18n.t('refunds.cancelQuotaNote', { count: cancelAttemptsLeft })}</p>
                                <label className="mb-3 block text-sm font-medium">{i18n.t('refunds.bankAccountNumber')}<input required value={refundBankAccount} onChange={event => setRefundBankAccount(event.target.value)} maxLength={40} className="mt-1 min-h-11 w-full rounded border bg-white px-3 text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" /></label>
                                <label className="mb-3 block text-sm font-medium">{i18n.t('refunds.bankName')}<input required value={refundBankName} onChange={event => setRefundBankName(event.target.value)} maxLength={120} className="mt-1 min-h-11 w-full rounded border bg-white px-3 text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" /></label>
                                <label className="mb-3 block text-sm font-medium">{i18n.t('refunds.accountHolderName')}<input required value={refundAccountHolder} onChange={event => setRefundAccountHolder(event.target.value)} maxLength={120} className="mt-1 min-h-11 w-full rounded border bg-white px-3 text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" /></label>
                                <label className="mb-5 block text-sm font-medium">{i18n.t('refunds.reason')}<textarea required value={refundRequestReason} onChange={(event) => setRefundRequestReason(event.target.value)} minLength={3} maxLength={500} rows={3} className="mt-1 min-h-20 w-full rounded border border-gray-300 bg-white p-3 text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" /></label>
                                <div className="flex gap-4">
                                    <button
                                        onClick={() => {
                                            setCancelModalOpen(false);
                                            setCancelingBill(null);
                                            setRefundRequestReason('');
                                        }}
                                        className="flex-1 bg-white border border-gray-300 text-gray-800 font-bold py-2 rounded hover:bg-gray-100"
                                    >{i18n.t("Đóng", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                    <button
                                        onClick={confirmCancelOrder}
                                        disabled={refundBankAccount.trim().length < 5 || refundBankName.trim().length < 2 || refundAccountHolder.trim().length < 2 || refundRequestReason.trim().length < 3}
                                        className="flex-1 bg-red-600 text-white font-bold py-2 rounded hover:bg-red-700 disabled:opacity-50"
                                    >{i18n.t("Xác nhận", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                </div>
                            </div>
                        </div>
                    </div>
                )}

                {transferRequestBill && <div className="fixed inset-0 z-[60] flex items-center justify-center bg-black/50 p-3">
                    <section role="dialog" aria-modal="true" aria-labelledby="booking-transfer-title" className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-xl bg-white p-5 dark:bg-gray-900">
                        <h3 id="booking-transfer-title" className="-mx-5 -mt-5 mb-4 rounded-t-xl bg-red-600 px-5 py-4 text-lg font-bold text-white">{i18n.t('orders.transfer')}</h3>
                        <label className="mt-4 block text-sm font-semibold">{i18n.t('orders.transferAddress')}<input value={transferAddress} onChange={event => { const value = event.target.value; setTransferAddress(value); setTransferPreviewRequestRef.current += 1; setTransferPreviewBusy(false); if (transferPreviewTimerRef.current) clearTimeout(transferPreviewTimerRef.current); if (value.trim() !== transferPreviewAddress) { setTransferPreview(null); setTransferPreviewAddress(''); setTransferPreviewMessage(''); } setTransferLocationMessage(''); if (value.trim()) transferPreviewTimerRef.current = setTimeout(() => previewTransferRoute(value.trim()), 800); }} maxLength={500} className="mt-1 min-h-11 w-full rounded border bg-white px-3 text-gray-900 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100" /></label>
                        <button type="button" disabled={transferLocationBusy} onClick={useCurrentTransferLocation} className="mt-2 inline-flex min-h-11 items-center gap-2 text-sm font-semibold text-blue-700 disabled:cursor-wait disabled:opacity-60 dark:text-blue-300" aria-live="polite">
                            {transferLocationBusy && <span aria-hidden="true" className="h-4 w-4 animate-spin rounded-full border-2 border-blue-600 border-t-transparent dark:border-blue-300 dark:border-t-transparent" />}
                            {transferLocationBusy ? i18n.t('orders.locationLoading') : i18n.t('orders.useCurrentLocation')}
                        </button>
                        {transferLocationMessage && <p role="status" className={`mt-1 text-sm ${transferLocationMessage === i18n.t('orders.locationResolved') ? 'text-green-700 dark:text-green-300' : 'text-red-600 dark:text-red-400'}`}>{transferLocationMessage}</p>}
                        {transferPreview && transferPreviewAddress === transferAddress.trim() && <div className="mt-3 space-y-2 rounded border border-blue-200 bg-blue-50 p-3 text-sm dark:border-blue-800 dark:bg-blue-950"><div className="flex justify-between gap-3"><span className="text-gray-600 dark:text-gray-300">{i18n.t('orders.transferDistance')}</span><strong>{transferPreview.distance_km} km</strong></div><div className="flex justify-between gap-3"><span className="text-gray-600 dark:text-gray-300">{i18n.t('orders.transferDuration')}</span><strong>{transferPreview.duration_minutes} {i18n.t('phút', { ns: 'legacy', keySeparator: false })}</strong></div><div className="flex justify-between gap-3"><span className="text-gray-600 dark:text-gray-300">{i18n.t('orders.transferShippingFee')}</span><strong className="text-red-600">{formatCurrency(transferPreview.shipping_fee)}</strong></div></div>}
                        {transferPreviewMessage && <p role="alert" className="mt-2 text-sm text-red-600 dark:text-red-400">{transferPreviewMessage}</p>}
                        <label className="mt-3 block text-sm font-semibold">{i18n.t('orders.transferReason')}<textarea value={transferReason} onChange={event => setTransferReason(event.target.value)} maxLength={500} rows={3} className="mt-1 w-full rounded border bg-white p-3 text-gray-900 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100" /></label>
                        <div className="mt-4 flex justify-end gap-2"><button type="button" onClick={() => setTransferRequestBill(null)} className="min-h-11 rounded border px-4">{i18n.t('common.close')}</button><button type="button" disabled={transferBusy || transferPreviewBusy || !transferAddress.trim() || transferReason.trim().length < 3 || !transferPreview || transferPreviewAddress !== transferAddress.trim()} onClick={submitTransferRequest} className="min-h-11 rounded bg-red-600 px-4 font-semibold text-white hover:bg-red-700 disabled:opacity-50">{transferBusy ? i18n.t('refunds.loading') : i18n.t('orders.submitTransfer')}</button></div>
                    </section>
                </div>}

                <div className="flex items-center justify-between mb-6 flex-wrap gap-3">
                    <h2 className="text-2xl sm:text-3xl font-bold text-gray-800">{i18n.t("Các đơn đã đặt", { ns: 'legacy', keySeparator: false })}</h2>
                    <div className="grid w-full grid-cols-1 gap-2 min-[375px]:grid-cols-[auto_1fr] min-[375px]:items-center sm:flex sm:w-auto sm:flex-wrap sm:items-center">
                        <span className="text-sm font-medium text-gray-600 whitespace-nowrap">{i18n.t("Tìm theo mã hóa đơn", { ns: 'legacy', keySeparator: false })}</span>
                        <input
                            type="text" inputMode="numeric" maxLength={10}
                            value={searchBillId}
                            onChange={e => setSearchBillId(e.target.value.replace(/\D/g, '').slice(0, 10))}
                            placeholder={i18n.t("Nhập mã hóa đơn...", { ns: 'legacy', keySeparator: false })}
                            className="border rounded px-3 py-2 text-sm w-full min-w-0 sm:w-48 focus:outline-none focus:border-red-600"
                        />
                        <label className="text-sm font-medium text-gray-600 whitespace-nowrap" htmlFor="booking-arrival-date">{i18n.t('common.dateLabel')} </label>
                        <input
                            id="booking-arrival-date"
                            type="date"
                            value={arrivalDateFilter}
                            onChange={e => setArrivalDateFilter(e.target.value)}
                            className="border rounded px-3 py-2 text-sm w-full min-w-0 sm:w-auto focus:outline-none focus:border-red-600"
                        />
                    </div>
                </div>

                {/* Filter Buttons */}
                <div className="flex flex-wrap gap-2 mb-8">
                    {BOOKING_STATUS_FILTERS.map(f => (
                        <button
                            key={f.id}
                            onClick={() => setFilter(f.id)}
                            className={`px-3 sm:px-4 py-2 rounded text-sm sm:text-base font-semibold whitespace-nowrap ${filter === f.id
                                ? 'bg-red-600 text-white'
                                : 'bg-white border border-gray-300 text-gray-700 hover:border-red-600'
                                }`}
                        >
                            {f.label}
                        </button>
                    ))}
                </div>

                {formatted.length === 0 ? (
                    <EmptyState
                        icon={bookings.length === 0 ? "📅" : "🧾"}
                        title={bookings.length === 0 ? i18n.t("Không có đơn đặt bàn", { ns: 'legacy', keySeparator: false }) : i18n.t("Không có đơn hàng", { ns: 'legacy', keySeparator: false })}
                        description={bookings.length === 0
                            ? i18n.t("Bạn chưa có đơn đặt bàn nào.", { ns: 'legacy', keySeparator: false })
                            : i18n.t("Không tìm thấy đơn hàng phù hợp với bộ lọc.", { ns: 'legacy', keySeparator: false })}
                    />
                ) : (
                    <div className="space-y-4">
                        {formatted.map((bill, idx) => {
                            const booking = bill.booking_table;
                            return (
                                <Card
                                    key={bill.bill_id || idx}
                                    title={
                                        <div className="flex items-baseline flex-wrap">
                                            <span>{`${i18n.t("Đơn hàng", { ns: 'legacy', keySeparator: false })} ${bill.order_stt || bill.order_id || bill.bill_id || ''} · ${bill.created_at ? new Date(bill.created_at).toLocaleDateString(i18n.resolvedLanguage?.startsWith('en') ? 'en-US' : 'vi-VN') : '—'}`}</span>
                                            <span className="sm:ml-[2.5cm] w-full sm:w-auto text-sm font-normal text-gray-500">{i18n.t("Mã hóa đơn:", { ns: 'legacy', keySeparator: false }) + " "}{bill.bill_id || '—'}</span>
                                        </div>
                                    }
                                >
                                    <div className="grid grid-cols-2 md:grid-cols-4 gap-4 mb-4">
                                        <div>
                                            <p className="text-sm text-gray-600">{i18n.t("Bàn", { ns: 'legacy', keySeparator: false })}</p>
                                            <p className="font-semibold text-lg">
                                                {booking?.table_numbers?.length > 0
                                                    ? booking.table_numbers.join(', ')
                                                    : (booking?.table_number ?? '—')}
                                            </p>
                                        </div>
                                        <div>
                                            <p className="text-sm text-gray-600">{i18n.t("Ngày", { ns: 'legacy', keySeparator: false })}</p>
                                            <p className="font-semibold">{formatDateOnly(booking?.booking_date)}</p>
                                        </div>
                                        <div>
                                            <p className="text-sm text-gray-600">{i18n.t("Giờ", { ns: 'legacy', keySeparator: false })}</p>
                                            <p className="font-semibold">
                                                {booking?.start_time ? formatTime(booking.start_time) : '—'}
                                                {' - '}
                                                {booking?.end_time ? formatTime(booking.end_time) : '—'}
                                            </p>
                                        </div>
                                        <div>
                                            <p className="text-sm text-gray-600">{i18n.t("Phương thức thanh toán", { ns: 'legacy', keySeparator: false })}</p>
                                            <p className="font-bold text-red-600">
                                                {bill.payment_method === 'vnpay' ? 'VNPay' : '—'}
                                            </p>
                                        </div>
                                    </div>

                                    {/* Chi tiết thanh toán */}
                                    {bill.subtotal_price != null && (
                                        <div className="mt-2 text-sm space-y-1">
                                            <div className="flex justify-between text-gray-600">
                                                <span>{i18n.t("Tổng tiền:", { ns: 'legacy', keySeparator: false })}</span>
                                                <span className="font-semibold">{formatCurrency(Number(bill.subtotal_price))}</span>
                                            </div>
                                            {bill.sale_off_percentage != null && (
                                                <div className="flex justify-between text-orange-600">
                                                    <span>{i18n.t("Giảm giá sự kiện:", { ns: 'legacy', keySeparator: false })}</span>
                                                    <span className="font-semibold">{Number(bill.sale_off_percentage)}%</span>
                                                </div>
                                            )}
                                            {bill.payment_method === 'vnpay' ? (
                                                <div className="flex justify-between font-bold text-gray-800">
                                                    <span>{i18n.t("Số tiền đã trả:", { ns: 'legacy', keySeparator: false })}</span>
                                                    <span className="text-red-600">{formatCurrency(Number(bill.sale_off_total_price ?? bill.total_price ?? 0))}</span>
                                                </div>
                                            ) : (
                                                <div className="flex justify-between font-bold text-gray-800">
                                                    <span>{i18n.t("Số tiền cần trả:", { ns: 'legacy', keySeparator: false })}</span>
                                                    <span className="text-red-600">{formatCurrency(Number(bill.total_price || 0))}</span>
                                                </div>
                                            )}
                                            {bill.refund_request && <div className="flex flex-wrap justify-between gap-2 border-t pt-2 font-semibold text-amber-800 dark:text-amber-300">
                                                <span>{i18n.t('orders.refundState')}: {i18n.t(`refunds.statuses.${bill.refund_request.status}`, { defaultValue: bill.refund_request.status })}</span>
                                                <span>{i18n.t('orders.refundAmount')}: {formatCurrency(bill.refund_request.amount)}</span>
                                            </div>}
                                        </div>
                                    )}

                                    <div className="mt-4 flex flex-wrap justify-between items-center gap-3">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <Badge variant={BOOKING_STATUS_INFO[bookingDisplayStatus(booking)]?.variant ?? 'warning'}>
                                                {BOOKING_STATUS_INFO[bookingDisplayStatus(booking)]?.label ?? i18n.t("⏳ Chờ thanh toán", { ns: 'legacy', keySeparator: false })}
                                            </Badge>
                                            {booking?.B_payment_status && refundPaymentStatus(booking.B_payment_status, bill.refund_request) !== 'paid' && <Badge variant="warning">{i18n.t(`orders.paymentStatus.${refundPaymentStatus(booking.B_payment_status, bill.refund_request)}`, { defaultValue: booking.B_payment_status })}</Badge>}
                                        </div>

                                        {(canCancelBooking(bill) || canTransferBooking(bill) || canReportBookingArrival(bill) || canReportBookingLeave(bill) || hasPendingLeaveReport(bill)) && (
                                            <div className="ml-auto flex flex-wrap justify-end gap-2">
                                                {canCancelBooking(bill) && <>
                                                <button
                                                    onClick={() => handleEditClick(bill)}
                                                    disabled={checkingModify || checkingCancel}
                                                    className="px-4 py-2 bg-white border border-red-600 text-red-600 rounded font-bold text-sm hover:bg-red-600 hover:text-white transition disabled:opacity-50 disabled:cursor-not-allowed"
                                                >{i18n.t("Chỉnh sửa thông tin", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                                <button
                                                    onClick={() => handleCancelClick(bill)}
                                                    disabled={checkingCancel || checkingModify}
                                                    className="px-4 py-2 bg-red-600 text-white rounded font-bold text-sm hover:bg-red-700 transition disabled:opacity-50 disabled:cursor-not-allowed"
                                                >{i18n.t(booking?.B_payment_status === 'refund_pending' ? 'Yêu cầu hoàn tiền' : "Hủy đơn hàng", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                                </>}
                                                {canTransferBooking(bill) && <button type="button" onClick={() => { transferPreviewRequestRef.current += 1; if (transferPreviewTimerRef.current) clearTimeout(transferPreviewTimerRef.current); setTransferPreviewBusy(false); setTransferRequestBill(bill); setTransferAddress(''); setTransferReason(''); setTransferPreview(null); setTransferPreviewAddress(''); setTransferPreviewMessage(''); setTransferLocationMessage(''); }} className="min-h-11 rounded bg-red-600 px-4 font-bold text-white hover:bg-red-700">{i18n.t('orders.transfer')}</button>}
                                                {canReportBookingLeave(bill) && <button type="button" disabled={presenceBusyOrderId === bill.order_id} onClick={() => reportBookingPresence(bill, 'wants_to_leave')} className="min-h-11 rounded border border-gray-700 bg-white px-4 font-semibold text-gray-700 hover:bg-gray-50 disabled:cursor-wait disabled:opacity-60 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-gray-800">{presenceBusyOrderId === bill.order_id ? i18n.t('refunds.loading') : i18n.t('orders.wantsToLeave')}</button>}
                                                {canReportBookingArrival(bill) && <button type="button" disabled={presenceBusyOrderId === bill.order_id} onClick={() => reportBookingPresence(bill, 'arrived')} className="min-h-11 rounded border border-green-700 bg-white px-4 font-semibold text-green-700 hover:bg-green-50 disabled:cursor-wait disabled:opacity-60 dark:bg-gray-900 dark:hover:bg-green-950">{presenceBusyOrderId === bill.order_id ? i18n.t('refunds.loading') : i18n.t('orders.arrived')}</button>}
                                                {hasPendingLeaveReport(bill) && <p role="status" className="self-center text-sm text-gray-700 dark:text-gray-300">{i18n.t('orders.leaveReported')}</p>}
                                            </div>
                                        )}
                                        {presenceError.orderId === bill.order_id && presenceError.message && <p role="alert" className="w-full text-right text-sm text-red-700 dark:text-red-300">{presenceError.message}</p>}
                                    </div>
                                </Card>
                            );
                        })}
                    </div>
                )}
            </div>

            {/* Chỉnh sửa đơn đặt bàn đã thanh toán */}
            <EditBookingModal
                isOpen={editModalOpen}
                bill={editingBill}
                attemptsLeft={modifyAttemptsLeft}
                getServerNow={getServerNow}
                onClose={() => { setEditModalOpen(false); setEditingBill(null); }}
                onSaved={handleEditSaved}
            />

            {/* Lỗi chỉnh sửa đơn (vd hết lượt) */}
            <Modal
                isOpen={!!modifyErrorMessage}
                title={i18n.t("Lỗi chỉnh sửa đơn", { ns: 'legacy', keySeparator: false })}
                onClose={() => setModifyErrorMessage(null)}
                cancelText="Đóng"
            >
                <p className="text-gray-700">{modifyErrorMessage}</p>
            </Modal>

            {/* Chỉnh sửa đơn thành công */}
            <Modal
                isOpen={!!modifySuccessMessage}
                title={i18n.t("Thông báo", { ns: 'legacy', keySeparator: false })}
                onClose={() => setModifySuccessMessage(null)}
                cancelText="Đóng"
            >
                <p className="text-gray-700">{modifySuccessMessage}</p>
            </Modal>

            {/* Lỗi hủy đơn */}
            <Modal
                isOpen={!!cancelErrorMessage}
                title={i18n.t("Lỗi hủy đơn", { ns: 'legacy', keySeparator: false })}
                onClose={() => setCancelErrorMessage(null)}
                cancelText="Đóng"
            >
                <p className="text-gray-700">{cancelErrorMessage}</p>
            </Modal>

            <IngredientLimitModal
                isOpen={!!stockError}
                onClose={() => {
                    setStockError(null);
                    if (stockError?.stock_status !== 'refilled') handleClosePaymentModal();
                }}
                stock={stockError}
                formatIngredient={translateIngredients}
            />

            <IngredientLimitModal
                isOpen={ingredientError !== null}
                onClose={() => setIngredientError(null)}
                overLimit={ingredientError?.overLimit}
                formatIngredient={translateIngredients}
            />

            <Modal
                isOpen={Boolean(alertMessage)}
                title={i18n.t("Thông báo", { ns: 'legacy', keySeparator: false })}
                showHeaderClose
                showFooterClose={false}
                onClose={() => setAlertMessage('')}
                zIndexOverride={100}
            >
                <p className="text-gray-700">{alertMessage}</p>
            </Modal>

            <Modal
                isOpen={Boolean(confirmState)}
                title={i18n.t("Xác nhận", { ns: 'legacy', keySeparator: false })}
                onClose={() => setConfirmState(null)}
                onConfirm={confirmState?.onConfirm}
                confirmText="Xác nhận"
                cancelText="Hủy"
            >
                <p className="text-gray-700">{confirmState?.message}</p>
            </Modal>
        </div>
    );
};

export default BookingsPage;
