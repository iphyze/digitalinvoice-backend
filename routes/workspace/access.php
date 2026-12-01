<?php

declare(strict_types=1);

// VAPT web-root lockdown (T2): only the front controller may dispatch routes.
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/subscriptionMiddleware.php';

$user = requireOperationalWorkspaceAccess();
jsonSuccess([
    'message' => 'Your DigitalInvoice workspace is available.',
    'data' => [
        'user' => publicUserData($user),
        'access' => $user['access'],
        'entitlements' => $user['access']['entitlements'] ?? null,
        'onboarding' => $user['onboarding'],
    ],
]);
