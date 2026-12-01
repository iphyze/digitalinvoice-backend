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
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') jsonError('Method not allowed.', 405);
    $user = requirePermission('credit_notes.view', true);
    $body = readJsonBody();
    $id = (int) ($body['credit_note_id'] ?? $body['id'] ?? 0);
    if ($id < 1) throw new Exception('Credit note ID is required.', 422);
    jsonSuccess(['message' => 'Offline NRS credit-note validation completed. No external call was made.', 'data' => firsPrepareCreditNote($conn, $user, $id)]);
} catch (Throwable $error) {
    $status = (int) $error->getCode();
    if ($status < 400 || $status > 599) {
        $status = 500;
    }
    // VAPT T2: do not expose internal errors.
    if ($status >= 500) {
        error_log('Credit note readiness failure: ' . get_class($error));
    }
    jsonError($status >= 500 ? 'Unable to validate credit note.' : ($error->getMessage() ?: 'Unable to validate credit note.'), $status);
}
