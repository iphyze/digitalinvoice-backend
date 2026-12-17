<?php

declare(strict_types=1);

/**
 * NRS v1.1 reference-data import. All external calls are explicitly sandbox-
 * gated by nrsSandboxRequest(); no user-supplied URL or endpoint is accepted.
 * Only the response from the authenticated transport can set status=synced.
 */
require_once __DIR__ . '/nrsClient.php';

// Only our own fixed validation reasons and numeric metadata can reach the UI.
class NrsResourceSyncError extends RuntimeException
{
    public function __construct(string $reason, public readonly int $httpStatus = 0)
    {
        parent::__construct($reason);
    }
}

function nrsResourceFailureMessage(string $key, Throwable $error, int $httpStatus = 0): string
{
    $reason = 'Local import or network request failed.';
    if ($error instanceof NrsResourceSyncError || $error instanceof NrsResourceTransportError) {
        $reason = $error->getMessage();
        $httpStatus = $error->httpStatus ?: $httpStatus;
    } elseif ($error instanceof NrsSandboxTimeout) {
        $reason = 'NRS request timed out.';
    }
    $status = $httpStatus >= 100 && $httpStatus <= 599 ? ' (NRS HTTP ' . $httpStatus . ')' : '';
    return 'NRS ' . str_replace('_', ' ', $key) . ' synchronisation failed' . $status . ': ' . $reason . ' Existing resources were preserved.';
}

function nrsSyncableResourceKeys(): array
{
    return [
        'invoice_types', 'payment_means', 'tax_categories', 'currencies',
        'hs_codes', 'service_codes', 'quantity_codes', 'states', 'lgas', 'countries', 'vat_exemptions',
    ];
}

function nrsResourceTruncate(string $value, int $maxChars): string
{
    if (function_exists('mb_substr')) return mb_substr($value, 0, $maxChars, 'UTF-8');
    if (!preg_match('/\A.{0,' . $maxChars . '}/us', $value, $match)) {
        throw new RuntimeException('NRS resource response contains invalid UTF-8 text.');
    }
    return $match[0];
}

/**
 * Strictly consume an NRS resource response; never accept manually entered
 * entries as proof of having retrieved them from the provider.
 */
function nrsParseResourceResponse(array $response, string $key): array
{
    if (!in_array($key, nrsSyncableResourceKeys(), true)) {
        throw new InvalidArgumentException('This resource is not supported for NRS synchronisation.', 422);
    }
    $status = (int) ($response['status'] ?? 0);
    $body = $response['data'] ?? null;
    if ($status !== 200 || !is_array($body)) {
        throw new NrsResourceSyncError('Resource request did not succeed.', $status);
    }
    // The API returns {code:200, data:[...]}; bare lists are accepted for
    // provider resources that document a top-level array (e.g. payment means).
    if (array_is_list($body)) {
        $rows = $body;
    } else {
        if (($body['success'] ?? null) === false || ($body['status'] ?? null) === false
            || !array_key_exists('code', $body) || (string) $body['code'] !== '200'
            || !isset($body['data']) || !is_array($body['data']) || !array_is_list($body['data'])) {
            throw new NrsResourceSyncError('Response envelope was not recognised.', $status);
        }
        $rows = $body['data'];
    }
    if ($rows === [] || count($rows) > 20000) {
        throw new NrsResourceSyncError('Empty or oversized resource catalogue.', $status);
    }
    $entries = [];
    foreach ($rows as $index => $row) {
        if (!is_array($row)) {
            throw new NrsResourceSyncError('Unexpected structure at row ' . ($index + 1) . '.', $status);
        }
        $value = match ($key) {
            'vat_exemptions' => $row['harmonized_system_code'] ?? null,
            'hs_codes' => $row['hscode'] ?? $row['code'] ?? null,
            'countries' => $row['alpha_2'] ?? $row['code'] ?? null,
            default => $row['code'] ?? $row['id'] ?? null,
        };
        // NRS documents exemption HS values as numbers as well as strings.
        // Do not round, pad or guess zeros lost by the provider's numeric JSON.
        if ($key === 'vat_exemptions' && is_float($value) && is_finite($value) && $value >= 0) {
            $value = json_encode($value, JSON_THROW_ON_ERROR);
        }
        if (!is_string($value) && !is_int($value)) {
            throw new NrsResourceSyncError('Missing or unsupported code at row ' . ($index + 1) . '.', $status);
        }
        // Preserve leading zeros and supplier-provided code case for the
        // official response. Uppercase is used only to detect duplicates.
        $code = trim((string) $value);
        $normalised = strtoupper($code);
        if ($code === '' || strlen($code) > 100 || !preg_match('/^[A-Za-z0-9_.\/-]+$/D', $code)) {
            throw new NrsResourceSyncError('Invalid code at row ' . ($index + 1) . '.', $status);
        }
        if (isset($entries[$normalised]) && !in_array($key, ['vat_exemptions', 'hs_codes'], true)) {
            throw new NrsResourceSyncError('Duplicate code at row ' . ($index + 1) . '.', $status);
        }
        $label = trim((string) ($row['name'] ?? $row['value'] ?? $row['label'] ?? $row['tariff'] ?? $row['tarrif'] ?? $row['description'] ?? $code));
        $description = trim((string) ($row['description'] ?? ''));
        $entry = [
            'code' => $code,
            'value' => $code,
            'label' => nrsResourceTruncate($label !== '' ? $label : $code, 240),
            'description' => $description !== '' ? nrsResourceTruncate($description, 500) : null,
            'active' => true,
        ];
        // The HS resource can repeat identical catalogue rows. Collapse only
        // identical entries; conflicting descriptions must never be guessed.
        if ($key === 'hs_codes' && isset($entries[$normalised])) {
            if ($entries[$normalised] !== $entry) {
                throw new NrsResourceSyncError('Conflicting HS code at row ' . ($index + 1) . '.', $status);
            }
            continue;
        }
        if ($key === 'lgas' && isset($row['state_code']) && is_string($row['state_code'])) {
            $entry['state_code'] = strtoupper(trim($row['state_code']));
        }
        if ($key === 'vat_exemptions') {
            $category = $row['tariff_category'] ?? $row['tarrif_category'] ?? null;
            if (is_string($category)) {
                $entry['tariff_category'] = nrsResourceTruncate($category, 240);
            }
            // A tariff can occur under multiple exemption provisions. Preserve
            // each distinct provision rather than silently discarding a row.
            $detail = array_intersect_key($entry, array_flip(['label','description','tariff_category']));
            if (isset($row['heading_no']) && is_scalar($row['heading_no'])) {
                $detail['heading_no'] = nrsResourceTruncate((string) $row['heading_no'], 100);
            }
            if (isset($entries[$normalised])) {
                if (!in_array($detail, $entries[$normalised]['exemption_details'], true)) {
                    $entries[$normalised]['exemption_details'][] = $detail;
                }
                continue;
            }
            $entry['exemption_details'] = [$detail];
        }
        $entries[$normalised] = $entry;
    }
    return array_values($entries);
}

/** Fixed messages only; SQL statements and provider data stay private. */
function nrsResourceImportFailureReason(Throwable $error): string
{
    if ($error instanceof mysqli_sql_exception) {
        $code = (int) $error->getCode();
        return match ($code) {
            1153 => 'Local database packet limit exceeded (SQL 1153).',
            1406 => 'Local database column capacity exceeded (SQL 1406).',
            2006, 2013 => 'Local database connection was lost (SQL ' . $code . ').',
            default => 'Local database import or audit write failed (SQL ' . $code . ').',
        };
    }
    return 'Local catalogue import or audit write failed.';
}

/** Update one cache atomically; preserve previous values on failure. */
function nrsStoreSyncedResources(mysqli $conn, string $key, array $entries, int $actorId): void
{
    if (!in_array($key, nrsSyncableResourceKeys(), true) || !$entries || $actorId < 1) {
        throw new InvalidArgumentException('Invalid NRS import request.', 422);
    }
    require_once __DIR__ . '/firsIntegrationService.php';
    $definitions = firsDefaultResourceCatalogue();
    $definition = $definitions[$key] ?? null;
    if (!$definition) throw new RuntimeException('NRS resource definition is missing.');
    $json = json_encode($entries, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    // Fail before sending an oversized SQL packet. Do not change database
    // settings automatically or truncate the official catalogue.
    $packetResult = $conn->query('SELECT @@session.max_allowed_packet AS packet_limit');
    $packetLimit = (int) ($packetResult->fetch_assoc()['packet_limit'] ?? 0);
    $packetResult->free();
    if ($packetLimit > 0 && strlen($json) + 8192 > $packetLimit) {
        throw new NrsResourceSyncError('The local database max_allowed_packet is too small for this catalogue (' . strlen($json) . ' bytes of normalised JSON).');
    }
    $stmt = $conn->prepare(
        "INSERT INTO firs_resource_cache (resource_key, resource_label, endpoint_path, description, status, payload, synced_at, updated_by_user_id) "
        . "VALUES (?, ?, ?, ?, 'synced', ?, NOW(), ?) ON DUPLICATE KEY UPDATE "
        . "resource_label=VALUES(resource_label), endpoint_path=VALUES(endpoint_path), description=VALUES(description), "
        . "status='synced', payload=VALUES(payload), synced_at=NOW(), updated_by_user_id=VALUES(updated_by_user_id), updated_at=NOW()"
    );
    $stmt->bind_param('sssssi', $key, $definition['label'], $definition['endpoint'], $definition['description'], $json, $actorId);
    $stmt->execute();
    $stmt->close();
}

/**
 * Only invoked by platform-admin controller. No credential, invoice or full
 * resource response payload is stored in the API audit log.
 */
function nrsSyncSandboxResource(mysqli $conn, int $actorId, string $key, array $settings, array $env): array
{
    if (!in_array($key, nrsSyncableResourceKeys(), true)) {
        throw new InvalidArgumentException('Unsupported NRS resource.', 422);
    }
    // Authentication, approved HTTPS origin, env kill switch are checked here
    // before any outbound connection is attempted.
    nrsSandboxGate($settings, $env);
    $result = [];
    try {
        $result = nrsSandboxRequest($settings, $env, 'resource_' . $key);
        $entries = nrsParseResourceResponse($result, $key);
    } catch (Throwable $error) {
        // Do not copy provider response bodies, secrets, URLs or user data to
        // diagnostics. Rejections never replace a previously synced list.
        require_once __DIR__ . '/firsIntegrationService.php';
        $status = (int) ($result['status'] ?? 0);
        if ($error instanceof NrsResourceTransportError || $error instanceof NrsResourceSyncError) $status = $error->httpStatus ?: $status;
        $message = nrsResourceFailureMessage($key, $error, $status);
        try {
            firsLogEvent($conn, null, null, 'resource_' . $key, 'sandbox', 'GET', null,
                ['resource_key' => $key], ['response_accepted' => false], $status ?: null,
                'failed', $message);
        } catch (Throwable $logError) {
            error_log('NRS resource request failure audit unavailable.');
        }
        throw new NrsResourceSyncError($message, $status);
    }
    $catalogueDigest = hash('sha256', json_encode($entries, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $transactionStarted = false;
    $committing = false;
    try {
        $conn->begin_transaction();
        $transactionStarted = true;
        nrsStoreSyncedResources($conn, $key, $entries, $actorId);
        require_once __DIR__ . '/firsIntegrationService.php';
        auditLog($conn, $actorId, 'platform.nrs_resource_synced', 'NRS sandbox resource synchronised.',
            platformWorkspaceOrganizationId($conn), json_encode(['resource_key' => $key, 'entry_count' => count($entries), 'catalogue_sha256' => $catalogueDigest]));
        firsLogEvent($conn, null, null, 'resource_' . $key, 'sandbox', 'GET', null,
            ['resource_key' => $key], ['entry_count' => count($entries), 'catalogue_sha256' => $catalogueDigest], (int) $result['status'],
            'success', 'Authenticated NRS sandbox reference-data response; no invoice submitted.');
        $committing = true;
        $conn->commit();
    } catch (Throwable $error) {
        if ($transactionStarted) {
            try { $conn->rollback(); } catch (Throwable $rollbackError) {
                throw new NrsResourceSyncError('NRS ' . str_replace('_', ' ', $key) . ' import failed and the database connection could not confirm rollback. Refresh the catalogue before retrying.', (int) $result['status']);
            }
        }
        if ($committing) {
            throw new NrsResourceSyncError('NRS ' . str_replace('_', ' ', $key) . ' commit could not be confirmed. Refresh the catalogue before retrying.', (int) $result['status']);
        }
        $safeError = $error instanceof NrsResourceSyncError ? $error : new NrsResourceSyncError(
            nrsResourceImportFailureReason($error), (int) $result['status']);
        $message = nrsResourceFailureMessage($key, $safeError, (int) $result['status']);
        try {
            firsLogEvent($conn, null, null, 'resource_' . $key, 'sandbox', 'GET', null,
                ['resource_key' => $key], ['response_accepted' => true, 'import_committed' => false],
                (int) $result['status'], 'failed', $message);
        } catch (Throwable $logError) {
            // Do not mask the safe import diagnostic if the audit store is unavailable.
            error_log('NRS resource import failure audit unavailable.');
        }
        throw new NrsResourceSyncError($message, (int) $result['status']);
    }
    return ['resource_key' => $key, 'entry_count' => count($entries), 'source' => 'authenticated_nrs_sandbox',
        'synced' => true, 'invoice_submitted' => false];
}
