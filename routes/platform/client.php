<?php

declare(strict_types=1);

// VAPT web-root lockdown (T2): only the front controller may dispatch routes.
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/platformService.php';

try {
    global $conn;

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method === 'GET') {
        requirePlatformAdmin('platform.clients.view');

        $id = (int) ($_GET['id'] ?? 0);
        if ($id < 1) {
            jsonError('Client workspace id is required.', 422);
        }

        jsonSuccess(['message' => 'Platform client details retrieved successfully.', 'data' => fetchPlatformClientDetails($conn, $id)]);
    }

    if ($method === 'PUT') {
        $actor = requirePlatformAdmin('platform.clients.manage');
        $data = readJsonBody();
        $id = (int) ($data['id'] ?? $_GET['id'] ?? 0);
        if ($id < 1) {
            jsonError('Client workspace id is required.', 422);
        }

        jsonSuccess(['message' => 'Client workspace account updated successfully.', 'data' => platformUpdateClientAccountStatus($conn, $actor, $id, $data)]);
    }

    jsonError('Method not allowed.', 405);
} catch (Throwable $error) {
    $status = (int) $error->getCode();
    if ($status < 400 || $status > 599) {
        $status = 500;
    }

    // VAPT T2: never disclose unexpected internal exception messages.
    if ($status >= 500) {
        error_log('API route failure: ' . get_class($error));
    }
    jsonError($status >= 500 ? 'Unable to process platform client details request.' : ($error->getMessage() ?: 'Unable to process platform client details request.'), $status);
}
