<?php

declare(strict_types=1);

// VAPT web-root lockdown (T2): only the front controller may dispatch routes.
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../includes/security.php';

$existingToken = trim((string) ($_COOKIE[csrfCookieName()] ?? ''));
$currentSession = parseRefreshCookie($_COOKIE[refreshCookieName()] ?? null);

if ($currentSession !== null && $existingToken !== '') {
    jsonSuccess([
        'message' => 'Current session security token returned.',
        'data' => ['csrf_token' => $existingToken],
    ]);
}

$csrfToken = randomUrlSafeToken(32);
issueCsrfCookie($csrfToken);
jsonSuccess([
    'message' => 'Security token issued.',
    'data' => ['csrf_token' => $csrfToken],
]);
