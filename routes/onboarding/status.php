<?php

declare(strict_types=1);

// VAPT web-root lockdown (T2): only the front controller may dispatch routes.
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/subscriptionMiddleware.php';

try {
    $user = requireProductAccess();
    jsonSuccess([
        'data' => [
            'access' => $user['access'],
            'onboarding' => organizationOnboardingState($conn, $user),
        ],
    ]);
} catch (Throwable $e) {
    $code = (int) $e->getCode();
    jsonError('Unable to retrieve onboarding status.', ($code >= 400 && $code <= 599) ? $code : 500);
}
