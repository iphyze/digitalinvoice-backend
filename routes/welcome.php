<?php

declare(strict_types=1);

// VAPT web-root lockdown (T2): only the front controller may dispatch routes.
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {
    http_response_code(404);
    exit;
}

jsonSuccess([
    'message' => 'DigitalInvoice Nigeria API is running.',
    'data' => [
        'environment' => config('APP_ENV', 'production'),
        'auth' => ['email_password', 'google'],
        'access_model' => 'verified_registration_plus_active_subscription',
    ],
]);
