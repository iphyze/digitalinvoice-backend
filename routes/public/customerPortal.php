<?php

declare(strict_types=1);

// VAPT web-root lockdown (T2): only the front controller may dispatch routes.
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/customerPortalService.php';

try {
    $trackAccess = !in_array(strtolower((string) ($_GET['track'] ?? '1')), ['0', 'false', 'no'], true);
    $payload = customerPortalAccessLink($conn, (string) ($_GET['token'] ?? ''), $trackAccess);
    jsonSuccess([
        'contract_version' => 'customer-portal-v1',
        'data' => $payload,
    ]);
} catch (Throwable $e) {
    $code = (int) $e->getCode();
    jsonError(($code >= 400 && $code <= 599) ? $e->getMessage() : 'Unable to open this customer portal link.', ($code >= 400 && $code <= 599) ? $code : 500);
}
