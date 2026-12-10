<?php

declare(strict_types=1);

require_once __DIR__ . '/security.php';

// VAPT-05 / VAPT-06: shared fixed-window counters, not process-local counters.
const DI_RATE_WINDOW_SECONDS = 60;

function rateLimitSetting(string $key, int $default, int $min, int $max): int
{
    $raw = config($key);
    if ($raw === null || !preg_match('/^\d{1,8}$/D', $raw)) return $default;
    return max($min, min($max, (int) $raw));
}

/** Returns an IP-level bucket for every registered route, before authentication. */
function apiIpRatePolicy(string $path): array
{
    if (str_starts_with($path,'/nrs/webhook/')) return ['nrs-app-webhook-ip', rateLimitSetting('RATE_LIMIT_NRS_APP_PER_MINUTE',120,30,10000)];
    if ($path === '/webhooks/paystack') return ['paystack-ip', rateLimitSetting('RATE_LIMIT_PAYSTACK_PER_MINUTE', 1200, 300, 100000)];
    if (in_array($path, ['/auth/login', '/auth/register', '/auth/forgot-password', '/auth/reset-password', '/auth/mfa/verify', '/auth/google', '/auth/refresh', '/auth/verify-email', '/auth/resend-verification'], true)) {
        return ['auth-ip', 20];
    }
    if (in_array($path, ['/', '/auth/csrf', '/auth/config', '/public/customer-portal', '/plans', '/demo/request', '/platform/invitations/validate', '/platform/invitations/accept', '/team/invitations/validate', '/team/invitations/accept'], true)) {
        return ['public-ip', 60];
    }
    if ($path === '/oauth/token' || str_starts_with($path, '/integrations/v1/')) {
        return ['erp-ip', rateLimitSetting('RATE_LIMIT_ERP_IP_PER_MINUTE', 3000, 300, 100000)];
    }
    // Shared NAT safety ceiling for invalid credentials and pre-authentication work.
    return ['protected-ip', rateLimitSetting('RATE_LIMIT_PROTECTED_IP_PER_MINUTE', 3000, 300, 100000)];
}

function rateLimitBucketKey(string $scope, string $identity): string
{
    return hash('sha256', $scope . ':' . $identity);
}

/** Storage callback atomically increments the bucket and returns this request's count. */
function rateLimitDecision(callable $increment, string $scope, string $identity, int $limit, int $now): array
{
    $window = intdiv($now, DI_RATE_WINDOW_SECONDS) * DI_RATE_WINDOW_SECONDS;
    $count = $increment(rateLimitBucketKey($scope, $identity), $window, $limit + 1);
    if (!is_int($count) || $count < 1) throw new RuntimeException('Rate limiter did not return a valid count.');
    return ['allowed' => $count <= $limit, 'retry_after' => max(1, $window + DI_RATE_WINDOW_SECONDS - $now)];
}

/**
 * Atomic InnoDB upsert; LAST_INSERT_ID(expr) is connection-local and captures
 * this request's own increment under concurrency. No business transaction is
 * opened/committed here; callers run this before business transactions.
 */
function incrementRateLimitBucket(mysqli $conn, string $key, int $window, int $ceiling): int
{
    $stmt = $conn->prepare('INSERT INTO rate_limit_buckets (bucket_key, window_start, request_count) '
        . 'VALUES (?, ?, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE '
        . 'request_count = LAST_INSERT_ID(LEAST(request_count + 1, ?))');
    $stmt->bind_param('sii', $key, $window, $ceiling);
    $stmt->execute();
    $stmt->close();
    $result = $conn->query('SELECT LAST_INSERT_ID() AS request_count');
    $count = (int) ($result->fetch_assoc()['request_count'] ?? 0);
    $result->free();
    return $count;
}

function rateLimitErrorPayload(int $retryAfter, bool $oauth = false): array
{
    $payload = ['status' => 'failed', 'message' => 'Too many requests. Please try again later.', 'code' => 'rate_limited', 'retry_after' => $retryAfter];
    if ($oauth) $payload += ['error' => 'temporarily_unavailable', 'error_description' => $payload['message']];
    return $payload;
}

function enforceRateLimit(mysqli $conn, string $scope, string $identity, int $limit, bool $oauth = false): void
{
    // Some routes call authenticateUser more than once; charge each bucket once per HTTP request.
    static $charged = [];
    $key = rateLimitBucketKey($scope, $identity);
    if (isset($charged[$key])) return;
    try {
        $now = time();
        $decision = rateLimitDecision(static fn ($key, $window, $ceiling) => incrementRateLimitBucket($conn, $key, $window, $ceiling), $scope, $identity, $limit, $now);
        // Bounded opportunistic cleanup; never delete active or recent windows.
        if (random_int(1, 1000) === 1) {
            try {
                $cutoff = $now - 3600;
                $cleanup = $conn->prepare('DELETE FROM rate_limit_buckets WHERE window_start < ? ORDER BY window_start LIMIT 500');
                $cleanup->bind_param('i', $cutoff);
                $cleanup->execute();
                $cleanup->close();
            } catch (Throwable $error) {
                error_log('VAPT rate limiter cleanup unavailable.');
            }
        }
    } catch (Throwable $error) {
        // Fail closed: a missing migration or storage outage must not bypass limits.
        error_log('VAPT rate limiter storage unavailable: ' . get_class($error));
        header('Retry-After: 60');
        jsonError('Request protection is temporarily unavailable. Please try again later.', 503,
            ['code' => 'rate_limit_unavailable'] + ($oauth ? ['error' => 'temporarily_unavailable', 'error_description' => 'Request protection is temporarily unavailable.'] : []));
    }
    if (!$decision['allowed']) {
        // Log bucket class only; no IPs, account IDs, tokens or request bodies.
        error_log('VAPT request throttled: ' . $scope);
        header('Retry-After: ' . $decision['retry_after']);
        jsonResponse(rateLimitErrorPayload($decision['retry_after'], $oauth), 429);
    }
    $charged[$key] = true;
}

function enforceAuthenticatedUserRateLimit(mysqli $conn, int $userId): void
{
    enforceRateLimit($conn, 'user', (string) $userId, 300);
}

function enforceErpClientRateLimit(mysqli $conn, int $clientId, bool $oauth = false): void
{
    enforceRateLimit($conn, 'erp-client', (string) $clientId, rateLimitSetting('RATE_LIMIT_ERP_CLIENT_PER_MINUTE', 300, 1, 100000), $oauth);
}
