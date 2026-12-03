<?php

use App\Http\Controllers\AuthController;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Auth\Notifications\ResetPassword;

return [
    'excluded_classes' => [
        AuthController::class,
        ResetPassword::class,
        ResetPasswordNotification::class,
    ],
    'timeout' => (int) env('GREENAPI_TIMEOUT', 20),
    'retry_delay' => (int) env('GREENAPI_RETRY_DELAY', 500),
];
