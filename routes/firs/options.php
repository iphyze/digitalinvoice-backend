<?php

declare(strict_types=1);

// VAPT web-root lockdown (T2): only the front controller may dispatch routes.
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/subscriptionMiddleware.php';
require_once __DIR__ . '/../../includes/firsIntegrationService.php';

try {
    $user = requireProductAccess();
    firsUpsertDefaultResources($conn);
    jsonSuccess([
        'message' => 'FIRS/MBS option catalogue retrieved successfully.',
        'data' => [
            'options' => firsComplianceOptionCatalogue(),
            'resources' => firsFetchResourceCatalogue($conn),
            'resource_options' => firsResourceOptions($conn),
            'workspace' => firsWorkspaceReadiness($conn, (int) $user['organization_id']),
        ],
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
    jsonError($status >= 500 ? 'Unable to load FIRS/MBS options.' : ($error->getMessage() ?: 'Unable to load FIRS/MBS options.'), $status);
}
