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
        requirePlatformAdmin('platform.subscriptions.view');

        $id = (int) ($_GET['id'] ?? 0);
        if ($id === 0) {
            jsonError('Subscription id is required.', 422);
        }

        jsonSuccess(['message' => 'Platform subscription details retrieved successfully.', 'data' => fetchPlatformSubscriptionDetails($conn, $id)]);
    }

    if ($method === 'PUT') {
        $actor = requirePlatformAdmin('platform.subscriptions.manage');
        $payload = json_decode(rawRequestBody(), true);
        if (!is_array($payload)) {
            throw new Exception('Invalid request format. Expected JSON object.', 400);
        }

        $id = (int) ($payload['id'] ?? $_GET['id'] ?? 0);
        unset($payload['id']);

        $providerActions = ['verify_payment', 'refresh_provider', 'refresh_paystack'];
        $action = strtolower(trim((string) ($payload['action'] ?? '')));
        $data = in_array($action, $providerActions, true)
            ? refreshPlatformSubscriptionProvider($conn, $actor, $id, $payload)
            : managePlatformSubscription($conn, $actor, $id, $payload);

        jsonSuccess(['message' => 'Subscription control action completed successfully.', 'data' => $data]);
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
    jsonError($status >= 500 ? 'Unable to process platform subscription request.' : ($error->getMessage() ?: 'Unable to process platform subscription request.'), $status);
}
