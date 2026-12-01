<?php

declare(strict_types=1);

// VAPT web-root lockdown (T2): only the front controller may dispatch routes.
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/security.php';

try {
    requireCsrfProtection();
    $parsed = parseRefreshCookie($_COOKIE[refreshCookieName()] ?? null);
    if ($parsed) {
        revokeRefreshTokenBySelector($conn, $parsed['selector'], 'logout');
    }
    clearAuthCookies();
    jsonSuccess(['message' => 'You have been signed out.']);
} catch (Throwable $e) {
    clearAuthCookies();
    jsonError('Unable to complete sign out.', 500);
}
