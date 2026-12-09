<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Bakong Open API Environment & Base URL
    |--------------------------------------------------------------------------
    | Supported environments: "sit" (NBC sandbox testing) or "production"
    */
    'env' => env('BAKONG_ENV', 'sit'),

    'base_url' => env('BAKONG_API_URL')
        ?: (strtolower((string) env('BAKONG_ENV', 'sit')) === 'production'
            ? 'https://api-bakong.nbc.gov.kh'
            : 'https://sit-api-bakong.nbc.org.kh'),

    /*
    |--------------------------------------------------------------------------
    | Bakong Open API Bearer Token (Backend-only, never expose to frontend)
    |--------------------------------------------------------------------------
    */
    'api_token' => env('BAKONG_API_TOKEN', ''),
    'verify_email' => env('BAKONG_VERIFY_EMAIL', ''),

    /*
    |--------------------------------------------------------------------------
    | Merchant / Receiving Bakong Account Details
    |--------------------------------------------------------------------------
    | merchant_type: "individual" or "merchant"
    */
    'merchant_type' => env('BAKONG_MERCHANT_TYPE', 'individual'),
    'account_id' => env('BAKONG_ACCOUNT_ID', 'abaakhppxxx@abaa'),
    'merchant_name' => env('BAKONG_MERCHANT_NAME', 'PHANET THAI'),
    'merchant_city' => env('BAKONG_MERCHANT_CITY', 'Phnom Penh'),
    'merchant_id' => env('BAKONG_MERCHANT_ID', ''),
    'acquiring_bank' => env('BAKONG_ACQUIRING_BANK', 'ABA Bank'),
    'account_information_usd' => env('BAKONG_ACCOUNT_INFO_USD', '008270003'),
    'account_information_khr' => env('BAKONG_ACCOUNT_INFO_KHR', '008270004'),
    'aba_p2p_tag' => env('BAKONG_ABA_P2P_TAG', '40600006abaP2P01121C581E642939020900827000403090082700030404Dual'),
    'mobile_number' => env('BAKONG_MOBILE_NUMBER', ''),
    'store_label' => env('BAKONG_STORE_LABEL', 'Elixir Botanique'),
    'terminal_label' => env('BAKONG_TERMINAL_LABEL', 'Web Checkout'),

    /*
    |--------------------------------------------------------------------------
    | Payment Timing & Security
    |--------------------------------------------------------------------------
    */
    'qr_expiry_minutes' => (int) env('BAKONG_QR_EXPIRY_MINUTES', 5),
    'timeout_seconds' => (int) env('BAKONG_API_TIMEOUT', 10),
    'connect_timeout_seconds' => (int) env('BAKONG_API_CONNECT_TIMEOUT', 5),
];
