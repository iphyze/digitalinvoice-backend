<?php

declare(strict_types=1);

// VAPT-05 / VAPT-06: bounded request bodies and trusted client IP resolution.
const DI_MAX_REQUEST_BYTES = 1048576;

/** Canonicalize addresses, including IPv4-mapped IPv6, for consistent buckets. */
function normalizeClientIp(string $value): ?string
{
    $packed = @inet_pton(trim($value));
    if ($packed === false) return null;
    if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
        $packed = substr($packed, 12);
    }
    return inet_ntop($packed) ?: null;
}

function clientIpInCidr(string $ip, string $cidr): bool
{
    $parts = explode('/', trim($cidr));
    if (count($parts) !== 2 || !preg_match('/^\d{1,3}$/D', $parts[1])) return false;
    $network = @inet_pton($parts[0]);
    $address = @inet_pton($ip);
    if ($network === false || $address === false || strlen($network) !== strlen($address)) return false;
    $prefix = (int) $parts[1];
    // Never trust the whole internet, even if misconfigured as /0.
    if ($prefix < 1 || $prefix > strlen($network) * 8) return false;
    $bytes = intdiv($prefix, 8);
    $bits = $prefix % 8;
    if (substr($network, 0, $bytes) !== substr($address, 0, $bytes)) return false;
    if ($bits === 0) return true;
    $mask = (0xff << (8 - $bits)) & 0xff;
    return (ord($network[$bytes]) & $mask) === (ord($address[$bytes]) & $mask);
}

function clientIpIsTrusted(string $ip, array $cidrs): bool
{
    foreach ($cidrs as $cidr) {
        if (clientIpInCidr($ip, $cidr)) return true;
    }
    return false;
}

/** Resolve only the explicitly configured header; trusted proxies must sanitize it. */
function resolveClientIp(array $server, array $cidrs, string $header = 'x-forwarded-for'): string
{
    $peer = normalizeClientIp((string) ($server['REMOTE_ADDR'] ?? '')) ?? '0.0.0.0';
    if (!clientIpIsTrusted($peer, $cidrs)) return $peer;
    if ($header === 'cf-connecting-ip') {
        return normalizeClientIp((string) ($server['HTTP_CF_CONNECTING_IP'] ?? '')) ?? $peer;
    }
    if ($header !== 'x-forwarded-for') return $peer;
    $raw = (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($raw === '' || strlen($raw) > 4096) return $peer;
    $chain = explode(',', $raw);
    if (count($chain) > 32) return $peer;
    // Walk from the immediate proxy toward the client. Never trust a value
    // further left than the first untrusted hop (it could be client-supplied).
    for ($i = count($chain) - 1; $i >= 0; --$i) {
        $hop = normalizeClientIp($chain[$i]);
        if ($hop === null) return $peer;
        if (!clientIpIsTrusted($hop, $cidrs)) return $hop;
    }
    return $peer;
}

function clientIp(): string
{
    $cidrs = array_filter(array_map('trim', explode(',', (string) config('TRUSTED_PROXY_CIDRS', ''))));
    $header = strtolower(trim((string) config('TRUSTED_PROXY_CLIENT_HEADER', 'x-forwarded-for')));
    return resolveClientIp($_SERVER, $cidrs, $header);
}

function checkRequestLength(?string $declaredLength): void
{
    if ($declaredLength === null || $declaredLength === '') return;
    if (!preg_match('/^\d+$/D', $declaredLength)) throw new RuntimeException('Invalid Content-Length.', 400);
    // Compare digit strings without integer overflow.
    $digits = ltrim($declaredLength, '0');
    $max = (string) DI_MAX_REQUEST_BYTES;
    if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
        throw new RuntimeException('Request body exceeds the 1 MiB limit.', 413);
    }
}

/** Read at most max + 1, regardless of a missing or inaccurate Content-Length. */
function readBoundedRequestStream($stream, ?string $declaredLength = null): string
{
    checkRequestLength($declaredLength);
    $raw = stream_get_contents($stream, DI_MAX_REQUEST_BYTES + 1);
    if ($raw === false) throw new RuntimeException('Unable to read request body.', 400);
    if (strlen($raw) > DI_MAX_REQUEST_BYTES) throw new RuntimeException('Request body exceeds the 1 MiB limit.', 413);
    return $raw;
}

/** Reuse identical bytes for JSON parsing and webhook signature verification. */
function rawRequestBody(): string
{
    static $raw = null;
    if ($raw !== null) return $raw;
    $length = isset($_SERVER['CONTENT_LENGTH']) ? (string) $_SERVER['CONTENT_LENGTH'] : null;
    try {
        checkRequestLength($length);
        $stream = fopen('php://input', 'rb');
        if ($stream === false) throw new RuntimeException('Unable to read request body.', 400);
        try {
            $raw = readBoundedRequestStream($stream, $length);
        } finally {
            fclose($stream);
        }
    } catch (RuntimeException $error) {
        jsonError($error->getMessage(), $error->getCode() === 413 ? 413 : 400);
    }
    return $raw;
}

/** Only the existing multipart logo upload uses its separate explicit 2 MiB file limit. */
function isMultipartLogoUpload(string $method, string $path, string $contentType): bool
{
    return $method === 'POST' && $path === '/organization/logo'
        && strtolower(trim(explode(';', $contentType, 2)[0])) === 'multipart/form-data';
}
