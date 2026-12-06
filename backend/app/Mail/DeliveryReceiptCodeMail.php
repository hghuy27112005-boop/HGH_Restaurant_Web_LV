<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class DeliveryReceiptCodeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $code, public string $language = 'vi')
    {
        $this->language = $language === 'en' ? 'en' : 'vi';
    }

    public function build()
    {
        $english = $this->language === 'en';
        return $this->subject($english ? 'Your HGH delivery verification code' : 'Mã xác nhận nhận hàng HGH của bạn')
            ->html('<p>' . ($english ? 'Give this code to the courier only after receiving your order and paying the delivery fee.' : 'Chỉ đọc mã này cho shipper sau khi đã nhận món và thanh toán phí giao hàng.')
                . '</p><p style="font-size:28px;font-weight:bold;letter-spacing:6px">' . e($this->code) . '</p><p>'
                . ($english ? 'This code expires in 5 minutes. HGH staff will never ask you to send it before handoff.' : 'Mã hết hạn sau 5 phút. Nhân viên HGH sẽ không yêu cầu bạn gửi mã trước khi bàn giao.')
                . '</p>');
    }
}
