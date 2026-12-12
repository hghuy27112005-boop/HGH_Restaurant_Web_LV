<?php

namespace Tests\Feature;

use App\Models\PasswordResetOtp;
use App\Models\User;
use App\Services\ChatVisualContext;
use App\Services\CustomerWebsiteKnowledge;
use Tests\TestCase;

class CustomerWebsiteKnowledgeTest extends TestCase
{
    public function test_seating_guidance_distinguishes_modal_drafts_from_saved_choices_and_payment(): void
    {
        $knowledge = app(CustomerWebsiteKnowledge::class)->load('/cart/bookings');
        foreach (['Thay đổi lựa chọn bàn', 'Xác nhận lựa chọn / Confirm selection', 'giữ nguyên toàn bộ lựa chọn', 'Xác nhận lựa chọn không phải xác nhận đặt bàn hay thanh toán', 'không đếm ngược hoặc tự quay về bước 1'] as $fact) {
            $this->assertStringContainsString($fact, $knowledge['focus']);
        }
        $this->assertStringContainsString('BẢNG CHỌN BÀN RIÊNG', $knowledge['layout']);
        $this->assertStringContainsString('LỰA CHỌN TẠM VÀ XÁC NHẬN', $knowledge['guidance']);
        $this->assertStringContainsString('“Tầng giữa” / “middle floor” có thể là tầng 1 hoặc tầng 2', $knowledge['focus']);
    }

    public function test_booking_focus_distinguishes_redundant_tables_from_necessary_unused_seats(): void
    {
        $knowledge = app(CustomerWebsiteKnowledge::class)->load('/cart/bookings');
        foreach (['20 khách chọn 10+10+15', '21 khách chọn 10+10+10', 'Giám sát AI hoạt động tự động', 'Áp dụng phương án', 'Backend quyết định hợp lệ độc lập với Gemini'] as $fact) {
            $this->assertStringContainsString($fact, $knowledge['focus']);
        }
        $this->assertStringContainsString('GIÁM SÁT SỐ BÀN', $knowledge['layout']);
        $this->assertStringContainsString('GIẢI THÍCH CHỌN THỪA BÀN', $knowledge['guidance']);
    }

    public function test_booking_photo_guidance_is_in_the_page_focus_without_inventing_table_locations(): void
    {
        $knowledge = app(CustomerWebsiteKnowledge::class)->load('/cart/bookings');
        $this->assertStringContainsString('[space]', $knowledge['focus']);
        $this->assertStringContainsString('[seating]', $knowledge['focus']);
        $this->assertStringContainsString('Hỗ trợ chọn bàn', $knowledge['focus']);
        foreach (['Khám phá không gian nhà hàng', 'banner trang chủ', 'Tự chọn trên sơ đồ', 'Choose table', 'không suy đoán', 'Ảnh minh họa'] as $fact) {
            $this->assertStringContainsString($fact, $knowledge['focus']);
        }
        $this->assertStringContainsString('Không còn thẻ Khám phá không gian nhà hàng trong Đặt bàn hoặc Đặt ship', $knowledge['layout']);
        $this->assertStringContainsString('ẢNH KHÔNG GIAN TRÊN TRANG CHỦ', $knowledge['layout']);
        $this->assertStringContainsString('TƯ VẤN XEM KHÔNG GIAN VÀ BÀN', $knowledge['guidance']);
    }

    public function test_every_customer_frontend_route_has_knowledge_and_safe_page_context(): void
    {
        $app = file_get_contents(base_path('../frontend/src/App.jsx'));
        preg_match_all('/<Route path="(\/[^"*]*)"/', $app, $absolute);
        $routes = array_filter($absolute[1], fn ($route) => !str_starts_with($route, '/admin')
            && !str_starts_with($route, '/courier') && $route !== '/kitchen');
        foreach (['/profile', '/cart'] as $parent) {
            preg_match('/<Route path="' . preg_quote($parent, '/') . '"[^\n]*>\s*([\s\S]*?)<\/Route>/', $app, $group);
            $this->assertNotEmpty($group, 'Cannot inspect frontend route group ' . $parent);
            preg_match_all('/<Route path="([^\/][^"]*)"/', $group[1], $children);
            foreach ($children[1] as $child) $routes[] = $parent . '/' . $child;
        }
        $knowledge = app(CustomerWebsiteKnowledge::class);
        $visual = app(ChatVisualContext::class);
        foreach (array_unique($routes) as $route) {
            $route = str_replace('/:id?', '', $route);
            $this->assertArrayHasKey($route, CustomerWebsiteKnowledge::PAGE_TOPICS);
            $this->assertSame($route, $visual->page($route));
            $this->assertNotEmpty($knowledge->load($route)['focus'], 'Missing facts for ' . $route);
        }
        $this->assertSame('/dish-details/29', $visual->page('/dish-details/29'));
        foreach (['/admin/menu', '/courier/deliveries', '/kitchen', '/settings', '/notifications', '/dish-details/not-an-id', '/menu?secret=123'] as $route) {
            $this->assertNull($visual->page($route));
            $this->assertSame('', $knowledge->load($route)['focus']);
        }
        $this->assertSame('', $knowledge->load(null)['focus']);
    }

    public function test_numeric_limits_in_advice_follow_the_actual_backend_constants(): void
    {
        $rules = app(CustomerWebsiteKnowledge::class)->load('/forgot-password')['rules'];
        $this->assertDoesNotMatchRegularExpression('/\{\{[a-z_]+\}\}/', $rules);
        foreach ([
            'Mã có hiệu lực ' . PasswordResetOtp::OTP_MINUTES . ' phút',
            'xin mã mới sau ' . PasswordResetOtp::RESEND_SECONDS . ' giây',
            'Nhập sai tổng ' . PasswordResetOtp::MAX_WRONG_ATTEMPTS . ' lần',
            'chức năng này ' . PasswordResetOtp::BLOCK_HOURS . ' giờ',
            'có hạn ' . PasswordResetOtp::RESET_TOKEN_MINUTES . ' phút',
            'Có ' . User::WEEKLY_ATTEMPTS . ' lượt SỬA',
            '20 phút + 10 phút cho mỗi phần',
            'thời điểm muộn hơn giữa hiện tại và 07:00',
            'Không cộng thời gian chờ thanh toán hay đệm cố định',
        ] as $fact) $this->assertStringContainsString($fact, $rules);
    }

    public function test_booking_prep_and_rejection_refund_guidance_matches_current_workflow(): void
    {
        $knowledge = app(CustomerWebsiteKnowledge::class)->load('/cart/bookings');
        $this->assertStringContainsString('Đặt bàn luôn phải có ít nhất một món đặt trước', $knowledge['rules']);
        $this->assertStringNotContainsString('Đặt bàn không món', $knowledge['rules']);
        $this->assertStringContainsString('khi giỏ trống, vùng bảng được thay bằng trạng thái giỏ trống, icon giỏ và nút Đến Menu', $knowledge['layout']);
        $this->assertStringContainsString('20 phút + 10 phút cho mỗi phần', $knowledge['rules']);
        $this->assertStringContainsString('không phải khách hủy', $knowledge['rules']);
        $this->assertStringContainsString('Admin ghi nhận đang xử lý rồi ghi nhận đã hoàn', $knowledge['rules']);
        $this->assertStringContainsString('Nếu đến end_time mà chưa có đủ cả khách báo đến lẫn admin xác nhận đến', $knowledge['rules']);
        $this->assertStringContainsString('không có phí đóng gói hoặc bước thanh toán thêm', $knowledge['rules']);
    }

    public function test_page_focus_contains_cross_page_prerequisites_without_losing_the_complete_map(): void
    {
        $service = app(CustomerWebsiteKnowledge::class);
        $dish = $service->load('/dish-details/29');
        $this->assertSame($service->load('/dish-details')['focus'], $dish['focus']);
        $this->assertStringContainsString('[recipes]', $dish['focus']);
        $this->assertStringContainsString('[rating]', $dish['focus']);
        $delivery = $service->load('/cart/deliveries');
        foreach (['[delivery]', '[modify]', '[cancel]', '[payment]', '[stock]'] as $topic) {
            $this->assertStringContainsString($topic, $delivery['focus']);
        }
        $this->assertSame($dish['rules'], $delivery['rules']);
        $this->assertSame($dish['layout'], $delivery['layout']);
        $this->assertStringNotContainsString('=== CHỨC NĂNG QUẢN TRỊ', $dish['guidance']);
    }

    public function test_button_scripts_only_link_to_supported_customer_pages_and_existing_nodes(): void
    {
        $nodes = json_decode(file_get_contents(resource_path('chatbot/script_nodes.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($nodes as $node) {
            $this->assertNotEmpty($node['intentSummary']);
            foreach ($node['options'] ?? [] as $option) {
                $this->assertArrayHasKey($option['id'], $nodes);
                if (($option['action']['type'] ?? '') === 'navigate') {
                    $this->assertArrayHasKey($option['action']['path'], CustomerWebsiteKnowledge::PAGE_TOPICS);
                }
            }
        }
    }
}
