<?php

declare(strict_types=1);

// VAPT web-root lockdown (T2): only the front controller may dispatch routes.
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/platformService.php';
require_once __DIR__ . '/../../includes/firsIntegrationService.php';
require_once __DIR__ . '/../../includes/nrsResourceSync.php';

try {
    // The router's existing authenticated POST+CSRF checks apply here too.
    $actor = requirePlatformAdmin('platform.firs.manage');
    $input = readJsonBody();
    $key = trim((string) ($input['resource_key'] ?? ''));
    if (!in_array($key, nrsSyncableResourceKeys(), true)) {
        jsonError('Select a supported NRS resource.', 422);
    }
    $settings = firsFetchPlatformSettings($conn, true)['settings'];
    $env = [
        'NRS_SANDBOX_HTTP_ENABLED' => (string) (config('NRS_SANDBOX_HTTP_ENABLED') ?? ''),
        'NRS_SANDBOX_BASE_URL' => (string) (config('NRS_SANDBOX_BASE_URL') ?? ''),
        'NRS_SECRET_HEADER' => (string) (config('NRS_SECRET_HEADER') ?? 'x-api-secret'),
    ];
    $result = nrsSyncSandboxResource($conn, (int) $actor['id'], $key, $settings, $env);
    try {
        $overview = firsPlatformOverview($conn);
    } catch (Throwable $refreshError) {
        // The transaction has already committed. Do not report a rollback.
        jsonError('NRS ' . str_replace('_', ' ', $key) . ' was imported successfully, but the overview could not be refreshed. Reload the page before retrying.', 502);
    }
    jsonSuccess(['message' => 'NRS sandbox resource synchronised.', 'data' => [
        'result' => $result, 'overview' => $overview,
    ]]);
} catch (Throwable $error) {
    if ($error instanceof NrsResourceSyncError) jsonError($error->getMessage(), 502);
    $status = (int) $error->getCode();
    if ($status < 400 || $status >= 500) $status = 502;
    jsonError($status === 502 ? 'NRS sandbox synchronisation failed. Existing resources were preserved.' : $error->getMessage(), $status);
}
