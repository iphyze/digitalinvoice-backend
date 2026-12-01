<?php

declare(strict_types=1);

// VAPT web-root lockdown (T2): only the front controller may dispatch routes.
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/permissions.php';
require_once __DIR__ . '/../../includes/paymentService.php';
require_once __DIR__ . '/../../includes/reportingService.php';

try {
    $user = requirePermission('reports.view', true);
    jsonSuccess(['data' => reportPaymentRegister($conn, (int) $user['organization_id'])]);
} catch (Throwable $e) {
    $code = (int) $e->getCode();
    jsonError(($code >= 400 && $code <= 599) ? $e->getMessage() : 'Unable to generate payment report.', ($code >= 400 && $code <= 599) ? $code : 500);
}
