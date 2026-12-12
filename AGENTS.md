# Quy tắc phát triển HGH Restaurant

- Migration theo quy ước mỗi file tạo một bảng gốc. Khi đổi cấu trúc bảng, sửa trực tiếp migration `create_*` của bảng đó; không tạo file `add_*`/`alter_*` bổ sung. Dữ liệu mẫu và bố trí mặc định đặt trong seeder. Dự án hiện dùng `migrate:fresh --seed` để áp dụng các thay đổi này; không tự chạy reset database đang dùng nếu người dùng chưa yêu cầu.

- Mọi giao diện mới hoặc thay đổi phải dùng tốt trên mobile, tablet và desktop; tránh tràn ngang, bảo đảm nút dễ chạm và hộp thoại cuộn được.
- Hỗ trợ đầy đủ tiếng Việt và tiếng Anh qua i18next. Nội dung quản trị hiển thị cho khách phải có hai ngôn ngữ; không để sót nhãn, trạng thái rỗng, lỗi hoặc chú thích ảnh.
- Song ngữ là hiển thị đúng một ngôn ngữ theo setting hiện tại; không ghép Việt/Anh thành phụ đề, kể cả tên nguyên liệu, lỗi và modal. Chỉ form biên soạn mới có hai ô tên Việt/Anh riêng.
- Hỗ trợ giao diện sáng/tối theo `html[data-theme]` hiện có, kể cả biểu mẫu, trạng thái rỗng và hộp thoại.
- Khi thêm hoặc thay đổi tính năng phía khách, cập nhật đồng thời kiến thức chatbot: `backend/resources/chatbot/customer_rules.txt` (hành vi/điều kiện), `customer_layout.txt` (vị trí/thao tác), `website_knowledge.txt` (hướng dẫn tư vấn) và chỉ mục `CustomerWebsiteKnowledge::PAGE_TOPICS` khi cần. Cập nhật bảng nguồn trong `backend/resources/chatbot/README.md`; cập nhật `script_nodes.json` nếu đường đi kịch bản thay đổi. Không mô tả tính năng chưa thực hiện hoặc suy đoán dữ liệu hiện tại.
- Ảnh chưa có thì hiển thị trạng thái trống. Ảnh minh họa phải được ghi rõ; không giới thiệu ảnh tạo sinh hoặc ảnh mẫu là ảnh thực tế của nhà hàng/bàn.
