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
        $actor = requirePlatformAdmin(null);
        jsonSuccess(['message' => 'Platform profile retrieved successfully.', 'data' => fetchPlatformProfile($conn, $actor)]);
    }

    if ($method === 'PUT') {
        $actor = requirePlatformAdmin(null);
        $payload = json_decode(rawRequestBody(), true);
        if (!is_array($payload)) {
            throw new Exception('Invalid request format. Expected JSON object.', 400);
        }

        jsonSuccess(['message' => 'Platform profile updated successfully.', 'data' => updatePlatformProfile($conn, $actor, $payload)]);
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
    jsonError($status >= 500 ? 'Unable to process platform profile request.' : ($error->getMessage() ?: 'Unable to process platform profile request.'), $status);
}
