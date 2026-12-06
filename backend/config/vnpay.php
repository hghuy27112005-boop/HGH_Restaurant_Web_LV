<?php

return [
    'tmn_code'    => env('VNPAY_TMN_CODE'),
    'hash_secret' => env('VNPAY_HASH_SECRET'),
    'url'         => env('VNPAY_URL', 'https://sandbox.vnpayment.vn/paymentv2/vpcpay.html'),
    'return_url'  => env('VNPAY_RETURN_URL'),
    // A browser return is not authoritative in production. Enable settlement only for an explicitly opted-in local demo.
    'local_return_settlement' => filter_var(env('VNPAY_LOCAL_RETURN_SETTLEMENT', false), FILTER_VALIDATE_BOOL),
    'api_url'     => env('VNPAY_API_URL', 'https://sandbox.vnpayment.vn/merchant_webapi/api/transaction'),
    'api_ip'      => env('VNPAY_API_IP'),
    'version'     => '2.1.0',
    'locale'      => 'vn',
    'curr_code'   => 'VND',
];
