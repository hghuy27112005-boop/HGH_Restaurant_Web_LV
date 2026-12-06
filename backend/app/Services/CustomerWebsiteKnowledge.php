<?php

namespace App\Services;

use App\Models\PasswordResetOtp;
use App\Models\User;

/** Customer-only facts: no account queries, warehouse data, secrets or staff instructions. */
class CustomerWebsiteKnowledge
{
    public const PAGE_TOPICS = [
        '/' => ['contact', 'menu', 'settings'],
        '/menu' => ['menu', 'pricing', 'recipes', 'stock'],
        '/updates' => ['seating', 'space', 'booking', 'promotion'],
        '/dish-details' => ['recipes', 'menu', 'pricing', 'rating', 'stock'],
        '/cart' => ['pricing', 'booking', 'delivery', 'modify', 'cancel', 'payment'],
        '/cart/bookings' => ['seating', 'space', 'pricing', 'booking', 'modify', 'cancel', 'payment', 'stock'],
        '/cart/deliveries' => ['pricing', 'delivery', 'modify', 'cancel', 'payment', 'stock'],
        '/profile' => ['profile', 'access', 'settings', 'ballot', 'cancel', 'modify', 'booking', 'delivery'],
        '/profile/orders' => ['pricing', 'history', 'payment', 'modify', 'cancel', 'booking', 'delivery', 'delivery_receipt'],
        '/profile/ratings' => ['rating', 'menu', 'ballot'],
        '/login' => ['access'],
        '/forgot-password' => ['access'],
        '/payment-result' => ['payment', 'history'],
        '/profile/refunds' => ['cancel', 'history'],
    ];

    public function load(?string $page): array
    {
        $rules = strtr($this->read('customer_rules.txt'), [
            '{{weekly_attempts}}' => (string) User::WEEKLY_ATTEMPTS,
            '{{otp_minutes}}' => (string) PasswordResetOtp::OTP_MINUTES,
            '{{otp_resend_seconds}}' => (string) PasswordResetOtp::RESEND_SECONDS,
            '{{otp_wrong_attempts}}' => (string) PasswordResetOtp::MAX_WRONG_ATTEMPTS,
            '{{otp_block_hours}}' => (string) PasswordResetOtp::BLOCK_HOURS,
            '{{reset_minutes}}' => (string) PasswordResetOtp::RESET_TOKEN_MINUTES,
            '{{receipt_minutes}}' => (string) \App\Models\DeliveryReceiptCode::TTL_MINUTES,
        ]);
        $key = is_string($page) && preg_match('#^/dish-details/\d+$#', $page) ? '/dish-details' : $page;
        // Focus is only an index into the complete facts, never a keyword-based answer.
        // The current request can change topic even if the browser still shows an older page.
        $sections = [];
        preg_match_all('/^\[([a-z_]+)\] ([\s\S]*?)(?=^\[[a-z_]+\] |\z)/m', $rules, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) $sections[$match[1]] = trim($match[2]);
        $focus = [];
        foreach (self::PAGE_TOPICS[$key ?? ''] ?? [] as $topic) {
            if (isset($sections[$topic])) $focus[] = '[' . $topic . '] ' . $sections[$topic];
        }
        return [
            'guidance' => $this->read('website_knowledge.txt'),
            'rules' => $rules,
            'layout' => $this->read('customer_layout.txt'),
            'focus' => implode("\n\n", $focus),
        ];
    }

    private function read(string $name): string
    {
        return file_get_contents(resource_path('chatbot/' . $name));
    }
}
