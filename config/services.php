<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'facturapi' => [
        'user_key' => env('FACTURAPI_USER_KEY'),
    ],

    // Lectura de tickets de proveedor con IA (Inventario → Surtir desde foto).
    // TICKET_IA_PROVIDER elige el lector; hoy solo 'gemini'.
    'ticket_ia' => [
        'provider' => env('TICKET_IA_PROVIDER', 'gemini'),
    ],
    'gemini' => [
        'key'     => env('GEMINI_API_KEY'),
        'model'   => env('GEMINI_MODEL', 'gemini-flash-lite-latest'),
        'url'     => env('GEMINI_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'timeout' => (int) env('GEMINI_TIMEOUT', 50),
        'thinking' => env('GEMINI_THINKING', 'minimal'),
    ],

    // PAC por defecto. El modo (test|live) es global del servidor.
    'cfdi_express' => [
        'url'      => env('CFDI_EXPRESS_URL', 'https://api.cfdi.express'),
        'mode'     => env('CFDI_EXPRESS_MODE', 'test'),
        'test_key' => env('CFDI_EXPRESS_TEST_KEY'),
        'live_key' => env('CFDI_EXPRESS_LIVE_KEY'),
    ],

    // Fiscor (API privada de integración v1). Cada token está ligado a un emisor,
    // una cuenta y un ambiente; el prefijo fo_test_/fo_live_ dice cuál. Solo se usa
    // para las facturas de EventPOS (superadmin) con fiscal_pac_provider = fiscor.
    'fiscor' => [
        'url'        => env('FISCOR_URL', 'https://fiscor.com.mx'),
        'test_token' => env('FISCOR_TEST_TOKEN'),
        'live_token' => env('FISCOR_LIVE_TOKEN'),
        'timeout'    => (int) env('FISCOR_TIMEOUT', 20),
    ],

    // Instalable de Windows: clave de GitHub limitada al repo del frontend, permiso "Actions: Read and write".
    'github_desktop' => [
        'token' => env('GITHUB_DESKTOP_TOKEN'),
        'repo'  => env('GITHUB_DESKTOP_REPO', 'CRIZPRZ/pospuntoventa-front'),
        'ref'   => env('GITHUB_DESKTOP_REF', 'main'),
    ],

    'facturama' => [
        'user'     => env('FACTURAMA_USER'),
        'password' => env('FACTURAMA_PASSWORD'),
        'sandbox'  => env('FACTURAMA_SANDBOX', true),
    ],

    'sw_sapiens' => [
        'user'     => env('SW_SAPIENS_USER'),
        'password' => env('SW_SAPIENS_PASSWORD'),
        'sandbox'  => env('SW_SAPIENS_SANDBOX', true),
        'token'    => env('SW_SAPIENS_TOKEN'),  // token estático opcional (Conectia sandbox infinito)
    ],

    'mercadolibre' => [
        'client_id' => env('MELI_CLIENT_ID'),
        'client_secret' => env('MELI_CLIENT_SECRET'),
        'site_id' => env('MELI_SITE_ID', 'MLM'),
        'callback_url' => env('MELI_CALLBACK_URL'),
        'usd_rate' => env('MELI_USD_RATE', 0.05),
    ],

    // Cobro con terminal Point. Una sola aplicación de EventPOS; cada negocio conecta su cuenta por OAuth.
    'mercadopago' => [
        'client_id'      => env('MERCADOPAGO_CLIENT_ID'),
        'client_secret'  => env('MERCADOPAGO_CLIENT_SECRET'),
        'webhook_secret' => env('MERCADOPAGO_WEBHOOK_SECRET'),
        // Debe ser idéntica a la registrada en la aplicación. Default: {FRONTEND_URL}/mercado-pago/callback
        'redirect_uri'   => env('MERCADOPAGO_REDIRECT_URI'),
    ],

    'whatsapp' => [
        'app_id' => env('WHATSAPP_APP_ID'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'api_version' => env('WHATSAPP_API_VERSION', 'v23.0'),
        'login_configuration_id' => env('WHATSAPP_LOGIN_CONFIGURATION_ID'),
        'embedded_signup_url' => env('WHATSAPP_EMBEDDED_SIGNUP_URL'),
        'redirect_uri' => env('WHATSAPP_REDIRECT_URI'),
        'baileys_url' => env('WHATSAPP_BAILEYS_URL', 'http://127.0.0.1:3025'),
        'baileys_token' => env('WHATSAPP_BAILEYS_TOKEN'),
        'public_url' => env('WHATSAPP_PUBLIC_URL'),
    ],

    'stripe' => [
        'secret'          => env('STRIPE_SECRET_KEY'),
        'publishable'     => env('STRIPE_PUBLISHABLE_KEY'),
        'webhook_secret'  => env('STRIPE_WEBHOOK_SECRET'),
    ],

    'mediamtx' => [
        'hls_url'  => env('MEDIAMTX_HLS_URL', 'http://localhost:8888'),
        'rtsp_url' => env('MEDIAMTX_RTSP_URL', 'rtsp://localhost:8554'),
        'api_url'  => env('MEDIAMTX_API_URL', 'http://localhost:9997'),
    ],

];
