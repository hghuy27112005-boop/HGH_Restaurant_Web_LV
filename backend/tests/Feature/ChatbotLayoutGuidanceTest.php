<?php

namespace Tests\Feature;

use App\Services\GeminiChatbotService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChatbotLayoutGuidanceTest extends TestCase
{
    public function test_multiple_customer_intents_return_separate_reply_parts_and_keep_steps_together(): void
    {
        Http::preventStrayRequests();
        $parts = ["Bạn mở Đặt ship.\nBước 1: Nhập địa chỉ.\nBước 2: Kiểm tra phí.", 'Bạn mở Trang cá nhân để đổi mật khẩu.'];
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [[
            'text' => json_encode(['reply' => implode("\n\n", $parts), 'reply_parts' => $parts], JSON_UNESCAPED_UNICODE),
        ]]]]]])]);

        $result = app(GeminiChatbotService::class)->answerFreeform('Chỉ tôi đặt ship và đổi mật khẩu', 'vi');

        $this->assertSame($parts, $result['reply_parts']);
        $this->assertSame(implode("\n\n", $parts), $result['reply']);
        Http::assertSent(fn ($request) => str_contains($request['contents'][0]['parts'][0]['text'], 'reply_parts'));
    }

    public function test_unclear_crops_get_a_clarification_instead_of_an_out_of_scope_rejection(): void
    {
        Http::preventStrayRequests();
        $image = ['mimeType' => 'image/png', 'data' => base64_encode('cropped screenshot transport')];
        Http::fakeSequence()
            ->push(['candidates' => [['content' => ['parts' => [['text' => '{"decision":"off_topic","audience":"uncertain"}']]]]]])
            ->push(['candidates' => [['content' => ['parts' => [['text' => '{"decision":"allow","audience":"staff"}']]]]]])
            ->push(['candidates' => [['content' => ['parts' => [['text' => '{"reply":"Read the invoice","visual_audience":"uncertain","invoice_action":"open"}']]]]]]);

        $adviser = app(GeminiChatbotService::class);
        $this->assertSame('unclear_image', $adviser->moderateChat('', $image)['decision']);
        $this->assertSame('off_topic', $adviser->moderateChat('', $image)['decision']);

        $result = $adviser->answerFreeform('Open invoice HD-123 in this image', 'en', [], [[
            'invoice_code' => 'HD-123', 'image_message_id' => 1,
        ]], [$image], ['images_attached_this_turn' => 1]);
        $this->assertStringContainsString('heading and the buttons', $result['reply']);
        $this->assertSame('none', $result['invoice_action']);
        $this->assertNull($result['suggested_route']);
        Http::assertSentCount(3);
    }

    public function test_ballot_screenshot_gets_customer_layout_and_rules_in_both_languages(): void
    {
        Http::preventStrayRequests();
        $image = ['mimeType' => 'image/png', 'data' => base64_encode('ballot screenshot transport')];
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [[
            'text' => json_encode(['reply' => 'Ballot screen advice', 'visual_audience' => 'customer',
                'ballot_question' => 'A misclassified result question with no caption']),
        ]]]]]])]);

        foreach (['vi' => 'Vietnamese', 'en' => 'English'] as $language => $outputLanguage) {
            $result = app(GeminiChatbotService::class)->answerFreeform('', $language, [], [], [$image], [
                'current_page' => '/profile/ratings', 'images_attached_this_turn' => 1,
            ]);
            $this->assertSame('Ballot screen advice', $result['reply']);
            $this->assertArrayNotHasKey('ballot_question', $result);
            Http::assertSent(function ($request) use ($image, $outputLanguage) {
                $parts = $request['contents'][0]['parts'];
                return $parts[1]['inlineData'] === $image
                    && str_contains($parts[0]['text'], 'ĐỀ XUẤT VÀ BÌNH CHỌN MÓN MỚI PHÍA KHÁCH')
                    && str_contains($parts[0]['text'], 'Receive daily vote ticket')
                    && str_contains($parts[0]['text'], 'Submit dish suggestion')
                    && !str_contains($parts[0]['text'], 'điểm tích lũy')
                    && str_contains($parts[0]['text'], 'entirely in '.$outputLanguage)
                    && str_contains($parts[0]['text'], '"new_image_without_request":true');
            });
        }
    }

    public function test_ballot_answer_does_not_reuse_invoice_data_or_invent_rewards(): void
    {
        Http::preventStrayRequests();
        $answer = 'Kết quả bình chọn chỉ công bố món đứng đầu của kỳ.';
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [[
            'text' => json_encode(['reply' => $answer, 'ballot_help' => true, 'ballot_question' => null]),
        ]]]]]])]);
        $result = app(GeminiChatbotService::class)->answerFreeform(
            'Kết quả bình chọn tháng này được công bố ở đâu?',
            'vi',
            [['sender' => 'user', 'content' => 'Hóa đơn HD-12345 của mình.']],
            [['invoice_code' => 'HD-12345', 'subtotal' => 120000]]
        );
        $this->assertSame($answer, $result['reply']);
    }

    public function test_ballot_prize_policy_reaches_general_and_result_answers_in_both_languages(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [[
            'text' => json_encode(['reply' => 'Ballot advice']),
        ]]]]]])]);
        foreach (['vi', 'en'] as $language) {
            app(GeminiChatbotService::class)->answerFreeform(
                $language === 'vi' ? 'Trúng giải nhất được thưởng gì?' : 'Is there a prize for first place?',
                $language, [['sender' => 'bot', 'content' => 'The winner receives 3000 points.']], [], [],
                ['current_page' => '/profile/ratings']
            );
        }
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $prompt = $request['contents'][0]['parts'][0]['text'];
            $this->assertBallotPrizePolicy($prompt);
            $this->assertStringNotContainsString('điều kiện nhận thưởng chung', $prompt);
        }

        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'Winning dish result']]]]]])]);
        foreach (['vi', 'en'] as $language) {
            app(GeminiChatbotService::class)->answerDishVoteInquiry(
                $language === 'vi' ? 'Ai trúng giải nhất?' : 'Who won first place?',
                $language, [], [], '2026-12-10'
            );
        }
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertBallotPrizePolicy($request['contents'][0]['parts'][0]['text']);
        }
    }

    private function assertBallotPrizePolicy(string $prompt): void
    {
        $this->assertStringContainsString('Bình chọn món mới chỉ công nhận món trúng giải nhất, không có phần thưởng.', $prompt);
        $this->assertStringContainsString('không tự đề cập phần thưởng hoặc việc không có phần thưởng', $prompt);
        $this->assertStringContainsString('Chỉ khi khách hỏi trực tiếp về phần thưởng, trả lời rõ là không có', $prompt);
        $this->assertStringContainsString('kể cả khi lịch sử chat từng nói có thưởng', $prompt);
    }

    public function test_layout_and_completed_steps_reach_the_adviser_in_both_languages(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [[
            'text' => json_encode(['reply' => 'Layout advice', 'visual_audience' => 'customer']),
        ]]]]]])]);

        foreach (['vi', 'en'] as $language) {
            $message = $language === 'vi'
                ? 'Chọn món rồi, chỉ thấy đánh giá. Chia sẻ công thức ở đâu?'
                : 'I picked a dish and only see reviews. Where is Share a recipe?';
            $history = [['sender' => 'user', 'content' => 'I already selected the dish.']];
            $result = app(GeminiChatbotService::class)->answerFreeform($message, $language, $history, [], [], [
                'current_page' => '/profile/ratings', 'images_attached_this_turn' => 0,
            ]);
            $this->assertSame('Layout advice', $result['reply']);
            Http::assertSent(function ($request) use ($message) {
                $prompt = $request['contents'][0]['parts'][0]['text'];
                return str_contains($prompt, $message)
                    && str_contains($prompt, 'I already selected the dish.')
                    && str_contains($prompt, 'ƯU TIÊN Ý ĐỊNH TÌM VỊ TRÍ')
                    && str_contains($prompt, file_get_contents(resource_path('chatbot/customer_layout.txt')))
                    && !str_contains($prompt, '=== CHỨC NĂNG QUẢN TRỊ VÀ LIÊN HỆ VỚI TRẢI NGHIỆM KHÁCH ===');
            });
        }
    }

    public function test_new_screenshot_gets_layout_without_stale_visual_error_context(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [[
            'text' => json_encode(['reply' => 'New screen advice', 'visual_audience' => 'customer']),
        ]]]]]])]);
        $image = ['mimeType' => 'image/png', 'data' => base64_encode('test image transport')];
        app(GeminiChatbotService::class)->answerFreeform('', 'vi', [
            ['sender' => 'user', 'content' => 'STALE_ERROR_FROM_ANOTHER_SCREEN'],
        ], [], [$image], [
            'current_page' => '/menu', 'images_attached_this_turn' => 1,
            'previous_visual_summary' => 'STALE_SUMMARY_FROM_ANOTHER_SCREEN',
        ]);
        Http::assertSent(function ($request) use ($image) {
            $parts = $request['contents'][0]['parts'];
            return $parts[1]['inlineData'] === $image
                && str_contains($parts[0]['text'], 'THỰC ĐƠN / MENU (/menu)')
                && str_contains($parts[0]['text'], 'Không thấy trong ảnh cắt/khung nhìn không có nghĩa không có trên trang.')
                && !str_contains($parts[0]['text'], 'STALE_ERROR_FROM_ANOTHER_SCREEN')
                && !str_contains($parts[0]['text'], 'STALE_SUMMARY_FROM_ANOTHER_SCREEN');
        });
    }

    public function test_elliptical_followup_keeps_latest_exchange_after_page_facts_even_on_an_unrelated_page(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [[
            'text' => json_encode(['reply' => 'Follow-up advice', 'visual_audience' => 'customer']),
        ]]]]]])]);
        foreach ([
            ['vi', 'làm sao để có pdf của hóa đơn', 'Bấm Lưu hóa đơn ở Lịch sử giao dịch rồi chọn Xuất PDF.', 'chỉ có 1 cách thôi hả'],
            ['en', 'How do I get the invoice PDF?', 'Open Save invoice in Transaction history and choose Export PDF.', 'Is that the only way?'],
        ] as [$language, $question, $answer, $followup]) {
            app(GeminiChatbotService::class)->answerFreeform($followup, $language, [
                ['sender' => 'user', 'content' => 'An older topic about reviews'],
                ['sender' => 'bot', 'content' => 'An older answer about sharing recipes'],
                ['sender' => 'user', 'content' => $question],
                ['sender' => 'bot', 'content' => $answer],
            ], [], [], ['current_page' => '/profile/ratings', 'images_attached_this_turn' => 0]);
            Http::assertSent(function ($request) use ($question, $answer, $followup) {
                $prompt = $request['contents'][0]['parts'][0]['text'];
                $historyAt = strpos($prompt, 'NGỮ CẢNH HỘI THOẠI NGAY TRƯỚC CÂU HIỆN TẠI');
                $questionAt = strpos($prompt, $question, $historyAt);
                $answerAt = strpos($prompt, $answer, $historyAt);
                $currentAt = strpos($prompt, 'LỜI NHẮN HIỆN TẠI CẦN TRẢ LỜI');
                return $historyAt > strpos($prompt, 'Nhóm quy định liên quan đến trang đang mở')
                    && $questionAt > $historyAt && $answerAt > $questionAt && $currentAt > $answerAt
                    && str_contains(substr($prompt, $currentAt), $followup)
                    && str_contains($prompt, '/payment-result:')
                    && str_contains($prompt, 'Lưu hóa đơn chỉ dùng được khi đã xác nhận')
                    && str_contains($prompt, 'Không mở đầu máy móc');
            });
        }
    }
}
