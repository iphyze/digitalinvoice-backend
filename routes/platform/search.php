<?php

declare(strict_types=1);

// VAPT web-root lockdown (T2): only the front controller may dispatch routes.
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/platformService.php';
require_once __DIR__ . '/../../includes/globalSearchService.php';

try {
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        jsonError('Method not allowed.', 405);
    }

    requirePlatformAdmin('platform.dashboard');
    $query = $_GET['q'] ?? ($_GET['search'] ?? '');
    $limit = (int) ($_GET['limit'] ?? 5);

    jsonSuccess(['message' => 'Platform search retrieved successfully.', 'data' => platformGlobalSearch($conn, (string) $query, $limit)]);
} catch (Throwable $error) {
    $status = (int) $error->getCode();
    if ($status < 400 || $status > 599) {
        $status = 500;
    }
    // VAPT T2: never disclose unexpected internal exception messages.
    if ($status >= 500) {
        error_log('API route failure: ' . get_class($error));
    }
    jsonError($status >= 500 ? 'Unable to process platform search request.' : ($error->getMessage() ?: 'Unable to process platform search request.'), $status);
}
