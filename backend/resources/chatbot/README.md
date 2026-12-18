# Kiến thức chatbot phía khách

Đối chiếu frontend và backend đến ngày 14/12/2026. Chỉ mô tả hành vi khách thực sự làm được, không cấp hướng dẫn quản trị cho mô hình.

## Cấu trúc

- `website_knowledge.txt`: hiểu mục đích, giữ ngữ cảnh, cách hỏi lại, giới hạn thông tin và giọng tư vấn.
- `customer_layout.txt`: thứ tự các vùng, mục cha, nút, hộp và đường đi trên desktop/mobile. Không được coi bản đồ là ảnh chụp hiện tại.
- `customer_rules.txt`: điều kiện, hạn mức, trạng thái và kết quả thao tác. Giá trị `{{...}}` lấy từ các hằng số backend qua `CustomerWebsiteKnowledge`.
- `script_nodes.json`: nguồn kịch bản chung frontend/backend cho các lượt bấm nút. Cập nhật cả phần này nếu vị trí thao tác trong kịch bản thay đổi.
- `CustomerWebsiteKnowledge::PAGE_TOPICS`: các trang được hỗ trợ và nhóm quy định cần nhấn mạnh. Mọi lượt tư vấn vẫn nhận đầy đủ kiến thức để hiểu yêu cầu đổi trang/chủ đề; chỉ mục không phân loại ý định bằng từ khóa và không trả lời cố định.

Không query tài khoản, tồn kho, giá hoặc trạng thái đơn khi dựng kiến thức. Những dữ liệu riêng chỉ được dùng nếu luồng chat cung cấp đúng quyền; các tài liệu không chứng minh giá trị hiện tại.

## Bảng đối chiếu nguồn

Các đường dẫn trong bảng tương đối so với gốc repository. Kiểm tra cả handlers, điều kiện hiển thị nút và nhánh từ chối của backend; không suy khả năng chỉ từ tên trang hoặc comment.

| Trang / nhóm | Frontend | Backend / quy định đã rà |
| --- | --- | --- |
| Chatbot: trả lời nhiều ý trong tin chữ | `components/Chatbot/ChatbotWidget.jsx` hiển thị `reply_parts` thành các bong bóng riêng, giữ các bước của cùng một ý trong một bong bóng | `ChatbotController::interact` lưu từng phần; `GeminiChatbotService::answerFreeform` yêu cầu các phần theo thứ tự; ba tệp kiến thức đồng bộ quy tắc trình bày. Không đổi route, PAGE_TOPICS hoặc script_nodes.json. |
| Routes, khung chung, truy cập | `frontend/src/App.jsx`, `components/Layout.jsx`, `Navbar.jsx`, `ProtectedRoute.jsx`, `SessionEndedModal.jsx`, `hooks/useApi.js` | `backend/routes/api.php`, `AuthController`, middleware locked, `User::isLocked` |
| `/` Trang chủ | `pages/Home/HomeApp.jsx`, `components/Footer.jsx` | `DishController::index`, `DishRankingService`; có banner không gian và bestseller; lịch sự kiện ở `/updates` |
| `/login` đăng nhập/đăng ký | `pages/Auth/LoginPage.jsx` | `AuthController::login/register/logout`, Google/Facebook auth; giới hạn đăng ký, duy nhất phiên đăng nhập |
| `/forgot-password` | `pages/Auth/ForgotPasswordPage.jsx` | `AuthController::sendResetOtp/verifyResetOtp/resetPassword`, `PasswordResetOtp`; hạn mã/gửi lại, số lần sai, khóa OTP khác khóa tài khoản |
| Rà phạm vi thực đơn phía khách (14/12/2026) | `pages/Menu/MenuPage.jsx`, `DishDetailPage.jsx`, `FavoriteRecommendations.jsx`, `pages/Rating/DishProposalBuilder.jsx` | `DishController::index/show`, `SellableDishService`, `RecommendationController`, `DishProposalController`; chi tiết chỉ hiện thành phần/hướng dẫn nấu, không có bảng g/ml hoặc tồn kho; món giá cố định không có bộ chọn ba cỡ; món chưa công khai và kết quả bình chọn không đồng nghĩa đã đặt được. AI trong đề xuất chỉ gợi ý nguyên liệu từ tên/ảnh và tạo bản nháp hướng dẫn nấu để khách rà, không đưa g/ml hay xác nhận món được bán; tối đa một đề xuất/người/tháng. Món đã xóa không vào danh sách đặt hay đánh giá mới; không hứa ảnh/đánh giá cũ còn xem được. Giữ gợi ý hiện có: 1–3 yêu thích, tối đa 6 kết quả hợp lệ, không cam kết còn hàng từ gợi ý. Không đổi `PAGE_TOPICS` hoặc `script_nodes.json` vì không có trang hay đường đi mới. |
| Dịch nội dung khi tạo món chính thức (09/12/2026) | `pages/Admin/AdminMenuManagement.jsx` (giữ luồng sinh nguyên liệu/công thức/định lượng) | `DishController::saveRecipeDraft/publishRecipeDraft`, `DishAiDraftCache`; lưu nháp không gọi dịch. Tạo món kiểm tra dữ liệu rồi mới dịch ngôn ngữ còn thiếu; lỗi dịch giữ nguyên nháp, món chưa được tạo. Bản song ngữ lưu thành phiên bản mới để giữ snapshot nháp bất biến; món tạo xong vẫn ẩn. Không đổi schema hoặc tuyến khách. |
| Thực đơn: Xem tồn nguyên liệu của món (09/12/2026) | `pages/Admin/AdminMenuManagement.jsx`, `DishIngredientStockModal.jsx`; bỏ tìm theo tên món khỏi `InventorySearch.jsx`, `InventoryWorkspace.jsx` | `Admin_StockController::dishIngredientStock/ingredientsByDate`, `InventoryDishIngredients::idsForDish`; nút Xem tồn / Stock theo ID món, modal dùng cùng số tồn/đang giữ/khả dụng và trạng thái với Kho, không có thao tác sửa. Hỗ trợ món ẩn và nháp đủ công thức/định lượng, chỉ trả nguyên liệu đã có trong danh mục Kho. Lưu nháp vẫn bắt buộc đủ danh sách, công thức và định lượng; không đổi schema hay tuyến khách. |
| Loại định lượng theo từng món (09/12/2026) | `pages/Admin/AdminMenuManagement.jsx`; không thêm điều khiển phía khách | `DishController`, `TieredRecipeService`, `DraftIngredientResolver`; admin sửa loại cố định/tinh bột/đạm/nấm/khác cho từng món; đơn vị, giá vốn lấy từ Kho. Lựa chọn lưu trong snapshot công thức hiện có và cờ `is_variable`, không đổi schema/danh mục kho. Ba tệp kiến thức khách đồng bộ `[recipe_portion_categories]`; không đổi route hay đường kịch bản. |
| Bản nháp công thức và tái sử dụng AI (09/12/2026) | `pages/Admin/AdminMenuManagement.jsx`, `dishRecipeQuantities.js` | `DishController::analyzeIngredients/previewTieredDishRecipe/saveRecipeDraft/publishRecipeDraft`, `DishAiDraftCache`; đọc danh sách từ nháp không tạo nguyên liệu/quy tắc kho, ô rỗng nhận gợi ý còn số đã nhập được giữ, lỗi AI không xóa form. Kết quả AI cùng đầu vào được tái sử dụng 24 giờ theo tài khoản; lỗi dịch vụ chờ 1 phút trước khi thử lại cùng đầu vào. Không đổi tuyến/kịch bản khách. |
| Xác nhận nguyên liệu không sửa danh mục Kho (09/12/2026) | `pages/Admin/AdminMenuManagement.jsx`, `pages/Rating/DishProposalBuilder.jsx` | `DishController::confirmIngredients/discardConfirmedIngredients`, `DishProposalController::confirmIngredients/previewRecipe/discardIngredients`; xác nhận chỉ dò danh mục, tên chưa có lưu trong nháp/cache đề xuất; không tạo hoặc xóa nguyên liệu Kho. Ba tệp khách đồng bộ mục `[ingredient_confirmation_no_catalog_mutation]`; không đổi route hay kịch bản khách. |
| Giải nhất bình chọn, không tự đề cập phần thưởng (10/12/2026) | Chuông thông báo, `/profile/ratings`, chatbot | `DishProposalController::notifyMonthlyVoteResult`, `UserNotificationController`, `GeminiChatbotService::answerDishVoteInquiry/answerFreeform`; công bố/chúc mừng chỉ nêu kết quả. Chatbot chỉ xác nhận không có phần thưởng khi khách hỏi trực tiếp; không hứa điểm/tiền/quà theo lịch sử cũ. Đồng bộ ba tệp khách; không đổi route hay kịch bản. |
| Món trúng bình chọn dùng luồng món thường (10/12/2026) | `pages/Admin/AdminMenuManagement.jsx` | Cùng form và nút Lưu nháp/Tạo món; giữ nguyên liệu chưa có trong Kho trong nháp, tạo nguyên liệu và nhập kho riêng, mở bán kiểm tra tồn. `DishController::saveRecipeDraft/publishRecipeDraft/toggleStatus`; ba tệp khách đồng bộ `[winning_dish_draft_workflow]`, không đổi route hoặc kịch bản khách. |
| Món nháp và món mới chưa bật bán (09/12/2026) | `pages/Admin/AdminMenuManagement.jsx`; khách vẫn xem tại `pages/Menu/MenuPage.jsx`, `DishDetailPage.jsx` | `DishController::saveRecipeDraft/latestRecipeDraft/publishRecipeDraft/toggleStatus`, `DraftIngredientResolver`; lưu nháp giữ đủ nguyên liệu chưa có trong Kho, tạo chính thức vẫn ẩn và chưa đòi tồn kho; bật bán là bước riêng kiểm tra đủ tồn. Kiến thức đồng bộ tại `[menu_draft_visibility]` trong ba tệp khách; không thêm trang hay đường kịch bản khách. |
| `/menu` | `pages/Menu/MenuPage.jsx`, `FavoriteRecommendations.jsx` | `DishController::index`, `RecommendationController`, `RatingController`, `SellableDishService`; món active + published vẫn hiện khi hết tồn nhưng nhận cờ `can_order=false`, nhãn Hết hàng và nút đặt bị khóa; bộ lọc còn hàng dựa trên `can_order`; 1–3 yêu thích, tối đa 6 gợi ý, loại trừ đánh giá thấp |
| `/updates` Cập nhật thông tin (yêu cầu đăng nhập) | `pages/Customer/CustomerUpdatesPage.jsx`, `components/Navbar.jsx`, `components/ProtectedRoute.jsx` | `RestaurantGalleryController`, `BookingTableController::getPublicOccupiedTables`, `SaleOffEventController`; gallery bàn/availability/sự kiện yêu cầu Sanctum và không cho cache công khai; endpoint ảnh không gian công khai chỉ trả cover photos |
| `/dish-details/:id?` | `pages/Menu/DishDetailPage.jsx` | `DishController::show`, `SellableDishService`, `TieredRecipeService`; chỉ mở món đang công khai và có công thức đã công bố; khách xem Nguyên liệu nấu/Công thức nấu, chọn khẩu phần/giá nếu có nhiều cỡ và số lượng trong hộp đặt món. Không có bảng định lượng g/ml, giá vốn hay tồn kho phía khách; lượng theo cỡ được áp dụng nội bộ. |
| `/cart` | `pages/Cart/CartLayout.jsx`, `utils/cartStorage.js` | Hai giỏ riêng theo tài khoản, tự chọn giỏ có việc; rỗng vẫn vào tab xem đơn cũ được |
| Ảnh không gian và từng bàn (01/12/2026) | `components/RestaurantGallery.jsx`, `pages/Home/HomeApp.jsx`, `pages/Booking/BookingsPage.jsx`, `pages/Delivery/DeliveriesPage.jsx`; quản trị tại `pages/Admin/AdminRestaurantPage.jsx` | `RestaurantGalleryController`, `RestaurantPhoto`, migration `2026_12_01_000001_create_restaurant_photos_table`; banner trang chủ có điều khiển/tự chuyển 30 giây, ảnh/chú thích Việt–Anh, ảnh bàn mặc định từ thư viện `public/tables`, ảnh bàn xem độc lập với chọn, dữ liệu trống không được suy đoán |
| `/cart/bookings` | `pages/Booking/BookingsPage.jsx`, `EditBookingModal.jsx`, `EditAssistedBookingModal.jsx`, `components/SeatingSelection.jsx`, `components/SeatingPicker.jsx`, `hooks/useSeatingReview.js` | `BookingTableController`, `BillController`, `SeatingController`, `VnpayController`, `Admin/OrderWorkflowController`, `Delivery`, `BookingTable`, `User`; thanh toán rồi chờ duyệt, lead time món đặt trước theo tổng khẩu phần; cả hai modal chỉnh đơn tính giờ sớm nhất theo ngày chọn và số phần, chặn kiểm tra bàn/AI khi giờ chưa hợp lệ; thẻ đơn có nút báo khách đến/muốn về khi đủ điều kiện |
| Sơ đồ chọn bàn và quản lý loại/bàn (02/12/2026) | `components/SeatingPicker.jsx`, quản trị `pages/Admin/AdminRestaurantPage.jsx` | `RestaurantLayout`, `RestaurantTablesSeeder`, `RestaurantGalleryController`, `RestaurantTableZone`; bố trí mặc định 27 bàn/4 tầng, quản trị có thể thêm loại/bàn, kéo đổi vị trí, thêm/xóa hàng cột và ẩn bàn; khách chỉ thấy bàn hoạt động và lưới đã lưu; booking giữ ID bàn ổn định và số bàn lịch sử khi số hiển thị được tái dùng |
| `/cart/deliveries` | `pages/Delivery/DeliveriesPage.jsx`, `EditDeliveryModal.jsx` | `OrderController`, `DeliveryController`, `Admin/OrderWorkflowController`, `Delivery`, `DeliveryDistanceService`, `UserNotificationService`, `UserNotificationController`; lịch “Sớm nhất” tự tính lại theo tổng phần trong giỏ; sửa hẹn giờ chỉ nhập giờ và kiểm tra theo ngày suy ra cùng số phần đã lưu; workflow `waiting_approval → scheduled → preparing → prepared → shipping → awaiting_customer → completed`; sau khi xác nhận hàng đã đến, khách nhận thông báo web theo `bill_id`, email chỉ khi bật tùy chọn |
| Thanh toán, ưu đãi | Hộp thanh toán ở Booking/Delivery, `pages/Payment/PaymentResultPage.jsx` | `VnpayController`, `SaleOffEvent`; thu riêng phí ship trực tiếp bởi shipper |
| `/profile` | `pages/User/ProfileLayout.jsx`, `ProfilePage.jsx` | `UserController`; giới hạn sửa hồ sơ khác đăng ký, đổi/cắt/lưu avatar, đổi mật khẩu, vé bình chọn và quota đơn |
| `/profile/orders` | `pages/Order/OrdersPage.jsx`, `components/Chatbot/SaveInvoiceMenu.jsx` | `OrderController::myBillsJson`, `BillController::exportPDF`, `ChatbotController::saveInvoice`, `DeliveryReceiptController`; xem đơn, booking-to-delivery hiện ở lịch sử Đặt ship; booking có nút báo khách đã đến/muốn về trên thẻ khi đủ điều kiện, đơn ship chờ khách xác nhận có nút “Đã nhận được hàng” |
| Tra cứu đơn trong chatbot | `GeminiChatbotService::answerWithCustomerTools`, `CustomerChatbotTools::get_my_orders`, `pages/Delivery/DeliveriesPage.jsx`, `pages/Order/OrdersPage.jsx` | Mã hóa đơn chính xác được truy vấn cùng điều kiện user đăng nhập; mã không khớp không xác nhận tồn tại/thuộc ai và nhắc không dò đơn người khác. Nếu hỏi chung trả tối đa 30 đơn mới nhất. Địa chỉ không gửi cho Gemini; khi khách quên, hướng dẫn ngắn gọn tới thẻ đơn ở Giỏ hàng → Đặt ship, không nói lý do kỹ thuật |
| `/profile/ratings` | `pages/Rating/RatingPage.jsx`, `components/CollapsibleSection.jsx`, `pages/Rating/DishProposalBuilder.jsx` | `RatingController`, `DishProposalController`, `BookingTable`, `ContentModerationService`; đủ điều kiện đánh giá theo đơn/tháng, danh sách món chưa đủ điều kiện, đề xuất và bình chọn món mới; không còn khu công thức cộng đồng hoặc chức năng chia sẻ công thức |
| `/menu` | `pages/Menu/MenuPage.jsx` | `RatingController::eligibleDishes`; bộ lọc đăng nhập chỉ hiện món đã ăn trong tháng |
| `/payment-result`, `/profile/refunds` | `pages/Payment/PaymentResultPage.jsx`, `pages/User/CustomerRefundsPage.jsx`, `pages/Admin/Orders/AdminRefundsTab.jsx` | `VnpayController`, `RefundController`, `Admin_RefundController`, `OrderWorkflowController`; theo dõi yêu cầu VNPay qua pending → processing → refunded (“Đã ghi nhận hoàn tiền · chờ khách xác nhận”) → refund_received |
| Cài đặt, chuông | `components/SettingsMenu.jsx`, `NotificationCenter.jsx`, `AdminKitchenPreparationBell.jsx`, `i18n.js` | `UserController::updatePreferredLanguage`, `UserNotificationController`, `UserNotificationService`; Web luôn bật, email opt-in; chuông xếp mới nhất lên đầu và phân trang 10 tin, “Xem thêm” tải 10 tin cũ hơn |
| Chat, ảnh, lịch sử | `components/Chatbot/ChatbotWidget.jsx`, `sendVisualJob.js`, `ImageLibrary.jsx`, `SaveInvoiceMenu.jsx` | `ChatbotController`, `ChatVisualContext`, `ChatImageStorage`, `SavedInvoiceLibrary`, `ContentModerationService`; câu hỏi địa chỉ giao chỉ được miễn cảnh cáo khi mã hóa đơn được xác thực thuộc đơn ship của tài khoản; yêu cầu ID khách vẫn bị chặn; phạm vi, sở hữu, ngày chat, ảnh mới/ảnh cũ, xóa ảnh khác hủy đơn |

## Những điểm cần giữ đúng khi thay đổi code

- Một tính năng phải có cả vị trí lẫn điều kiện; hỏi nhiều phần không chỉ trả phần lý do.
- “Chưa thấy” cần đường tìm từ mốc khách đang thấy. Không thấy trong viewport không đồng nghĩa không tồn tại.
- Rating có phần đánh giá và luồng đề xuất/bình chọn món mới; không có mục công thức khách hàng.
- Đặt bàn bắt buộc có ít nhất một món đặt trước và phải đủ thời gian chuẩn bị dự tính: 20 phút + 10 phút mỗi phần trong toàn bộ số lượng. UI và API chặn giỏ trống; checkout và cả hai modal chỉnh đơn kiểm tra lại lead time theo tổng số phần và ngày chọn trước khi truy vấn bàn/đề xuất AI. Chỉnh/hủy vẫn được khi đã qua mốc nấu dự kiến nếu admin chưa xác nhận bếp bắt đầu; giờ chuẩn bị là ước tính, không phải cam kết.
- Lịch ship mới và lịch sau sửa dùng cùng công thức: bắt đầu nấu sớm nhất tại thời điểm muộn hơn giữa hiện tại và 07:00 ngày hoạt động phù hợp; sau đó cộng thời gian chuẩn bị theo số phần và thời gian giao theo địa chỉ. Hẹn quá giờ đóng cửa được xử lý sang ngày hoạt động tiếp theo; các mốc là ước tính.
- Không hẹn giờ trong giờ phục vụ và kịp giao hôm đó thì nấu ngay sau thanh toán; ngoài giờ/cận đóng cửa có thể dời lịch. Dựa mốc nấu thật, không chỉ nhãn chờ chuẩn bị.
- Ship nhập giờ/phút, không chọn ngày nhận tự do; khi sửa, giờ bằng hoặc trước giờ hiện tại được hiểu là ngày mai và lịch được kiểm tra với tổng số phần của đơn. Cả ngày/giờ giao dự kiến có thể thay đổi theo lịch.
- Sửa hồ sơ không dùng giới hạn email/điện thoại/tên của đăng ký.
- Lưu hóa đơn là dropdown PDF/chat; ngôn ngữ là công tắc, không phải item English để bấm.
- Nội dung mẫu không được quảng cáo thành đánh giá khách đã mua/trải nghiệm được xác minh.

## Kiểm tra

Chạy từ `backend`:

```powershell
php artisan test --filter='CustomerWebsiteKnowledgeTest|ChatbotLayoutGuidanceTest'
```

Các test không migrate/seed: kiểm kê routes frontend và whitelist ngữ cảnh, điền giới hạn từ backend, nhóm thông tin liên quan giữa trang, dựng prompt Anh/Việt và ảnh mới không lẫn ngữ cảnh lỗi cũ. HTTP được giả lập: đây là kiểm tra đường truyền kiến thức, không chứng minh mô hình luôn suy luận đúng.

Khi thử trực tiếp Gemini, dùng tình huống giả lập không chứa thông tin cá nhân, ghi cả các lần không nhận phản hồi và câu trả lời sai/thiếu. Không gọi kết quả đạt chỉ vì request HTTP thành công. Bộ tình huống nên phủ:

1. Menu: tìm đề xuất, chưa chọn yêu thích; chọn đủ 3; ô tìm bị khóa; kết quả ít/trống.
2. Chi tiết món: kiểm tra đúng các thao tác khách hiện có; không hướng dẫn biến thể phở/profile đã ngừng hoạt động.
3. Rating: chưa chọn món; điều kiện chọn món theo tháng; đánh giá; đề xuất/bình chọn; hỏi về chia sẻ công thức thì giải thích hiện không hỗ trợ.
4. Bàn: chưa có món; đổi số/loại bàn từ sơ đồ; bàn bị chiếm; quá giờ thanh toán; quá mốc cũ dù muốn dời lịch mới.
5. Ship: nơi nhận khác GPS; bị từ chối quyền vị trí; không có tuyến; hẹn quá sớm; không hẹn giờ vừa trả không sửa được; dời sáng hôm sau; lịch sau sửa nấu ngay.
6. Hủy/hoàn: dùng chung lượt hủy; chờ hoàn không phải đã hoàn; ảnh cũ không xác nhận trạng thái hiện tại.
7. Hồ sơ/auth: hồ sơ khác đăng ký; lưu avatar khác lưu thông tin; OTP hết hạn/nhập sai; phiên kết thúc khác khóa tài khoản/khóa chat.
8. Lịch sử/kết quả/cài đặt/chat: tìm PDF hoặc ảnh hóa đơn; muốn sửa từ lịch sử; kết quả chưa xác nhận; công tắc ngôn ngữ vs lưu thông báo; ảnh/lịch sử theo ngày, xóa ảnh không xóa đơn.

Thử tiếp nối nhiều lượt và cách diễn đạt khác, cả hai ngôn ngữ, ảnh cắt, mobile và sáng/tối; không chỉ một câu mẫu đã ghi trong kiến thức.


## Cập nhật 01/12/2026: ảnh không gian và bàn

- Phía khách: banner trang chủ có ảnh không gian với nút chuyển và tự chạy 30 giây (hiển thị cho user và admin); `/cart/bookings` và `/cart/deliveries` không có thẻ khám phá ảnh. Bước 2 Chọn chỗ ngồi vẫn có sơ đồ và chi tiết ảnh, sức chứa, vị trí theo số bàn, rồi chọn riêng. Giữ nguyên kiểm tra bàn trống, số lượng/loại bàn và thanh toán.
- Phía quản trị: `/admin/restaurant` (Không gian nhà hàng) gồm Không gian nhà hàng và Danh sách bàn. Có tải ảnh JPG/PNG/WebP tối đa 5 MB, sửa/thay tệp ảnh và chú thích Việt/Anh, mặc định mọi ảnh là minh họa, sắp thứ tự và xóa ảnh. Ảnh không gian xuất hiện trong banner trang chủ, nền trang chủ vẫn là `dishes/00.jpg`. Vị trí/mô tả bàn có hai ngôn ngữ; sức chứa vẫn lấy từ loại bàn. Danh sách admin hiển thị ảnh theo loại sức chứa cho từng bàn khi chưa có ảnh riêng.
- Chưa cung cấp ảnh thật: trạng thái trống, không có ảnh mẫu giả danh ảnh thật. Chatbot chỉ biết đường xem ảnh, không tự có dữ liệu ảnh/khu vực từng bàn; không khẳng định vị trí khi chưa được cung cấp.
- Đã cập nhật `[space]`, chỉ mục trang đặt bàn, bản đồ giao diện và hướng dẫn tư vấn. Khi đổi đường đi hoặc khả năng xem/chọn, cập nhật đồng thời các nguồn này.


## Luồng chọn chỗ ngồi 01/12/2026

- Tạo mới: Ngày & Giờ → Chọn chỗ ngồi → Xác nhận & Thanh toán. `SeatingPicker.jsx` dùng trong tạo mới và sửa đơn có `guest_count`; đơn cũ vẫn dùng phần sửa cũ.
- `SeatingPlanner` tính tổ hợp tối đa 3 bàn đủ chỗ, loại trừ mọi đặt bàn chưa hủy chồng giờ. Ngồi gần nhau yêu cầu cùng floor/zone_code. Tầng bắt buộc lọc cứng; tầng ưu tiên/loại bàn xếp hạng, cảnh báo khi không khớp. Chấp nhận ngồi tách là lựa chọn chủ động.
- `SeatingController`: suggestions kiểm tra ngày/giờ, chỉ loại trừ đơn đang sửa thuộc chính tài khoản; review dùng snapshot bàn trống để đánh giá phương án. Biểu mẫu khách tự chọn điều kiện, không còn ô nhập mô tả hay chức năng AI hiểu nhu cầu.
- `RestaurantLayout` là sơ đồ minh họa mặc định 27 bàn trên bốn tầng, 12 bàn 2 chỗ ở tầng trệt và 15 bàn loại khác ở ba tầng trên; tổng mặc định 144 chỗ. Admin có thể thêm loại bàn (tên Việt/Anh, sức chứa, ảnh/chú thích) và bàn; ảnh loại bàn tham chiếu bằng `table_type_id` để các loại cùng sức chứa vẫn độc lập. Seeder giữ các loại mặc định, nạp bàn mẫu và làm mới thư viện ảnh mặc định. Thay đổi migration theo quy ước được áp dụng bằng migrate:fresh --seed; không tự reset database đang dùng.
- `BillController::store` kiểm tra sức chứa/khu/bàn trống trong transaction khi có số khách. `BookingTableController::modify` giữ điều kiện cho đơn có số khách; DB exclusion constraint vẫn chống đặt chồng giờ. Chưa thanh toán không coi là đặt thành công.
- Ảnh của từng loại bàn do `RestaurantGalleryController` quản lý theo `table_type_id`; chỉ dùng khi bàn không có ảnh riêng và hiển thị nhãn minh họa. Thứ tự hiển thị chỉ dùng cho ảnh không gian. Không cần ảnh để chạy bộ đề xuất.
- Nguồn UI: `pages/Booking/BookingsPage.jsx`, `EditAssistedBookingModal.jsx`, `components/SeatingPicker.jsx`, `pages/Admin/AdminRestaurantPage.jsx`, `utils/seating.js`. Kiến thức: `[seating]`, `[booking]`, `[space]`, chỉ mục `/cart/bookings`, layout và script bước chọn bàn đã đồng bộ.

- Nền trang chủ luôn dùng ảnh mặc định `dishes/00.jpg`; ảnh không gian trong thư viện không thay nền này. Hai ảnh không gian hiển thị trong banner trang chủ (user và admin), có nút chuyển và tự chuyển mỗi 30 giây; Đặt bàn/Đặt ship không còn khu vực khám phá ảnh. Nhãn Ảnh minh họa hiển thị cùng ảnh không gian/bàn ở banner và khu vực xem bàn.


## Chặn bàn thừa (01/12/2026)

- `SeatingPlanner::hasRedundantTable` loại tổ hợp có thể bỏ bàn mà vẫn đủ chỗ. Áp dụng trong đề xuất, `assertSelection` khi tạo/sửa và `assertOrderSelection` trước khi tạo liên kết VNPay. Không thay đổi việc xử lý callback cho giao dịch đã diễn ra. Đơn mới bắt buộc có `booking_table.guest_count`; đơn cũ không có số khách không bị suy đoán.
- `utils/seating.js::selectionDetails` dùng cùng quy tắc, trả các tập con tối giản thỏa khu và tầng bắt buộc, ưu tiên gần nhau. `SeatingPicker` cảnh báo, cho khách xem/áp dụng phương án giảm qua xác nhận; lựa chọn dư ghế cần thiết vẫn hợp lệ. Phương án khác ít ghế dư hơn là tư vấn tùy chọn, không chặn.
- `BookingsPage` chặn đi tiếp/xác nhận; `EditAssistedBookingModal` khóa lưu khi lựa chọn không hợp lệ. Việt/Anh, theme và responsive dùng khung hiện tại. Kiến thức quy tắc, layout và tư vấn đã cập nhật; đường đi kịch bản không thay đổi.


## Bảng chọn bàn riêng (01/12/2026)

- `components/SeatingSelection.jsx` bọc `SeatingPicker`: trên bước 2 và màn sửa đơn chỉ hiện tóm tắt và nút mở. Tạo bản sao số khách/nhu cầu/bàn khi mở; mọi callback bên trong chỉ sửa bản tạm. Hủy/Đóng/Escape giữ nguyên bản cũ. Xác nhận lựa chọn xác thực và kiểm tra bàn trống trước khi cập nhật cả nhu cầu lẫn bàn rồi đóng. Lỗi hoặc bàn vừa bận không cập nhật bản đã lưu.
- `SeatingPicker` cung cấp trạng thái bận/lỗi để khóa xác nhận, bố cục hai cột desktop và xếp dọc mobile; ảnh/mô tả phương án thu gọn trong Xem ảnh và chi tiết. Header/footer bảng cố định, body cuộn; mobile dùng toàn màn hình. Bảng khóa cuộn trang nền, giữ focus trong bảng và trả focus về nút mở khi đóng.
- `BookingsPage` và `EditAssistedBookingModal` dùng cùng wrapper. Xác nhận bảng không tạo/sửa đơn hay thanh toán; các kiểm tra backend ở bước đặt/lưu đơn vẫn giữ nguyên. Cập nhật `[booking]`, `[space]`, `[seating]`, bản đồ giao diện, hướng dẫn tư vấn và lời bước trong script; chỉ mục trang và đường dẫn không đổi.

- Điều chỉnh điều khiển bảng chọn bàn: Sơ đồ bàn/Danh sách bàn tô đỏ nút đang chọn; Xem phương án chỉ ở Hỗ trợ chọn bàn. Chế độ tự chọn vẫn có nút Kiểm tra lại riêng khi lỗi tải bàn trống. Các nguồn kiến thức quy tắc, layout và tư vấn đã đồng bộ.


## Rà soát AI theo tình hình bàn trống (01/12/2026)

Gemini chỉ tham gia rà soát lựa chọn thủ công bằng dữ liệu bàn trống; hệ thống kiểm tra quy tắc và tính phương án bằng backend. Phần nhận mô tả tự do để điền điều kiện đã được gỡ khỏi giao diện đặt bàn.

`ConcurrentSeatingCheckoutTest` và `tests/Fixtures/seating_checkout_worker.php` chạy hai tiến trình PHP độc lập với hai khách giả lập cùng bàn/giờ, xác nhận cả hai đang chờ khóa transaction trước khi cho chạy. Kết quả thực tế: một HTTP 201, một HTTP 422; DB chỉ có một order, bill, booking và order item, không có đơn dở của request thua. Chỉ chạy trên `hgh_restaurant_test`, không thanh toán hay sử dụng tài khoản thật. Đây là kiểm tra cạnh tranh lúc tạo đơn, không thay thế kiểm thử hoàn tiền VNPay.

Sửa lỗi xác nhận tạo đơn: `OrderCodeGenerator::generateBillId` khóa cấp mã chung trong transaction và bỏ qua mã hóa đơn đã dùng, tránh xung đột giữa booking_stt mới theo nhóm với hóa đơn cũ theo booking_id từng bàn. Không sửa mã hóa đơn đã tồn tại. `SeatingPlannerTest` tái hiện hai lần tạo đơn liên tiếp khi có mã cũ trùng. `BookingsPage` bỏ đếm ngược/reset khi tạo đơn thất bại, giữ thông tin và cho thử lại; chỉ các hành vi hủy sau khi tạo đơn vẫn dọn đơn như trước. Đã đồng bộ rules/layout/guidance; đường dẫn và script không đổi.

- Thay quy tắc chỉ bỏ bớt bàn bằng `SeatingPlanner::reviewSelection` và `assertEfficientSelection`: so toàn bộ bàn khả dụng theo khung giờ, tối đa số bàn hiện tại, giữ tầng nếu lựa chọn cùng một tầng và không làm nhóm vốn ngồi gần bị tách. Khi còn phương án ít ghế dư hơn, phải chọn lại; ưu tiên loại bàn không được vượt điều kiện này. `suggest` cũng lọc phương án không tối ưu theo các ràng buộc đó.
- Endpoint `/booking-tables/seating/review` lấy snapshot thật ở server rồi gọi `GeminiChatbotService::reviewSeatingSelection`. Gemini độc lập rà soát và ưu tiên index phương án đã được chứng minh hợp lệ. Kết quả mâu thuẫn hoặc index ngoài danh sách bị loại; trạng thái chưa được AI rà soát được báo đúng. Không gửi thông tin người dùng/đơn của khách khác. Cache 30 giây chỉ cho snapshot công khai giống hệt, vẫn đọc lại bàn trống trước mỗi lần.
- `useSeatingReview` gọi tự động sau 850 ms khi đổi lựa chọn, số khách hoặc nhu cầu ở cả hai chế độ. Bỏ phản hồi cũ/hủy request khi thay tiếp, khóa xác nhận khi chờ/lỗi/không phù hợp. `SeatingSelection` kiểm tra lại khi xác nhận; backend tạo/sửa/thanh toán kiểm tra hiệu quả độc lập, không gọi AI trong transaction. Không đổi xử lý callback thanh toán đã diễn ra.
- Đã bỏ hẳn dòng Dư ... chỗ; bỏ bất kỳ bàn nào... khỏi `SeatingSummary` và bản dịch. Thay thông báo tùy chọn ít dư hơn thành hướng dẫn chọn lại khi có phương án khả dụng phù hợp. Các hướng dẫn cũ về chỉ bỏ bàn/cho phép dư ghế mặc định được thay bằng chính sách mới trong rules/layout/guidance.


## Bố trí 27 bàn và đơn seed tương thích (02/12/2026)

- Bố trí seeder: tầng trệt A 1–6/B 7–12, đều bàn 2 chỗ; tầng 1 A 13–15/B 16–17; tầng 2 A 18,20,19/B 21,22; tầng 3 A 23,25,24/B 26,27. Sức chứa theo tầng 24/30/45/45, tổng 144. Khu là nhóm vị trí và ràng buộc ngồi gần; không còn trường/cơ chế cụm.
- Tối đa 3 bàn mỗi đơn và 40 khách vẫn giữ nguyên; 144 là tổng sức chứa toàn nhà hàng, không phải giới hạn khách mỗi đơn. `TableSeatingPlanner` tính đủ loại 2/5/10/15. Ngồi gần nhau yêu cầu cùng tầng/khu; ngồi tách cần khách chọn chủ động.
- `OrdersSeeder` lấy số bàn/sức chứa/khu từ DB; nếu ngồi gần thì chọn cùng khu khi đủ bàn, còn ngồi tách lưu `seating_together=false`. Lưu `guest_count` cho đơn đặt bàn; đơn ship giữ `guest_count=null`. Kiểm tra lịch trùng và constraint PostgreSQL vẫn bảo vệ lúc insert. Mã bill/booking/order tiếp tục theo ngày.
- DatabaseSeeder gọi seeder bàn và ảnh loại sau khi tạo bảng/types. Cần `migrate:fresh --seed` trên database được phép reset để dựng lại số bàn 1–27 và 4 loại ảnh; không tự reset database đang dùng. Bố trí admin/khách lấy chung `restaurant_tables`.


## Thay ảnh trong hộp chỉnh sửa (01/12/2026)

- AdminRestaurantPage cho chọn ảnh ở cả thêm/sửa, xem trước bằng object URL, chỉ bắt buộc tệp khi thêm. Không chọn tệp khi sửa thì giữ ảnh; Hủy không gửi thay đổi. Ô tick minh họa đã bỏ ở cả hai biểu mẫu. Client chỉ gửi các trường chú thích/thứ tự và tệp tùy chọn, không cho đổi đích ảnh trong lúc chỉnh sửa.
- restaurantAPI.updatePhoto gửi multipart POST với _method=PUT để PHP nhận tệp, vẫn tương thích PUT JSON sửa thông tin. RestaurantGalleryController dùng cùng luật JPG/PNG/WebP tối đa 5 MB và 10000 pixel; giữ ID/đích ảnh, lưu tệp mới rồi khóa bản ghi trong transaction, dọn tệp mới nếu DB lỗi, chỉ xóa tệp cũ sau khi lưu DB. URL ảnh có phiên bản theo path để trình duyệt hiển thị ảnh thay thế.
- Backend luôn lưu is_illustration=true khi tạo/sửa, mặc định model/schema cũng true. Public gallery trả nhãn minh họa cho cả ảnh cũ; không cần backfill hoặc migration mới. Không đổi điều kiện đặt bàn; rules/layout/guidance đã đồng bộ.
- RestaurantGalleryTest kiểm tra thay ảnh không gian/loại bàn/bàn cụ thể qua multipart, giữ ID/đích, dọn tệp cũ, ảnh sai giữ nguyên tệp/thông tin, và sửa thông tin không cần ảnh hay trường minh họa.


## Bộ ảnh mặc định HGH (01/12/2026)

- Nguồn gốc `backend/public/pics/HGH_Restaurant_pic1.png` đến `HGH_Restaurant_pic6.png`: lần lượt mặt tiền, nội thất chính, ảnh minh họa bàn 2, 5, 10, 15 chỗ. Runtime không lấy ảnh bàn trực tiếp từ `pics`; `backend/public/tables` là bản thư viện được dùng cho bốn ảnh loại bàn. Ảnh chỉ minh họa, không xác nhận sức chứa thực tế hay mặt bằng từ ảnh.
- `RestaurantTablesSeeder` gọi `RestaurantGallerySeeder`: hai ảnh không gian được lưu trong public storage, còn bốn ảnh loại bàn trong database trỏ tới `tables/HGH_Restaurant_pic3.png` đến `pic6.png`. Mỗi lần seed bàn, seeder xóa các tệp hình ảnh trong `public/tables`, rồi chép lại đủ sáu ảnh từ `pics`; các tệp không phải hình được giữ nguyên. Ảnh không gian chỉ xuất hiện trong banner trang chủ, không làm nền trang chủ.
- Có thể chạy riêng `php artisan db:seed --class=RestaurantTablesSeeder` để dựng lại bàn và thư viện ảnh mà không reset đơn/tài khoản. Gallery admin vẫn lưu ảnh tải lên trong public storage; ảnh tải lên không bị xóa khi thư viện `tables` được làm mới. Chạy seed bảng mặc định theo quy trình này sẽ khôi phục ảnh loại bàn về bộ ảnh `pics`.
- RestaurantGalleryTest kiểm tra seed mới/chạy lại sáu ảnh gốc, API ảnh không gian/loại bàn, fallback đủ 27 bàn, tái sử dụng ảnh admin và giữ ảnh không liên quan. Cập nhật rules/layout/guidance; banner trang chủ tự chuyển 30 giây và không đổi kịch bản nút hay đường dẫn.

## Hoàn tiền VNPay (04/12/2026)
- Nguồn hành vi/điều kiện: customer_rules.txt mục [payment_refund]; nguồn vị trí/thao tác: customer_layout.txt trang /profile/refunds; nguồn tư vấn: website_knowledge.txt mục Thanh toán và hoàn tiền.
- CustomerWebsiteKnowledge::PAGE_TOPICS đưa /profile/refunds tới các mục hủy và lịch sử.
- Trạng thái: pending → processing → refunded → refund_received. Khi `refunded`, giao diện ghi “Đã ghi nhận hoàn tiền · chờ khách xác nhận”; khách chỉ xác nhận sau khi khoản tiền thực sự về tài khoản. Bản demo local mô phỏng hoàn qua trang VNPay sandbox và callback xác thực, không chứng minh tiền đã chuyển thật vào ngân hàng.

## Chấp nhận yêu cầu hủy đơn (07/12/2026)
- Nguồn hành vi/điều kiện: customer_rules.txt mục [payment_refund]; nguồn vị trí/thao tác: customer_layout.txt phần đơn đã đặt và /profile/refunds; nguồn tư vấn: website_knowledge.txt mục Thanh toán và hoàn tiền.
- Khách gửi yêu cầu thì đặt bàn/ship chuyển sang `cancellation_pending`; khóa chỉnh/hủy/chuyển và báo admin qua web notification. Admin chấp nhận trong modal chi tiết đơn mới chuyển đơn sang `cancelled`, payment sang `refund_pending`, yêu cầu RefundRequest sang `pending` và giải phóng giữ kho.
- Từ đó tiếp tục quy trình VNPay `pending → processing → refunded → refund_received`; admin không có nhánh từ chối yêu cầu hủy khách.

## Bếp nhận nấu và trạng thái đặt bàn (07/12/2026)
- Nguồn hành vi/điều kiện: customer_rules.txt mục [booking], [payment_refund], [modify], [cancel]; nguồn vị trí/trạng thái thẻ: customer_layout.txt phần Giỏ hàng / Các đơn đã đặt; nguồn tư vấn: website_knowledge.txt mục Đặt bàn và Thanh toán và hoàn tiền.
- Sau thanh toán booking là `waiting_approval`; admin nhận thành `scheduled`, bếp nhận nấu mới consume kho, admin xác nhận thành `preparing`, bếp báo đủ phần và admin xác nhận món sẵn sàng thành `prepared`. Khi khách báo đến và admin xác nhận, trạng thái là `diner_arrived`; kết hợp món sẵn sàng/khách đến tạo `dining`.
- Khách báo muốn rời đi trước khi món sẵn sàng được lưu trạng thái nội bộ `guest_left`; admin xác nhận bồi thường trực tiếp tại nhà hàng thành `compensated`. Nhãn nội bộ này không được đưa vào bộ lọc hay trạng thái khách. Khi đã bắt đầu nấu, hủy/chỉnh booking không còn hợp lệ.
- Chỉ mục: `CustomerWebsiteKnowledge::PAGE_TOPICS` không đổi; nội dung thêm vào các mục booking/payment/modify/cancel hiện có.

## Chuyển đặt bàn sang giao hàng (02/12/2026)
- Nguồn điều kiện: customer_rules.txt mục [booking_delivery_transfer]; nguồn thao tác: customer_layout.txt trang /profile/orders; nguồn tư vấn: website_knowledge.txt mục Chuyển đặt bàn sang giao hàng.
- CustomerWebsiteKnowledge::PAGE_TOPICS cho /profile/orders bổ sung booking/delivery để tư vấn deadline, trạng thái yêu cầu và báo phí.
- Nút chuyển chỉ áp dụng sau khi booking đã được admin nhận (`scheduled` trở đi) và trước `start_time`/giờ khách đến. Điều phối chấp nhận thì tạo delivery thật, đổi loại order sang delivery, giải phóng bàn; giữ booking rows/transfer event nội bộ làm audit. Customer API/PDF chỉ hiển thị delivery và món; mốc giao dùng `Delivery.ship_at` + `estimated_completion_at`, giữ `preparation_estimated_at` gốc.

## Cập nhật luồng đặt bàn, hoàn tiền và chuyển đơn (05/12/2026)
- Nguồn hành vi/điều kiện: customer_rules.txt mục [booking], [payment_refund], [booking_delivery_transfer]; nguồn vị trí/thao tác: customer_layout.txt phần lịch sử đơn, yêu cầu hoàn và chuyển đơn; nguồn tư vấn: website_knowledge.txt các phần trạng thái booking, VNPay và chuyển đơn.
- Khách báo đến/rời là tín hiệu; admin xác nhận theo start_time và điều kiện món. No-show tự sinh tại end_time nếu thiếu xác nhận đến từ user/admin. Bồi thường do món trễ được xử lý trực tiếp tại chỗ.
- Chuyển booking chỉ yêu cầu địa chỉ/lý do sau khi admin nhận đơn và trước giờ khách đến; preview tuyến hiển thị phí ship thu riêng khi nhận hàng, không cộng vào hóa đơn món. Sau khi chấp nhận, đơn chuyển sang tab Đặt ship, PDF ghi loại đơn Giao hàng và không in chi tiết bàn; booking gốc vẫn nằm trong dữ liệu audit.
- Hoàn tiền chỉ hiển thị hoàn tất sau xác nhận VNPay; docs không hướng dẫn chatbot nói đã hoàn nếu kết quả provider chưa xác nhận.
- Bắt đầu chuẩn bị booking dựa trên `start_time - (20 phút + 10 phút mỗi phần)`; scheduler chỉ nhắc admin, còn admin bấm xác nhận mới consume kho và thông báo khách. Web notification luôn bật; email theo opt-in.
- Transfer được gửi sau thanh toán tới trước `start_time` nếu booking còn ở `scheduled`/`preparing`/`prepared` và chưa được xác nhận khách đến; thời điểm này được kiểm tra ở cả UI và API. Hủy do món trễ được nhà hàng bồi thường trực tiếp, không tạo refund VNPay.
- Hoàn hủy chỉ ghi nhận khi kết quả VNPay được xác thực: production dùng phản hồi refund API; local sandbox dùng callback ký hợp lệ để mô phỏng. Timeout, dữ liệu thiếu hoặc trạng thái chưa cuối cùng vẫn giữ yêu cầu cần đối soát; sandbox không chứng minh tiền đã về ngân hàng.

## Bổ sung kiểm tra tuyến chuyển đặt bàn sang ship (14/12/2026)
- Nguồn điều kiện: customer_rules.txt mục [booking_delivery_transfer]; nguồn thao tác: customer_layout.txt trang /profile/orders; nguồn tư vấn: website_knowledge.txt mục Chuyển đặt bàn sang giao hàng.
- Modal chuyển đơn tự hiển thị khoảng cách, thời gian dự kiến và phí sau khi lấy GPS hoặc nhập địa chỉ. GPS/cặp tọa độ truyền tọa độ trực tiếp tới API; địa chỉ chữ tự geocode sau khi dừng nhập. Yêu cầu chỉ gửi được khi preview tuyến khớp địa chỉ hiện tại; không có nút “Tính khoảng cách và phí ship”.
- `CustomerWebsiteKnowledge::PAGE_TOPICS` được mở rộng cho `/profile/orders` với `booking_delivery_transfer`, `delivery_dispatch`, `delivery_reschedule_notice` và `weekly_actions`; `/cart/deliveries` cũng nhận các chủ đề điều phối/lịch giao.

## Điều kiện và hiển thị booking đã chuyển sang ship (14/12/2026)
- Nút Chuyển đơn chỉ hiện với booking đã `scheduled` (hoặc đang/đã chuẩn bị) và trước `start_time`; request API kiểm tra cùng điều kiện. Admin chấp nhận sẽ đổi `orders.order_type` sang `delivery`; booking rows còn lại chỉ phục vụ audit và không giữ bàn.
- `/profile/orders` loại booking đã có Delivery khỏi tab Đặt bàn, phân loại vào Đặt ship và ẩn bàn/ngày/giờ/metadata transfer. PDF nhận diện Delivery relation cho cả đơn cũ, ghi Giao hàng, địa chỉ và hai mốc giao; không hiển thị booking details.

## Điều phối shipper và xác nhận nhận hàng (07/12/2026)
- Nguồn hành vi: customer_rules.txt mục `[delivery_dispatch]`; thao tác: customer_layout.txt mục Xác nhận nhận đơn ship; tư vấn: website_knowledge.txt mục Luồng đơn ship.
- Backend: `CourierDeliveryController`, `OrderWorkflowController`, `DeliveryReceiptController`; hàng đợi chỉ gồm đơn `prepared` được admin công bố. Claim là phân công riêng; arrival giữ nguyên `shipping`; khách xác nhận mới chuyển `completed`.
- OTP, `failed` và `delivery_exception` đã bị gỡ khỏi workflow. `/profile/orders` được lập chỉ mục thêm các chủ đề chuyển booking, điều phối ship và hạn mức; không đổi `script_nodes.json` vì đường đi chatbot không đổi.

## Điều chỉnh giờ giao dự tính và xử lý món no-show (03/12/2026)
- Nguồn thao tác khách: customer_layout.txt phần /cart và chuông thông báo; nguồn tư vấn: website_knowledge.txt phần luồng đơn và delivery; quy tắc chatbot: customer_rules.txt mục [delivery_reschedule_notice].
- Điều phối phải nhập lý do khi đổi lịch; event workflow lưu mốc dự tính cũ/mới và khách nhận thông báo ở chuông website. Mốc thực tế không bị thay bởi lịch dự tính.
- Bếp có thể ghi nhận món no-show là xử lý suất nhân viên hoặc hao hụt bằng event riêng; đây là ghi chú vận hành, không sửa sổ kho và không xác nhận món đã nấu.
- Yêu cầu hủy vẫn dùng luồng hủy/hoàn VNPay chung; không mô tả nhánh giao thất bại trong luồng mới.

## Hạn mức thao tác tuần (02/12/2026)
- Rules: customer_rules.txt mục [weekly_actions]; vị trí: customer_layout.txt phần /profile; hướng dẫn: website_knowledge.txt mục Hạn mức thao tác khách hàng.
- /profile hiển thị quota khả dụng: hủy và chuyển đặt bàn sang giao dùng chung; chỉnh sửa độc lập. Tuần lịch bắt đầu thứ Hai theo múi giờ app.
- Pending cancellation/refund và booking transfer được tính là lượt giữ chỗ; chỉ hoàn tất/được điều phối chấp nhận mới tiêu hao. Admin từ chối và lỗi hoàn tiền không tiêu hao.

## Luồng vận hành đơn ship và xác nhận nhận hàng (07/12/2026)
- Nguồn hành vi/điều kiện: `customer_rules.txt` mục `[delivery]` và `[delivery_dispatch]`; thao tác: `customer_layout.txt` phần Giỏ hàng/Đặt ship, Lịch sử giao dịch và Xác nhận nhận đơn ship; tư vấn: `website_knowledge.txt` mục Luồng đơn ship; `/profile/orders` được lập chỉ mục với `delivery`, `delivery_dispatch` và `booking_delivery_transfer` trong `CustomerWebsiteKnowledge::PAGE_TOPICS`.
- `/cart/deliveries`, `/profile/orders`, `CourierDeliveryController`, `OrderWorkflowController`, `Delivery`, `Stock` cùng mô tả trạng thái và hành động nhận hàng. Đơn không hẹn giữ trống các mốc dự kiến tới lúc bếp bắt đầu; mốc nấu thực tế tách khỏi ETA.
- Admin công bố đơn `prepared`; shipper claim riêng; admin bắt đầu giao → shipper báo tới (trạng thái giữ `shipping`) → admin xác nhận hàng đến → khách xác nhận hoàn tất. Không cập nhật `script_nodes.json`: đường kịch bản chatbot không đổi.

## Nguồn kho liên kết đơn (08/12/2026)

| Nguồn | Nội dung kiểm chứng |
| --- | --- |
| `InventoryLedgerService`, `StockDocumentService`, `Stock`, `SellableDishService` | Giữ và xuất theo lô; phiếu chế biến gắn cùng đơn; chặn nguyên liệu ngừng dùng; không trừ lần nữa khi giao/hoàn tất |
| `StockDocumentController`, `InventoryWorkspace` | Phiếu nhập/xuất và PDF chỉ trong Admin, không có đường đi mới cho khách |

Chỉ mục `stock` của các trang món/đặt bàn/giao hàng tiếp tục sử dụng; kịch bản điều hướng khách không thay đổi.

- Ngày 09/12/2026: đối chiếu mốc giữ nguyên liệu tại Admin/OrderWorkflowController::booking/delivery, VnpayController và Stock; cập nhật customer_rules.txt, customer_layout.txt, website_knowledge.txt. Thanh toán không giữ, Admin duyệt mới giữ, bếp nhận nấu mới trừ tồn.

Chi tiết món phía khách: hành vi tải món chính/không chuyển nhầm món được đối chiếu từ `frontend/src/pages/Menu/DishDetailPage.jsx`, `frontend/src/pages/Menu/dishDetailData.js` và cổng bán `DishController::show`; cập nhật trong ba tài liệu kiến thức khách.

| Trạng thái Đơn bị từ chối và hoàn VNPay trước khi từ chối | `BookingsPage.jsx`, `DeliveriesPage.jsx`, `OrdersPage.jsx`, hai tab Admin Orders | `AdminOrderRejectionService`, `Admin_RefundController::complete`, `VnpayRefundService`; thông tin hoàn tiền tách khỏi trạng thái nghiệp vụ |

| Mã hóa đơn và xác nhận nhận tiền khi nhà hàng từ chối | `CustomerRefundsPage.jsx`, `AdminRefundsTab.jsx` | `RefundController::mine/confirmReceived`, `Admin_RefundController::index/complete`; trạng thái xử lý, phân trang và bill_id |

| Từ chối đơn bằng thanh toán sandbox và trạng thái nhận hoàn | `SandboxRejectionCheckout`, `AdminOrderRejectionService`, `VnpayController` | `RejectionResultPage`, `refundPaymentStatus.js`, các trang đơn Admin/khách và `CustomerRefundsPage`; xác thực chữ ký/số tiền trước rejected, refunded |

| Món xóa mềm và lịch sử còn nguyên | `Dish` (SoftDeletes), `DishController::deleteDish`, `OrderItem::dish`, `Rating::dish`, `SellableDishService` | Món đã xóa không bán/đánh giá mới; liên kết lịch sử vẫn truy xuất được. Không thêm giao diện khách |

| Form hủy ship đồng nhất đặt bàn, lỗi Việt/Anh | `DeliveriesPage::confirmCancelOrder`, `RefundController::requestCancellation` | Bốn trường nhận hoàn được gửi đầy đủ; kiểm tra backend trả lỗi đúng ngôn ngữ, form giữ dữ liệu khi lỗi |

| Kiểm tra ứng viên gợi ý theo yêu thích | `GeminiChatbotService::recommendDishesByFavorites`, `RecommendationController` | Schema giới hạn mã ứng viên; backend kiểm tra tập ứng viên, trùng/thiếu và điểm số trước khi xếp hạng, ánh xạ về ID món; giữ nguyên giao diện và rubric |

## Rà soát kiến thức đặt ship và chuông (14/12/2026)
- Đối chiếu `DeliveriesPage.jsx`, `EditDeliveryModal.jsx`, `Delivery`, `DeliveryController`, `OrderWorkflowController`, `DeliveryReceiptController`, `CourierDeliveryController`, `UserNotificationService` và `UserNotificationController`.
- `customer_rules.txt` và `customer_layout.txt` ghi rõ dòng “Sớm nhất” tự tính lại theo số phần trong giỏ; shipper claim không đổi trạng thái; admin xác nhận hàng đến mới chuyển `awaiting_customer`; khách nhận thông báo có `bill_id` và xác nhận để hoàn tất.
- `website_knowledge.txt` đã sửa trạng thái giao sang token lowercase theo database, nêu email arrival chỉ gửi khi user bật tùy chọn, và bỏ mô tả nhánh giao thất bại/ngoại lệ không còn trong workflow.
- Chuông tải 10 thông báo mới nhất trước, nút “Xem thêm” lấy 10 tin cũ hơn. `/cart/deliveries`, `/profile/orders` và `/profile` được bổ sung topic phù hợp trong `CustomerWebsiteKnowledge::PAGE_TOPICS`.
- Không đổi tuyến thao tác chatbot; không cần cập nhật `script_nodes.json`.

## Vị trí nút booking và trạng thái nhận hoàn (14/12/2026)
- `customer_rules.txt` và `customer_layout.txt` ghi nút “Khách đã đến” và “Khách muốn về” nằm ở góc dưới phải thẻ đơn tại Giỏ hàng → Đặt bàn và Hồ sơ → Lịch sử giao dịch; đây là tín hiệu khách gửi nhà hàng, tự hết sau khi admin cập nhật trạng thái.
- Nút khách báo đến chỉ được dùng trong ngày đặt sau khi nhà hàng nhận đơn; admin xác nhận từ start_time mới đổi trạng thái. Khách báo muốn về sau khi admin xác nhận khách đến; admin hoàn tất hoặc ghi nhận bồi thường thì tín hiệu không còn hiện.
- Trạng thái hoàn `refunded` được diễn đạt “Đã ghi nhận hoàn tiền · chờ khách xác nhận”; nút xác nhận chỉ dùng sau khi khách thực sự nhận tiền. Mô phỏng VNPay sandbox local không phải bằng chứng tiền đã được ngân hàng chuyển thật.
- Không thêm PAGE_TOPICS vì `/cart/bookings`, `/profile/orders` và `/profile/refunds` đã có chủ đề booking/history/payment cần thiết; không đổi `script_nodes.json` vì lộ trình chatbot không đổi.
