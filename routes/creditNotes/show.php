<?php

declare(strict_types=1);

// VAPT web-root lockdown (T2): only the front controller may dispatch routes.
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/permissions.php';
require_once __DIR__ . '/../../includes/nrsDocumentEvidence.php';
require_once __DIR__ . '/../../includes/creditNoteService.php';

try {
    $user = requirePermission('credit_notes.view', true);
    $creditNoteId = (int) ($_GET['id'] ?? 0);
    if ($creditNoteId < 1) {
        throw new Exception('Credit note ID is required.', 422);
    }
    $creditNote = creditNoteFullDetail($conn, (int) $user['organization_id'], $creditNoteId);
    if (!$creditNote || ($creditNote['archived_at'] ?? null) !== null) {
        throw new Exception('Credit note was not found.', 404);
    }
    $creditNote['nrs_evidence'] = nrsDocumentEvidence($conn, (int) $user['organization_id'], 'credit_note', $creditNoteId);
    jsonSuccess(['data' => ['credit_note' => $creditNote]]);
} catch (Throwable $e) {
    $code = (int) $e->getCode();
    jsonError(($code >= 400 && $code <= 599) ? $e->getMessage() : 'Unable to load credit note.', ($code >= 400 && $code <= 599) ? $code : 500);
}
