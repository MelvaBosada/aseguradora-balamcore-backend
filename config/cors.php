<?php

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_unique(array_filter(array_merge(
        explode(',', env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173')),
        [
            'https://aseguradora-balamcore-front.vercel.app',
            'http://localhost:5173',
            'http://localhost:5174',
        ]
    )))),

    'allowed_origins_patterns' => [
        '#^https://aseguradora-balamcore-front-.*\.vercel\.app$#',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,
];