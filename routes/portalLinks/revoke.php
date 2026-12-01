<?php

declare(strict_types=1);

// VAPT web-root lockdown (T2): only the front controller may dispatch routes.
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/permissions.php';
require_once __DIR__ . '/../../includes/customerPortalService.php';

try {
    $user = requirePermission('portal_links.manage', true);
    $link = customerPortalRevokeLink($conn, $user, readJsonBody());
    jsonSuccess([
        'contract_version' => 'customer-portal-links-v1',
        'message' => 'Secure customer link revoked successfully.',
        'data' => ['link' => $link],
    ]);
} catch (Throwable $e) {
    $code = (int) $e->getCode();
    jsonError(($code >= 400 && $code <= 599) ? $e->getMessage() : 'Unable to revoke secure customer link.', ($code >= 400 && $code <= 599) ? $code : 500);
}
