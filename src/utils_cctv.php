<?php
// File: /src/utils_cctv.php
declare(strict_types=1);

/**
 * CCTV-specific helpers.
 * Assumes /config/bootstrap.php provides env() and db().
 */
function nowUtc(): string
{
    return gmdate('Y-m-d H:i:s');
}

/**
 * Convert a local ISO-ish datetime (assumed local TZ) to UTC SQL datetime.
 * You can pass the timezone via TIMEZONE, default Europe/London.
 */
function toUtc(string $localIso): string
{
    $tz = (string) (function_exists('env') ? env('TIMEZONE', 'Europe/London') : 'Europe/London');
    $dt = new DateTime($localIso, new DateTimeZone($tz));
    $dt->setTimezone(new DateTimeZone('UTC'));
    return $dt->format('Y-m-d H:i:s');
}

function toEpochMsUtc(string $utcSqlDateTime): int
{
    return (int)(strtotime($utcSqlDateTime) * 1000);
}

/**
 * HMAC token for signed URLs/actions.
 * Requires CCTV_HMAC_SECRET (or APP_KEY) to be set.
 */
function hmacToken(string $kind, int $requestId): string
{
    $sec = function_exists('env') ? (string)env('CCTV_HMAC_SECRET', (string)env('APP_KEY', '')) : '';
    if ($sec === '') {
        throw new RuntimeException('Missing CCTV_HMAC_SECRET (or APP_KEY) for HMAC signing.');
    }
    return hash_hmac('sha256', $kind . ':' . $requestId, $sec);
}

/**
 * Validate an HMAC token (constant-time compare).
 */
function hmacTokenValid(string $token, string $kind, int $requestId): bool
{
    $expected = hmacToken($kind, $requestId);
    return hash_equals($expected, $token);
}

/**
 * Export directory inside container.
 */
function cctv_export_dir(): string
{
    $dir = (string)(function_exists('env') ? env('CCTV_EXPORT_DIR', '/var/lib/cctv_exports') : '/var/lib/cctv_exports');
    return rtrim($dir, '/');
}

/**
 * Storage mode: local|sharepoint|both
 */
function cctv_storage_mode(): string
{
    $mode = strtolower((string)(function_exists('env') ? env('CCTV_STORAGE_MODE', 'local') : 'local'));
    return in_array($mode, ['local', 'sharepoint', 'both'], true) ? $mode : 'local';
}

/**
 * Approvals feature flag.
 */
function cctv_approval_enabled(): bool
{
    return function_exists('env_bool') ? env_bool('CCTV_APPROVAL_ENABLED', false) : false;
}