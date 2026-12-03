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

    'stripe' => [
        'key'    => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'recibos_permitir_directo' => env('STRIPE_RECIBOS_DIRECTO', false),
    ],

    'greenapi' => [
        'url' => env('GREENAPI_URL', 'https://7107.api.greenapi.com'),
        'id_instance' => env('GREENAPI_ID_INSTANCE'),
        'token' => env('GREENAPI_TOKEN', ''),
        'enabled' => (bool) env('GREENAPI_ENABLED', false),
    ],
    'gsea' => [
        'base_url' => env('GSEA_API_URL', ''),
        'api_key' => env('GSEA_API_KEY', ''),
        'timeout' => 15,
    ],
    'pago_en_linea_path' => env('PAGO_EN_LINEA_PATH', '/pago-en-linea'),

        'cron' => [
        'token' => env('CRON_TOKEN'),
    ],

        'soporte' => [
        'correo' => env('SOPORTE_CORREO'),
    ],

    'gemini' => [
    'api_key'       => env('GEMINI_API_KEY'),
    'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
    'limite_diario' => (int) env('SOPORTE_LIMITE_DIARIO', 20),
],
];
