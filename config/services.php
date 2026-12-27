<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'africastalking' => [
        'username' => env('AT_USERNAME', 'sandbox'),
        'api_key' => env('AT_API_KEY'),
        'sender_id' => env('AT_SENDER_ID') ?: 'QFOURI',
        'promo_sender_id' => env('AT_PROMO_SENDER_ID') ?: 'QFOURIPROMO',
        'base_url' => env('AT_BASE_URL', 'https://api.africastalking.com'),
        'dry_run' => env('AT_DRY_RUN', true),
    ],

    'sms' => [
        'base_cost' => (float) env('SMS_BASE_COST', 5.80),
        'markup_percent' => (float) env('SMS_MARKUP_PERCENT', 10.0),
    ],

    'paystack' => [
        'secret_key' => env('PAYSTACK_SECRET_KEY'),
        'public_key' => env('PAYSTACK_PUBLIC_KEY'),
        'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
    ],

    'rexpay' => [
        'base_url' => env('REXPAY_PGS_BASE_URL', env('GATEWAY_BASE_URL', env('REXPAY_BASE_URL', 'https://pgs.globalaccelerex.com'))),
        'cps_base_url' => env('REXPAY_CPS_BASE_URL', env('GATEWAY_CPS_BASE_URL')),
        'client_id' => env('REXPAY_USERNAME', env('GATEWAY_CLIENT_ID', env('REXPAY_CLIENT_ID'))),
        'secret_key' => env('REXPAY_SECRET_KEY', env('GATEWAY_SECRET_KEY')),
        'events_webhook_url' => env('REXPAY_EVENTS_WEBHOOK_URL'),
        'hosting_webhook_url' => env('REXPAY_HOSTING_WEBHOOK_URL'),
    ],

    'squad' => [
        'secret_key' => env('SQUAD_SECRET_KEY'),
        'public_key' => env('SQUAD_PUBLIC_KEY'),
        'base_url' => env('SQUAD_BASE_URL', 'https://api-d.squadco.com'),
    ],

    'ussd' => [
        'modern_lottery_url' => env('MODERN_LOTTERY_USSD_URL', 'https://api.modernlotterynigeria.com/9999/bettingW/ussd/callback'),
        'default_cost' => (float) env('USSD_DEFAULT_COST', 3.50),
        'cost_multiplier' => (float) env('USSD_COST_MULTIPLIER', 4.0),
    ],

    'perfex' => [
        'url' => rtrim((string) env('PERFEX_CRM_URL', 'https://crm.q4iltd.com'), '/'),
        'api_token' => env('PERFEX_API_TOKEN'),
        'api_prefix' => trim((string) env('PERFEX_API_PREFIX', ''), '/'),
        'currency_id' => (int) env('PERFEX_CURRENCY_ID', 1),
        'payment_mode' => trim((string) env('PERFEX_PAYMENT_MODE', '')),
        'apply_vat' => filter_var(env('PERFEX_APPLY_VAT', true), FILTER_VALIDATE_BOOLEAN),
        'vat_mode' => strtolower(trim((string) env('PERFEX_VAT_MODE', 'inclusive'))),
        'auto_sync_invoices' => (bool) env('PERFEX_AUTO_SYNC', false),
    ],

    'alerts' => [
        'admin_email' => env('ALERT_ADMIN_EMAIL', 'support@q4iltd.com'),
        'at_min_balance' => (float) env('ALERT_AT_MIN_BALANCE', 20000),
    ],

    'passkey' => [
        'rp_id' => env('WEBAUTHN_RP_ID'),
        'origin' => env('WEBAUTHN_ORIGIN'),
    ],

];
