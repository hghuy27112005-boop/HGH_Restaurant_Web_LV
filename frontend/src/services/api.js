import axios from 'axios';
import i18n from '../i18n';

import { API_URL } from '../apiConfig';

const axiosInstance = axios.create({
    baseURL: API_URL,
    headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
    },
});

const API_ERROR_KEYS = {
    vnpay_refund_configuration_incomplete: 'refunds.vnpayConfigMissing',
    vnpay_refund_server_ip_missing: 'refunds.vnpayConfigMissing',
    vnpay_refund_response_unavailable: 'refunds.vnpayUnverified',
    vnpay_refund_response_unverified: 'refunds.vnpayUnverified',
    vnpay_refund_not_final: 'refunds.vnpayUnverified',
    vnpay_refund_reconciliation_required: 'refunds.vnpayUnverified',
    server_error: 'apiErrors.serverError',
    booking_conflict_check_failed: 'apiErrors.bookingConflictCheckFailed',
    table_availability_check_failed: 'apiErrors.tableAvailabilityCheckFailed',
    booking_request_failed: 'apiErrors.bookingRequestFailed',
    delivery_request_failed: 'apiErrors.deliveryRequestFailed',
    order_request_failed: 'apiErrors.orderRequestFailed',
    notification_email_failed: 'apiErrors.notificationEmailFailed',
    invalid_filter: 'apiErrors.invalidFilter',
    table_occupied: 'apiErrors.tableOccupied',
    stock_unavailable: 'apiErrors.stockUnavailable',
    delivery_route_unavailable: 'apiErrors.deliveryRouteUnavailable',
    recommendation_unavailable: 'menuRecommend.errorUnavailable',
    translation_unavailable: 'adminDish.translationUnavailable',
    dish_name_duplicate: 'adminDish.nameDuplicate',
    dish_not_found: 'apiErrors.orderRequestFailed',
    rate_limited: 'apiErrors.serverError',
    admin_forbidden: 'apiErrors.serverError',
    recipe_preview_unavailable: 'adminDish.aiUnavailable',
    avatar_invalid_image: 'avatarReview.invalidImage',
    avatar_image_rejected: 'avatarReview.rejected',
    avatar_review_unavailable: 'avatarReview.unavailable',
};

// Add token to request if exists
axiosInstance.interceptors.request.use((config) => {
    const token = sessionStorage.getItem('auth_token');
    if (config.expectedAuthToken !== undefined && config.expectedAuthToken !== token) {
        throw new axios.CanceledError('The signed-in account changed.');
    }
    if (token) {
        config.headers.Authorization = `Bearer ${token}`;
    }
    config.headers['Accept-Language'] = document.documentElement.lang === 'en' ? 'en' : 'vi';
    return config;
});

// Handle response errors
axiosInstance.interceptors.response.use(
    (response) => response,
    (error) => {
        const url = error.config?.url || '';
        const isAuthForm = url.includes('/login') || url.includes('/register');
        const errorCode = error.response?.data?.code;
        const translationKey = API_ERROR_KEYS[errorCode];
        if (translationKey && error.response?.data && typeof error.response.data === 'object') {
            error.response.data.message = i18n.t(translationKey);
        } else if (error.response?.data && typeof error.response.data === 'object') {
            const message = error.response.data.message;
            if (typeof message === 'string' && message !== '') {
                const legacyTranslation = i18n.t(message, {
                    ns: 'legacy',
                    keySeparator: false,
                    defaultValue: message,
                });
                if (legacyTranslation !== message) {
                    error.response.data.message = legacyTranslation;
                } else if ((error.response.status || 0) >= 500) {
                    error.response.data.message = i18n.t('apiErrors.serverError');
                }
            }
        }
        const token = sessionStorage.getItem('auth_token');
        if (error.response?.status === 401 && !isAuthForm && token
            && error.config?.headers?.Authorization === `Bearer ${token}`) {
            // Token đã bị thu hồi (đăng nhập/đăng xuất ở nơi khác): báo cho useAuth hiện modal
            window.dispatchEvent(new Event('session-kicked'));
        }
        return Promise.reject(error);
    }
);

// Auth API
export const authAPI = {
    register: (data) => axiosInstance.post('/register', data),
    login: (username, password) => axiosInstance.post('/login', { username, password }),
    logout: () => axiosInstance.post('/logout'),
    sendResetOtp: (email) => axiosInstance.post('/forgot-password/send-otp', { email }),
    verifyResetOtp: (email, otp) => axiosInstance.post('/forgot-password/verify-otp', { email, otp }),
    resetPassword: (data) => axiosInstance.post('/forgot-password/reset', data),
};

// User API
export const userAPI = {
    getProfile: () => axiosInstance.get('/user'),
    // Dùng cho polling kiểm tra phiên còn sống (401 => interceptor phát 'session-kicked')
    checkAccountAlive: () => axiosInstance.get('/user'),
    updateProfile: (data) => axiosInstance.put('/user', data),
    changePassword: (data) => axiosInstance.post('/user/change-password', data),
    reviewAvatar: (formData) =>
        axiosInstance.post('/user/avatar/review', formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
        }),
    uploadAvatar: (formData) =>
        axiosInstance.post('/user/avatar', formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
        }),
    updatePreferredLanguage: (language) => axiosInstance.put('/user/language', { language }),
};

export const notificationAPI = {
    getAll: (params) => axiosInstance.get('/notifications', { params }),
    markRead: (id) => axiosInstance.patch(`/notifications/${id}/read`),
    markAllRead: () => axiosInstance.post('/notifications/read-all'),
    getPreferences: () => axiosInstance.get('/notification-preferences'),
    updatePreferences: (preferences) => axiosInstance.put('/notification-preferences', { preferences }),
};

// Bills API
export const billAPI = {
    create: (data) => axiosInstance.post('/bills', data),
    exportPdf: (billId) =>
        axiosInstance.get(`/bills/${billId}/export-pdf`, { responseType: 'blob' }),
};

// User order history (session cart / Blade checkout flow)
export const myBillsAPI = {
    getAll: (filters = {}) => axiosInstance.get('/my-bills', { params: filters }),
};

/** @returns {Array} list from API response */
export const extractListData = (response) => {
    const payload = response?.data;
    if (Array.isArray(payload?.data)) return payload.data;
    if (Array.isArray(payload)) return payload;
    return [];
};

// Orders API
export const orderAPI = {
    create: (data) => axiosInstance.post('/orders', data),
    delete: (id) => axiosInstance.delete(`/orders/${id}`),
};

// Deliveries API
export const deliveryAPI = {
    confirmReceived: (id) => axiosInstance.post(`/deliveries/${id}/confirm-received`),
    getCourierBoard: () => axiosInstance.get('/courier/deliveries'),
    claim: (id) => axiosInstance.post(`/courier/deliveries/${id}/claim`),
    arrived: (id) => axiosInstance.post(`/courier/deliveries/${id}/arrived`),
};

export const refundAPI = {
    mine: (params = {}) => axiosInstance.get('/refunds', { params }),
    request: (orderId, data = {}) => axiosInstance.post(`/orders/${orderId}/refund-request`, data),
    confirmReceived: (refundId) => axiosInstance.post(`/refunds/${refundId}/received`),
};

export const bookingDeliveryTransferAPI = {
    request: (data) => axiosInstance.post('/booking-delivery-transfers', data),
    review: (id, data) => axiosInstance.post(`/booking-delivery-transfers/${id}/review`, data),
};

// Dishes API (public - chỉ trả về món đang bán, is_active = true)
export const dishAPI = {
    getAll: (filters = {}) =>
        axiosInstance.get('/dishes', { params: filters }),
    getById: (id) => axiosInstance.get(`/dishes/${id}`),
    getDetail: (id) => axiosInstance.get(`/dish-details/${id}`),
    getDishTypes: () => axiosInstance.get('/dish-types'),
};

// Recommendations API (one to three currently available favorite dishes)
export const recommendationAPI = {
    getRecommendations: (favoriteDishIds) => axiosInstance.post('/recommendations', { favorite_dish_ids: favoriteDishIds }),
};

// Dish ratings
export const ratingAPI = {
    getMonthlyDishes: () => axiosInstance.get('/ratings/eligible-dishes'),
    getByDish: (id, page = 1) => axiosInstance.get(`/ratings/dish/${id}`, { params: { page } }),
    submit: (data) => axiosInstance.post('/ratings', data),
};

// Server time API (public)
export const serverTimeAPI = {
    get: () => axiosInstance.get('/server-time'),
};

// Promotions API
export const promotionAPI = {
    getAll: () => axiosInstance.get('/sale-off-events'),
    getById: (id) => axiosInstance.get(`/sale-off-events/${id}`),
    // Dùng ở màn thanh toán để hỏi "hiện có sự kiện giảm giá nào đang diễn ra không"
    getActive: () => axiosInstance.get('/sale-off-events', { params: { active_only: 1 } }),
};

export const publicTableAvailabilityAPI = {
    getOccupied: (data) => axiosInstance.post('/booking-tables/availability', data),
};

// Admin - Sale Off Events API
export const adminSaleOffAPI = {
    getAll: (filters = {}) => axiosInstance.get('/admin/sale-off-events', { params: filters }),
    create: (data) => axiosInstance.post('/admin/sale-off-events', data),
    update: (id, data) => axiosInstance.put(`/admin/sale-off-events/${id}`, data),
    delete: (id) => axiosInstance.delete(`/admin/sale-off-events/${id}`),
};

// Cart API: kiểm tra nguyên liệu cộng dồn của cả giỏ (tối đa 50 mỗi nguyên liệu)
export const cartAPI = {
    checkIngredients: (items) => axiosInstance.post('/cart/check-ingredients', { items }),
};

// Shipping preview API (public)
export const shippingAPI = {
    preview: (address, preferredTime = null, portionCount = 0) => axiosInstance.post('/deliveries/preview-shipping', { address, preferred_delivery_time: preferredTime, portion_count: portionCount }),
    previewByCoordinates: (lat, lng, preferredTime = null, portionCount = 0) => axiosInstance.post('/deliveries/preview-shipping-by-coordinates', { lat, lng, preferred_delivery_time: preferredTime, portion_count: portionCount }),
    previewSchedule: (durationMinutes, preferredTime = null, portionCount = 0) => axiosInstance.post('/deliveries/preview-schedule', { duration_minutes: durationMinutes, preferred_delivery_time: preferredTime, portion_count: portionCount }),
};

// Admin APIs
export const adminAPI = {
    kitchen: {
        getQueue: () => axiosInstance.get('/admin/kitchen-orders'),
        dispatchAll: () => axiosInstance.post('/admin/kitchen-orders/dispatch'),
    },
    dashboard: {
        summary: () => axiosInstance.get('/admin/dashboard/summary'),
        financialSummary: () => axiosInstance.get('/admin/dashboard/financial-summary'),
        daily: (filters = {}) => axiosInstance.get('/admin/dashboard/daily', { params: filters }),
        monthly: (filters = {}) => axiosInstance.get('/admin/dashboard/monthly', { params: filters }),
        topMonths: (filters = {}) => axiosInstance.get('/admin/dashboard/top-months', { params: filters }),
        grossProfitMonthly: (filters = {}) => axiosInstance.get('/admin/dashboard/gross-profit-monthly', { params: filters }),
        dishTrend: (filters = {}) => axiosInstance.get('/admin/dashboard/dish-trend', { params: filters }),
        dishRatingTrend: (filters = {}) => axiosInstance.get('/admin/dashboard/dish-rating-trend', { params: filters }),
        dishRanking: (filters = {}) => axiosInstance.get('/admin/dashboard/dish-ranking', { params: filters }),
        peakHours: (filters = {}) => axiosInstance.get('/admin/dashboard/peak-hours', { params: filters }),
        topUsers: (filters = {}) => axiosInstance.get('/admin/dashboard/top-users', { params: filters }),
        holidays: (filters = {}) => axiosInstance.get('/admin/dashboard/holidays', { params: filters }),
    },
    bills: {
        exportPdf: (id) =>
            axiosInstance.get(`/admin/bills/${id}/export-pdf`, { responseType: 'blob' }),
    },
    bookings: {
        getAll: (filters = {}) =>
            axiosInstance.get('/admin/bookings', { params: filters }),
        getStats: (filters = {}) =>
            axiosInstance.get('/admin/bookings/stats', { params: filters }),
        workflow: (id, action, extra = {}) => axiosInstance.post(`/admin/bookings/${id}/workflow`, { action, ...extra }),
        reviewTransfer: (id, action, reason = undefined) => axiosInstance.post(`/booking-delivery-transfers/${id}/review`, { action, reason }),
        transferQueue: (filters = {}) => axiosInstance.get('/admin/booking-delivery-transfers', { params: filters }),
    },
    deliveries: {
        getAll: (filters = {}) =>
            axiosInstance.get('/admin/deliveries', { params: filters }),
        getDispatchQueue: () => axiosInstance.get('/admin/deliveries/dispatch-queue'),
        getStats: (filters = {}) =>
            axiosInstance.get('/admin/deliveries/stats', { params: filters }),
        workflow: (id, action, extra = {}) => axiosInstance.post(`/admin/deliveries/${id}/workflow`, { action, ...extra }),
        dispatchAllToCouriers: () => axiosInstance.post('/admin/deliveries/dispatch-all'),
    },
    refunds: {
        rejectionResult: (id) => axiosInstance.get(`/admin/refunds/${id}/rejection-result`),
        getAll: (filters = {}) => axiosInstance.get('/admin/refunds', { params: filters }),
        approveCancellation: (id) => axiosInstance.post(`/admin/refunds/${id}/approve-cancellation`),
        processing: (id) => axiosInstance.post(`/admin/refunds/${id}/processing`),
        complete: (id) => axiosInstance.post(`/admin/refunds/${id}/complete`),
        fail: (id, failureReason) => axiosInstance.post(`/admin/refunds/${id}/fail`, { failure_reason: failureReason }),
    },
    dishes: {
        // Lấy TOÀN BỘ món (kể cả đã ẩn) - chỉ dùng cho trang quản lý admin
        getAll: () => axiosInstance.get('/admin/dishes'),
        saveRecipeDraft: (data) => axiosInstance.post('/admin/dish-recipe-drafts', data, {
            headers: { 'Content-Type': 'multipart/form-data' },
        }),
        latestRecipeDraft: (id) => axiosInstance.get(`/admin/dishes/${id}/recipe-drafts/latest`),
        publishRecipeDraft: (id, version) => axiosInstance.post(`/admin/dishes/${id}/recipe-drafts/${version}/publish`),
        analyzeIngredients: (formData) =>
            axiosInstance.post('/admin/dishes/analyze-ingredients', formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            }),
        confirmIngredients: (ingredients, dishId = null, language = 'vi', fixedCostPerServing) =>
            axiosInstance.post('/admin/dishes/confirm-ingredients', {
                ingredients,
                language,
                fixed_cost_per_serving: fixedCostPerServing,
                ...(dishId ? { dish_id: dishId } : {}),
            }),
        discardConfirmedIngredients: (ingredientIds) =>
            axiosInstance.post('/admin/dishes/discard-confirmed-ingredients', {
                ingredient_ids: ingredientIds,
            }),
        previewRecipe: (data) => axiosInstance.post('/admin/dishes/preview-recipe', data),
        previewTieredRecipe: (data) => axiosInstance.post('/admin/dishes/preview-tiered-recipe', data),
        create: (formData) =>
            axiosInstance.post('/admin/dishes', formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            }),
        update: (id, formData) =>
            axiosInstance.post(`/admin/dishes/${id}`, formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            }),
        // Ẩn / hiện món khỏi danh sách bán (không xóa dữ liệu)
        toggleStatus: (id) => axiosInstance.post(`/admin/dishes/${id}/toggle-status`),
        // Xóa vĩnh viễn - backend sẽ từ chối nếu món đã từng được đặt hàng
        delete: (id) => axiosInstance.delete(`/admin/dishes/${id}`),
    },
    ratings: {
        // Thống kê sao trung bình + số lượt đánh giá của mọi món
        getStats: () => axiosInstance.get('/admin/ratings/stats'),
        // Đánh giá của 1 món, phân trang 10 cái/lần (page = 1, 2, 3...)
        getByDish: (dishId, page = 1) =>
            axiosInstance.get(`/admin/ratings/dish/${dishId}`, { params: { page } }),
    },
    users: {
        getAll: (filters = {}) =>
            axiosInstance.get('/admin/users', { params: filters }),
        getStats: () =>
            axiosInstance.get('/admin/users/stats'),
        lock: (id, amount, unit) =>
            axiosInstance.post(`/admin/users/${id}/lock`, { amount, unit }),
        unlock: (id) =>
            axiosInstance.post(`/admin/users/${id}/unlock`),
        sendLockMail: (id) =>
            axiosInstance.post(`/admin/users/${id}/send-lock-mail`),
        sendUnlockMail: (id) =>
            axiosInstance.post(`/admin/users/${id}/send-unlock-mail`),
        updateOrderTaskPermissions: (id, permissions) =>
            axiosInstance.put(`/admin/users/${id}/order-task-permissions`, { permissions }),
        getOrderCouriers: () => axiosInstance.get('/admin/order-task-couriers'),
    },
};

export const kitchenAPI = {
    getOrders: () => axiosInstance.get('/kitchen/orders'),
    acceptAll: () => axiosInstance.post('/kitchen/orders/accept-all'),
    markItemPrepared: (orderId, itemId) => axiosInstance.post(`/kitchen/orders/${orderId}/items/${itemId}/prepared`),
    completeOrder: (orderId) => axiosInstance.post(`/kitchen/orders/${orderId}/complete`),
};

// Aliases used by page components (defined after underlying APIs)
export const billService = {
    getBills: (filters) => myBillsAPI.getAll(filters),
    storeBill: (data) => billAPI.create(data),
    exportPdf: (billId) => billAPI.exportPdf(billId),
};

export const orderService = {
    storeOrder: (data) => orderAPI.create(data),
    deleteOrder: (orderId) => orderAPI.delete(orderId),
};

export const bookingService = {
    getBookings: () => myBillsAPI.getAll({ order_type: 'booking_table' }),
    checkOverlap: (data) => axiosInstance.post('/booking-tables/check-overlap', data),
    getOccupiedTables: (data) => axiosInstance.post('/booking-tables/occupied', data),
    modifyBooking: (data) => axiosInstance.post('/booking-tables/modify', data),
    presence: (orderId, action) => axiosInstance.post(`/booking-tables/${orderId}/presence`, { action }),
};

export const deliveryService = {
    getDeliveries: () => myBillsAPI.getAll({ order_type: 'delivery' }),
    previewModify: (id, data) => axiosInstance.post(`/deliveries/${id}/preview-modify`, data),
    modifyDelivery: (id, data) => axiosInstance.post(`/deliveries/${id}/modify`, data),
};

export const vnpayAPI = {
    createPaymentUrl: (data) => axiosInstance.post('/vnpay/create-payment-url', data),
};

export const vnpayService = {
    createPaymentUrl: (data) => vnpayAPI.createPaymentUrl(data),
};

export default axiosInstance;

export const dishProposalAPI = {
    list: () => axiosInstance.get('/dish-proposals'),
    detail: id => axiosInstance.get(`/dish-proposals/${id}`),
    claim: () => axiosInstance.post('/dish-proposals/claim'),
    propose: data => axiosInstance.post('/dish-proposals', data, { headers: { 'Content-Type': 'multipart/form-data' } }),
    analyze: data => axiosInstance.post('/dish-proposals/analyze', data, { headers: { 'Content-Type': 'multipart/form-data' } }),
    confirmIngredients: (ingredients, language, draftToken) => axiosInstance.post('/dish-proposals/confirm-ingredients', { ingredients, language, draft_token: draftToken }),
    discardIngredients: ids => axiosInstance.post('/dish-proposals/discard-ingredients', { ingredient_ids: ids }),
    previewRecipe: data => axiosInstance.post('/dish-proposals/preview-recipe', data),
    vote: (id, quantity = 1) => axiosInstance.post(`/dish-proposals/${id}/vote`, { quantity }),
};

export const adminDishSuggestionAPI = {
    list: () => axiosInstance.get('/admin/dish-suggestions'),
    image: (id, version) => axiosInstance.get(`/admin/dish-suggestions/${id}/image`, {
        responseType: 'blob',
        params: { v: version },
    }),
    decide: (id, data) => axiosInstance.post(`/admin/dish-suggestions/${id}/decision`, data),
    leaders: () => axiosInstance.get('/admin/dashboard/dish-proposal-votes'),
    claimWinner: () => axiosInstance.post('/admin/dashboard/dish-proposal-votes/claim-winner'),
};

export const restaurantAPI = {
    get: () => axiosInstance.get('/restaurant-gallery'),
    getPublicSpace: () => axiosInstance.get('/restaurant-gallery/space'),
    createType: (data) => axiosInstance.post('/admin/restaurant/table-types', data, { headers: { 'Content-Type': 'multipart/form-data' } }),
    updateType: (id, data) => {
        data.set('_method', 'PUT');
        return axiosInstance.post(`/admin/restaurant/table-types/${id}`, data, { headers: { 'Content-Type': 'multipart/form-data' } });
    },
    deleteType: (id) => axiosInstance.delete(`/admin/restaurant/table-types/${id}`),
    createTable: (data) => axiosInstance.post('/admin/restaurant/tables', data),
    updateTable: (number, data) => axiosInstance.put(`/admin/restaurant/tables/${number}`, data),
    updateZone: (floor, zone, data) => axiosInstance.put(`/admin/restaurant/table-zones/${floor}/${encodeURIComponent(zone)}`, data),
    deactivateTables: (table_numbers) => axiosInstance.delete('/admin/restaurant/tables', { data: { table_numbers } }),
    upload: (data) => axiosInstance.post('/admin/restaurant/photos', data, { headers: { 'Content-Type': 'multipart/form-data' } }),
    updatePhoto: (id, data) => {
        if (data instanceof FormData) {
            data.set('_method', 'PUT');
            return axiosInstance.post(`/admin/restaurant/photos/${id}`, data, { headers: { 'Content-Type': 'multipart/form-data' } });
        }
        return axiosInstance.put(`/admin/restaurant/photos/${id}`, data);
    },
    deletePhoto: (id) => axiosInstance.delete(`/admin/restaurant/photos/${id}`),
};

export const seatingAPI = {
    review: (data, config) => axiosInstance.post('/booking-tables/seating/review', data, config),
    suggest: (data) => axiosInstance.post('/booking-tables/seating/suggestions', data),
};
