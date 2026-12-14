<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\VnpayController;
use App\Http\Controllers\ChatbotController;
/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

Route::get('/chatbot/image/{message}', [ChatbotController::class, 'showImage'])->middleware('signed')->name('chatbot.image');

// Authentication (Public)
Route::post('/register', [\App\Http\Controllers\AuthController::class, 'register']);

// Server time (public) - dùng để đồng bộ giờ client với server, tránh sai lệch đồng hồ máy khách
Route::get('/server-time', function () {
    return response()->json(['now' => now()->toIso8601String()]);
});

Route::post('/login', [\App\Http\Controllers\AuthController::class, 'login']);
// Quên mật khẩu (OTP qua email): public, throttle theo IP
Route::post('/forgot-password/send-otp', [\App\Http\Controllers\AuthController::class, 'sendResetOtp'])->middleware('throttle:5,1');
Route::post('/forgot-password/verify-otp', [\App\Http\Controllers\AuthController::class, 'verifyResetOtp'])->middleware('throttle:10,1');
Route::post('/forgot-password/reset', [\App\Http\Controllers\AuthController::class, 'resetPassword'])->middleware('throttle:10,1');

// Public API - Dishes & Menu
Route::get('/restaurant-gallery/space', [\App\Http\Controllers\RestaurantGalleryController::class, 'spacePhotos']);
Route::get('/restaurant-gallery/photos/{photo}/image', [\App\Http\Controllers\RestaurantGalleryController::class, 'image'])->name('restaurant-gallery.image');
Route::get('/dishes', [\App\Http\Controllers\DishController::class, 'index']);
Route::get('/dishes/{id}', [\App\Http\Controllers\DishController::class, 'show']);
Route::get('/dish-types', [\App\Http\Controllers\DishTypeController::class, 'index']);
Route::post('/recommendations', [\App\Http\Controllers\RecommendationController::class, 'index']);

// Public API - Preview shipping distance/duration/fee based on address (used before creating delivery order)
Route::post('/deliveries/preview-shipping', [\App\Http\Controllers\DeliveryController::class, 'previewShipping']);
Route::post('/deliveries/preview-shipping-by-coordinates', [\App\Http\Controllers\DeliveryController::class, 'previewShippingByCoordinates']);
Route::post('/deliveries/preview-schedule', [\App\Http\Controllers\DeliveryController::class, 'previewSchedule']);

// Protected Routes (Require Auth)
Route::middleware(['auth:sanctum', 'locked'])->group(function () {
    Route::get('/restaurant-gallery', [\App\Http\Controllers\RestaurantGalleryController::class, 'index']);
    Route::post('/booking-tables/availability', [\App\Http\Controllers\BookingTableController::class, 'getPublicOccupiedTables'])->middleware('throttle:60,1');
    Route::get('/sale-off-events', [\App\Http\Controllers\SaleOffEventController::class, 'index']);
    Route::get('/sale-off-events/{id}', [\App\Http\Controllers\SaleOffEventController::class, 'show']);
    // Chi tiết món ăn chỉ dành cho người dùng đã đăng nhập
    Route::get('/dish-details/{id}', [\App\Http\Controllers\DishController::class, 'show']);

    // User Profile
    Route::get('/user', [\App\Http\Controllers\UserController::class, 'profile']);
    Route::get('/notifications', [\App\Http\Controllers\UserNotificationController::class, 'index']);
    Route::patch('/notifications/{notificationId}/read', [\App\Http\Controllers\UserNotificationController::class, 'markRead']);
    Route::post('/notifications/read-all', [\App\Http\Controllers\UserNotificationController::class, 'markAllRead']);
    Route::get('/notification-preferences', [\App\Http\Controllers\UserNotificationController::class, 'preferences']);
    Route::put('/notification-preferences', [\App\Http\Controllers\UserNotificationController::class, 'updatePreferences']);
    Route::get('/my-bills', [\App\Http\Controllers\OrderController::class, 'myBillsJson']);
    Route::get('/refunds', [\App\Http\Controllers\RefundController::class, 'mine']);
    Route::post('/orders/{order}/refund-request', [\App\Http\Controllers\RefundController::class, 'requestCancellation']);
    Route::post('/refunds/{refund}/received', [\App\Http\Controllers\RefundController::class, 'confirmReceived']);
    Route::put('/user', [\App\Http\Controllers\UserController::class, 'updateProfile']);
    Route::put('/user/language', [\App\Http\Controllers\UserController::class, 'updatePreferredLanguage']);
    Route::post('/user/avatar/review', [\App\Http\Controllers\UserController::class, 'reviewAvatar'])->middleware('throttle:10,1');
    Route::post('/user/avatar', [\App\Http\Controllers\UserController::class, 'uploadAvatar'])->middleware('throttle:10,1');
    Route::post('/logout', [\App\Http\Controllers\AuthController::class, 'logout']);

    // Bills (Booking & Delivery)
    Route::apiResource('bills', \App\Http\Controllers\BillController::class)->only(['store']);
    Route::get('bills/{bill}/export-pdf', [\App\Http\Controllers\BillController::class, 'exportPDF']);

    // Orders
    Route::apiResource('orders', \App\Http\Controllers\OrderController::class)->only(['store', 'destroy']);
    Route::post('cart/check-ingredients', [\App\Http\Controllers\OrderController::class, 'checkCartIngredients']);

    // Deliveries
    Route::post('deliveries/{deliveryId}/confirm-received', [\App\Http\Controllers\DeliveryReceiptController::class, 'confirmReceived']);
    Route::get('courier/deliveries', [\App\Http\Controllers\CourierDeliveryController::class, 'index']);
    Route::post('courier/deliveries/{deliveryId}/claim', [\App\Http\Controllers\CourierDeliveryController::class, 'claim']);
    Route::post('courier/deliveries/{deliveryId}/arrived', [\App\Http\Controllers\CourierDeliveryController::class, 'arrived']);
    Route::post('deliveries/{delivery}/preview-modify', [\App\Http\Controllers\DeliveryController::class, 'previewModify']);
    Route::post('deliveries/{delivery}/modify', [\App\Http\Controllers\DeliveryController::class, 'modify']);

    // Booking Tables
    Route::post('booking-tables/check-overlap', [\App\Http\Controllers\BookingTableController::class, 'checkMultiOverlap']);
    Route::post('booking-tables/seating/suggestions', [\App\Http\Controllers\SeatingController::class, 'suggestions'])->middleware('throttle:30,1');
    Route::post('booking-tables/seating/review', [\App\Http\Controllers\SeatingController::class, 'review'])->middleware('throttle:30,1');
    Route::post('booking-tables/occupied', [\App\Http\Controllers\BookingTableController::class, 'getOccupiedTables']);
    Route::post('booking-tables/modify', [\App\Http\Controllers\BookingTableController::class, 'modify']);
    Route::post('booking-tables/{orderId}/presence', [\App\Http\Controllers\BookingTableController::class, 'customerPresence']);

    // VNPay checkout requires login. Refunds are handled through the request/admin workflow.
    Route::post('vnpay/create-payment-url', [VnpayController::class, 'createPaymentUrl']);

    //Password
    Route::post('/user/change-password', [\App\Http\Controllers\UserController::class, 'changePassword']);

    //Chatbot
    Route::get('/chatbot/session', [ChatbotController::class, 'getSession']);
    Route::post('/chatbot/interact', [ChatbotController::class, 'interact']);
    Route::post('/chatbot/invoices/{bill}', [ChatbotController::class, 'saveInvoice']);
    Route::post('/chatbot/images', [ChatbotController::class, 'uploadImage']);
    Route::get('/chatbot/images', [ChatbotController::class, 'imagesByDate']);
    Route::delete('/chatbot/images', [ChatbotController::class, 'deleteImages']);
    Route::get('/chatbot/chat-days', [ChatbotController::class, 'chatDays']);
    Route::get('/chatbot/messages-by-date', [ChatbotController::class, 'messagesByDate']);
    Route::delete('/chatbot/messages-by-date', [ChatbotController::class, 'deleteMessagesByDate']);
    Route::get('/chatbot/moderation-status', [ChatbotController::class, 'moderationStatus']);

    // Dish ratings and dish proposals/voting
    Route::get('/ratings/eligible-dishes', [\App\Http\Controllers\RatingController::class, 'eligibleDishes']);
    Route::get('/ratings/dish/{dishId}', [\App\Http\Controllers\RatingController::class, 'byDish']);
    Route::post('/ratings', [\App\Http\Controllers\RatingController::class, 'store']);
    Route::get('/dish-proposals', [\App\Http\Controllers\DishProposalController::class, 'index']);
    Route::post('/dish-proposals/claim', [\App\Http\Controllers\DishProposalController::class, 'claim']);
    Route::post('/dish-proposals', [\App\Http\Controllers\DishProposalController::class, 'propose']);
    Route::post('/dish-proposals/analyze', [\App\Http\Controllers\DishProposalController::class, 'analyze']);
    Route::post('/dish-proposals/confirm-ingredients', [\App\Http\Controllers\DishProposalController::class, 'confirmIngredients']);
    Route::post('/dish-proposals/discard-ingredients', [\App\Http\Controllers\DishProposalController::class, 'discardIngredients']);
    Route::post('/dish-proposals/preview-recipe', [\App\Http\Controllers\DishProposalController::class, 'previewRecipe']);
    Route::post('/dish-proposals/{proposalId}/vote', [\App\Http\Controllers\DishProposalController::class, 'vote']);
    Route::get('/dish-proposals/{proposalId}', [\App\Http\Controllers\DishProposalController::class, 'proposalDetail']);

    // Staff task actions authorize by per-user kitchen/dispatch/courier permissions.
    Route::post('admin/bookings/{orderId}/workflow', [\App\Http\Controllers\Admin\OrderWorkflowController::class, 'booking']);
    Route::post('admin/deliveries/{deliveryId}/workflow', [\App\Http\Controllers\Admin\OrderWorkflowController::class, 'delivery']);
    Route::get('admin/kitchen-orders', [\App\Http\Controllers\KitchenOrderController::class, 'adminQueue']);
    Route::post('admin/kitchen-orders/dispatch', [\App\Http\Controllers\KitchenOrderController::class, 'dispatchAll']);
    Route::get('kitchen/orders', [\App\Http\Controllers\KitchenOrderController::class, 'kitchenQueue']);
    Route::post('kitchen/orders/accept-all', [\App\Http\Controllers\KitchenOrderController::class, 'acceptAll']);
    Route::post('kitchen/orders/{orderId}/items/{itemId}/prepared', [\App\Http\Controllers\KitchenOrderController::class, 'markItemPrepared']);
    Route::post('kitchen/orders/{orderId}/complete', [\App\Http\Controllers\KitchenOrderController::class, 'completeOrder']);
    Route::post('booking-delivery-transfers', [\App\Http\Controllers\BookingDeliveryTransferController::class, 'request']);
    Route::post('booking-delivery-transfers/{transferId}/review', [\App\Http\Controllers\BookingDeliveryTransferController::class, 'review']);
    Route::get('admin/booking-delivery-transfers', [\App\Http\Controllers\BookingDeliveryTransferController::class, 'queue']);

});

// Admin Routes
Route::middleware(['auth:sanctum', 'locked', 'admin'])->group(function () {
    Route::post('admin/restaurant/table-types', [\App\Http\Controllers\RestaurantGalleryController::class, 'storeType']);
    Route::put('admin/restaurant/table-types/{type}', [\App\Http\Controllers\RestaurantGalleryController::class, 'updateType']);
    Route::delete('admin/restaurant/table-types/{type}', [\App\Http\Controllers\RestaurantGalleryController::class, 'destroyType']);
    Route::post('admin/restaurant/tables', [\App\Http\Controllers\RestaurantGalleryController::class, 'storeTable']);
    Route::put('admin/restaurant/table-zones/{floor}/{zone}', [\App\Http\Controllers\RestaurantGalleryController::class, 'updateZone']);
    Route::delete('admin/restaurant/tables', [\App\Http\Controllers\RestaurantGalleryController::class, 'deactivateTables']);
    Route::put('admin/restaurant/tables/{table}', [\App\Http\Controllers\RestaurantGalleryController::class, 'updateTable']);
    Route::post('admin/restaurant/photos', [\App\Http\Controllers\RestaurantGalleryController::class, 'store']);
    Route::put('admin/restaurant/photos/{photo}', [\App\Http\Controllers\RestaurantGalleryController::class, 'update']);
    Route::delete('admin/restaurant/photos/{photo}', [\App\Http\Controllers\RestaurantGalleryController::class, 'destroy']);
    // Dashboard
    Route::get('admin/dashboard/summary', [\App\Http\Controllers\Admin\Admin_DashboardController::class, 'summary']);
    Route::get('admin/dashboard/financial-summary', [\App\Http\Controllers\Admin\Admin_DashboardController::class, 'financialSummary']);
    Route::get('admin/refunds/{refund}/rejection-result', [\App\Services\SandboxRejectionCheckout::class, 'result']);
    Route::get('admin/refunds', [\App\Http\Controllers\Admin\Admin_RefundController::class, 'index']);
    Route::post('admin/refunds/{refund}/approve-cancellation', [\App\Http\Controllers\Admin\Admin_RefundController::class, 'approveCancellation']);
    Route::post('admin/refunds/{refund}/processing', [\App\Http\Controllers\Admin\Admin_RefundController::class, 'processing']);
    Route::post('admin/refunds/{refund}/complete', [\App\Http\Controllers\Admin\Admin_RefundController::class, 'complete']);
    Route::post('admin/refunds/{refund}/fail', [\App\Http\Controllers\Admin\Admin_RefundController::class, 'fail']);
    Route::get('admin/dashboard/daily', [\App\Http\Controllers\Admin\Admin_DashboardController::class, 'daily']);
    Route::get('admin/dashboard/monthly', [\App\Http\Controllers\Admin\Admin_DashboardController::class, 'monthly']);
    Route::get('admin/dashboard/top-months', [\App\Http\Controllers\Admin\Admin_DashboardController::class, 'topMonths']);
    Route::get('admin/dashboard/gross-profit-monthly', [\App\Http\Controllers\Admin\Admin_DashboardController::class, 'grossProfitWaterfall']);
    Route::get('admin/dashboard/dish-trend', [\App\Http\Controllers\Admin\Admin_DashboardController::class, 'dishTrend']);
    Route::get('admin/dashboard/dish-rating-trend', [\App\Http\Controllers\Admin\Admin_DashboardController::class, 'dishRatingTrend']);
    Route::get('admin/dashboard/dish-ranking', [\App\Http\Controllers\Admin\Admin_DashboardController::class, 'dishRanking']);
    Route::get('admin/dashboard/peak-hours', [\App\Http\Controllers\Admin\Admin_DashboardController::class, 'peakHours']);
    Route::get('admin/dashboard/top-users', [\App\Http\Controllers\Admin\Admin_DashboardController::class, 'topUsers']);
    Route::get('admin/dashboard/holidays', [\App\Http\Controllers\Admin\Admin_DashboardController::class, 'holidays']);
    Route::get('admin/dashboard/dish-proposal-votes', [\App\Http\Controllers\DishProposalController::class, 'adminLeaders']);
    Route::post('admin/dashboard/dish-proposal-votes/claim-winner', [\App\Http\Controllers\DishProposalController::class, 'adminClaimWinner']);

    // Bills Management
    Route::get('admin/bills/{bill}/export-pdf', [\App\Http\Controllers\BillController::class, 'exportPDFAdmin']);

    // Bookings Management
    Route::get('admin/bookings', [\App\Http\Controllers\Admin\Admin_BookingController::class, 'index']);
    Route::get('admin/bookings/stats', [\App\Http\Controllers\Admin\Admin_BookingController::class, 'stats']);

    // Deliveries Management
    Route::get('admin/deliveries', [\App\Http\Controllers\Admin\Admin_DeliveryController::class, 'index']);
    Route::get('admin/deliveries/dispatch-queue', [\App\Http\Controllers\Admin\Admin_DeliveryController::class, 'dispatchQueue']);
    Route::post('admin/deliveries/dispatch-all', [\App\Http\Controllers\Admin\Admin_DeliveryController::class, 'dispatchAllToCouriers']);
    Route::get('admin/deliveries/stats', [\App\Http\Controllers\Admin\Admin_DeliveryController::class, 'stats']);
    Route::get('admin/order-task-couriers', [\App\Http\Controllers\Admin\Admin_OrderTaskPermissionController::class, 'couriers']);
    Route::put('admin/users/{userId}/order-task-permissions', [\App\Http\Controllers\Admin\Admin_OrderTaskPermissionController::class, 'update']);

    // Stock Management
    Route::get('admin/stocks/documents/lot-codes', [\App\Http\Controllers\Admin\StockDocumentController::class, 'lotCodes']);
    Route::get('admin/stocks/ingredients/{id}/details', [\App\Http\Controllers\Admin\Admin_StockController::class, 'ingredientDetails'])->whereNumber('id');
    Route::post('admin/stocks/documents/preview', [\App\Http\Controllers\Admin\StockDocumentController::class, 'preview']);
    Route::get('admin/stocks/reservations', [\App\Http\Controllers\Admin\StockReportController::class, 'reservations']);
    Route::get('admin/stocks/documents', [\App\Http\Controllers\Admin\StockDocumentController::class, 'index']);
    Route::post('admin/stocks/documents', [\App\Http\Controllers\Admin\StockDocumentController::class, 'store']);
    Route::post('admin/stocks/documents/{id}/transition', [\App\Http\Controllers\Admin\StockDocumentController::class, 'transition']);
    Route::get('admin/stocks/documents/{id}/pdf', [\App\Http\Controllers\Admin\StockDocumentController::class, 'pdf']);
    Route::post('admin/stocks/catalog', [\App\Http\Controllers\Admin\StockCatalogController::class, 'save']);
    Route::post('admin/stocks/catalog/review-name', [\App\Http\Controllers\Admin\StockCatalogController::class, 'reviewName'])->middleware('throttle:30,1');
    Route::put('admin/stocks/catalog/{id}', [\App\Http\Controllers\Admin\StockCatalogController::class, 'save']);
    Route::patch('admin/stocks/catalog/{id}/status', [\App\Http\Controllers\Admin\StockCatalogController::class, 'toggle']);
    Route::get('admin/stocks/reports', [\App\Http\Controllers\Admin\StockReportController::class, 'index']);
    Route::get('admin/stocks/reports/dishes', [\App\Http\Controllers\Admin\StockReportController::class, 'dishes']);
    Route::get('admin/stocks/reports/dishes/{dishId}', [\App\Http\Controllers\Admin\StockReportController::class, 'dishDetails'])->whereNumber('dishId');
    Route::get('admin/stocks/ingredients/by-date', [\App\Http\Controllers\Admin\Admin_StockController::class, 'ingredientsByDate'])->middleware('stock.permission:view');
    Route::get('admin/stocks/ingredients/history', [\App\Http\Controllers\Admin\Admin_StockController::class, 'ingredientHistory'])->middleware('stock.permission:view');
    Route::post('admin/stocks/ingredients/receive', [\App\Http\Controllers\Admin\Admin_StockController::class, 'receive'])->middleware('stock.permission:receive');
    Route::post('admin/stocks/ingredients/issue', [\App\Http\Controllers\Admin\Admin_StockController::class, 'issue'])->middleware('stock.permission:issue');
    Route::post('admin/stocks/ingredients/adjust', [\App\Http\Controllers\Admin\Admin_StockController::class, 'adjust'])->middleware('stock.permission:count');
    Route::put('admin/stocks/ingredients/{ingredientId}/approve', [\App\Http\Controllers\Admin\Admin_StockController::class, 'approveIngredient'])->middleware('stock.permission:approve_ingredients');
    Route::post('admin/stocks/transactions/{transactionId}/reverse', [\App\Http\Controllers\Admin\Admin_StockController::class, 'reverseTransaction'])->middleware('stock.permission:count');
    Route::put('admin/stocks/staff/{userId}/permissions', [\App\Http\Controllers\Admin\Admin_StockController::class, 'updateStaffPermissions']);

    // Users Management
    Route::get('admin/users/stats', [\App\Http\Controllers\Admin\Admin_UserController::class, 'stats']);
    Route::post('admin/users/{user}/lock', [\App\Http\Controllers\Admin\Admin_UserController::class, 'lock']);
    Route::post('admin/users/{user}/unlock', [\App\Http\Controllers\Admin\Admin_UserController::class, 'unlock']);
    Route::post('admin/users/{user}/send-lock-mail', [\App\Http\Controllers\Admin\Admin_UserController::class, 'sendLockMail']);
    Route::post('admin/users/{user}/send-unlock-mail', [\App\Http\Controllers\Admin\Admin_UserController::class, 'sendUnlockMail']);
    Route::get('admin/users', [\App\Http\Controllers\Admin\Admin_UserController::class, 'index']);

    // Dishes Management
    Route::get('admin/dishes/{id}/ingredient-stock', [\App\Http\Controllers\Admin\Admin_StockController::class, 'dishIngredientStock'])->whereNumber('id')->middleware('stock.permission:view');
    Route::get('admin/dishes', [\App\Http\Controllers\DishController::class, 'adminIndex']);
    Route::post('admin/dishes/analyze-ingredients', [\App\Http\Controllers\DishController::class, 'analyzeIngredients']);
    Route::post('admin/dishes/confirm-ingredients', [\App\Http\Controllers\DishController::class, 'confirmIngredients']);
    Route::post('admin/dishes/discard-confirmed-ingredients', [\App\Http\Controllers\DishController::class, 'discardConfirmedIngredients']);
    Route::post('admin/dishes/preview-recipe', [\App\Http\Controllers\DishController::class, 'previewDishRecipe']);
    Route::post('admin/dishes/recipe-budget', [\App\Http\Controllers\DishController::class, 'checkRecipeBudget']);
    Route::post('admin/dishes/preview-tiered-recipe', [\App\Http\Controllers\DishController::class, 'previewTieredDishRecipe']);
    Route::post('admin/dish-recipe-drafts', [\App\Http\Controllers\DishController::class, 'saveRecipeDraft']);
    Route::post('admin/dishes', [\App\Http\Controllers\DishController::class, 'addDish']);
    Route::post('admin/dishes/{id}', [\App\Http\Controllers\DishController::class, 'updateDish']);
    Route::post('admin/dishes/{id}/toggle-status', [\App\Http\Controllers\DishController::class, 'toggleStatus']);
    Route::post('admin/dishes/{id}/recipe-drafts', [\App\Http\Controllers\DishController::class, 'saveRecipeDraft']);
    Route::get('admin/dishes/{id}/recipe-drafts/latest', [\App\Http\Controllers\DishController::class, 'latestRecipeDraft']);
    Route::post('admin/dishes/{id}/recipe-drafts/{version}/publish', [\App\Http\Controllers\DishController::class, 'publishRecipeDraft']);
    Route::delete('admin/dishes/{id}', [\App\Http\Controllers\DishController::class, 'deleteDish']);

    // Ratings Management (xem đánh giá của khách theo món)
    Route::get('admin/ratings/stats', [\App\Http\Controllers\Admin\Admin_RatingController::class, 'stats']);
    Route::get('admin/ratings/dish/{dishId}', [\App\Http\Controllers\Admin\Admin_RatingController::class, 'byDish']);
    Route::get('admin/dish-suggestions', [\App\Http\Controllers\DishProposalController::class, 'adminIndex']);
    Route::get('admin/dish-suggestions/{id}/image', [\App\Http\Controllers\DishProposalController::class, 'adminImage']);
    Route::post('admin/dish-suggestions/{id}/decision', [\App\Http\Controllers\DishProposalController::class, 'adminDecide']);

    // Promotions
    Route::apiResource('admin/sale-off-events', \App\Http\Controllers\Admin\Admin_SaleOffEventController::class);
});

Route::get('/vnpay/ipn', [VnpayController::class, 'vnpayIpn']);
