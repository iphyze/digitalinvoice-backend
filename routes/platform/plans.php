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

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        requirePlatformAdmin('platform.plans.view');

        $filters = [
            'search' => $_GET['search'] ?? '',
            'status' => $_GET['status'] ?? '',
            'billing_interval' => $_GET['billing_interval'] ?? '',
            'page' => $_GET['page'] ?? 1,
            'limit' => $_GET['limit'] ?? 10,
        ];

        jsonSuccess(['message' => 'Platform plans retrieved successfully.', 'data' => fetchPlatformPlans($conn, $filters)]);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $actor = requirePlatformAdmin('platform.plans.manage');
        $payload = json_decode(rawRequestBody(), true);
        if (!is_array($payload)) {
            throw new Exception('Invalid request format. Expected JSON object.', 400);
        }

        jsonSuccess(['message' => 'Subscription plan created successfully.', 'data' => createPlatformPlan($conn, $actor, $payload)], 201);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'PUT') {
        $actor = requirePlatformAdmin('platform.plans.manage');
        $payload = json_decode(rawRequestBody(), true);
        if (!is_array($payload)) {
            throw new Exception('Invalid request format. Expected JSON object.', 400);
        }

        $planId = (int) ($payload['id'] ?? $_GET['id'] ?? 0);
        unset($payload['id']);

        jsonSuccess(['message' => 'Subscription plan updated successfully.', 'data' => updatePlatformPlan($conn, $actor, $planId, $payload)]);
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
    jsonError($status >= 500 ? 'Unable to process platform plans request.' : ($error->getMessage() ?: 'Unable to process platform plans request.'), $status);
}
