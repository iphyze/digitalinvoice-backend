<?php

declare(strict_types=1);

// VAPT web-root lockdown (T2): only the front controller may dispatch routes.
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/permissions.php';
require_once __DIR__ . '/../../includes/firsIntegrationService.php';

try {
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'POST') !== 'POST') {
        jsonError('Method not allowed.', 405);
    }

    $user = requirePermission('invoices.view', true);
    $payload = readJsonBody();
    $invoiceId = (int) ($payload['invoice_id'] ?? $payload['id'] ?? 0);
    if ($invoiceId < 1) {
        throw new Exception('Invoice ID is required.', 422);
    }

    jsonSuccess([
        'message' => 'Invoice FIRS/MBS readiness check completed. No external FIRS call was made.',
        'data' => firsPrepareInvoice($conn, $user, $invoiceId),
    ]);
} catch (Throwable $error) {
    $status = (int) $error->getCode();
    if ($status < 400 || $status > 599) {
        $status = 500;
    }
    // VAPT T2: never disclose unexpected internal exception messages.
    if ($status >= 500) {
        error_log('API route failure: ' . get_class($error));
    }
    jsonError($status >= 500 ? 'Unable to prepare invoice for FIRS/MBS readiness.' : ($error->getMessage() ?: 'Unable to prepare invoice for FIRS/MBS readiness.'), $status);
}
