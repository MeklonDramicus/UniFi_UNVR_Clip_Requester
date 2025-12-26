<?php
// File: %ROOT%/src/utils_universal.php
declare(strict_types=1);

/**
 * Universal helper functions.
 * It assumes /config/bootstrap.php already ran (env(), env_bool(), db(), etc.).
 */

/* -------------------------
   Names / strings
-------------------------- */
function enforceHyphenation(string $surname): string
{
    if (substr_count($surname, ' ') >= 1 && strpos($surname, '-') === false) {
        $surname = preg_replace('/\s+/', '-', trim($surname)) ?? $surname;
    }
    return $surname;
}

function sanitizeApostrophes(string $name): string
{
    $patterns = [
        "/\xE2\x80\x99/u", // ’
        "/\xE2\x80\x98/u", // ‘
        "/\xC2\xB4/u",     // ´
        "/`/u",
        "/â€™/u",
        "/â€˜/u",
        "/Â´/u",
    ];
    return preg_replace($patterns, "'", $name) ?? $name;
}

function normalizeQuotationMarks(string $string): string
{
    $search  = ["ÃƒÂ¢Ã¢â€šÂ¬Ã¢â€žÂ¢", "ÃƒÂ¢Ã¢â€šÂ¬Ã‹Å“", "ÃƒÂ¢Ã¢â€šÂ¬Ã…â€œ", "ÃƒÂ¢Ã¢â€šÂ¬Ã‚Â", "ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡", "ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¾", "Ãƒâ€šÃ‚Â´", "`", "ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¸", "ÃƒÂ¢Ã¢â€šÂ¬Ã¢â‚¬Âº"];
    $replace = ["'", "'", '"', '"', "'", '"', "'", "'", '"', "'"];
    return str_replace($search, $replace, $string);
}

function safe_trim($value): string
{
    return is_string($value) ? trim($value) : '';
}

function ensureValidUtf8(string $string): string
{
    if (!mb_check_encoding($string, 'UTF-8')) {
        return mb_convert_encoding($string, 'UTF-8');
    }
    return $string;
}

/**
 * Parses first/middle/surname (simple split).
 */
function parseNames(string $firstNameInput, string $surnameInput): array
{
    $firstNameParts = array_values(array_filter(array_map('trim', explode(' ', $firstNameInput))));
    $firstname = $firstNameParts[0] ?? '';
    $middlename = count($firstNameParts) > 1 ? implode(' ', array_slice($firstNameParts, 1)) : '';

    return [
        'firstname'  => $firstname,
        'middlename' => $middlename,
        'surname'    => $surnameInput,
    ];
}

function isValidYearGroup(string $yearGroup): bool
{
    $valid = ['7','8','9','10','11','12','13','14'];
    return in_array($yearGroup, $valid, true);
}

/* -------------------------
   Dates / times
-------------------------- */
function getSecondsUntilFirstDayNextMonth(): int
{
    $now = new DateTimeImmutable('now');
    $firstDayNextMonth = new DateTimeImmutable('first day of next month midnight');
    $ttl = $firstDayNextMonth->getTimestamp() - $now->getTimestamp();
    return max(0, $ttl);
}

function parseDate(string $dateString)
{
    $formats = ['d/m/Y','Y-m-d','d-m-Y','m/d/Y','Y/m/d'];
    foreach ($formats as $format) {
        $dt = DateTime::createFromFormat($format, $dateString);
        if ($dt !== false && $dt->format($format) === $dateString) {
            return $dt->format('Y-m-d');
        }
    }
    return false;
}

function parseDateTime(string $dateTimeString)
{
    $formats = [
        'm/d/Y h:i:s A','d/m/Y h:i:s A','Y-m-d h:i:s A',
        'm/d/Y h:i:s','d/m/Y h:i:s','Y-m-d h:i:s',
        'm/d/Y H:i:s','d/m/Y H:i:s','Y-m-d H:i:s',
    ];
    foreach ($formats as $format) {
        $dt = DateTime::createFromFormat($format, $dateTimeString);
        if ($dt !== false && $dt->format($format) === $dateTimeString) {
            return $dt->format('Y-m-d H:i:s');
        }
    }
    return false;
}

/* -------------------------
   Logging
-------------------------- */
function app_log(string $level, string $message, array $context = []): void
{
    $level = strtoupper($level);
    $date = gmdate('Y-m-d H:i:s');

    if (!empty($context)) {
        $message .= ' | ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    $line = "[{$date}][{$level}] {$message}\n";

    $logFile = function_exists('env') ? (string)env('APP_LOG_FILE', '') : '';
    if ($logFile !== '') {
        @file_put_contents($logFile, $line, FILE_APPEND);
        return;
    }
    error_log(trim($line));
}

/* -------------------------
   HTTP helpers (cURL)
-------------------------- */
function apiGetRequest(string $url, array $headers = [], int $timeoutSeconds = 20)
{
    $ch = curl_init($url);
    $hdrs = array_merge(['Accept: application/json'], $headers);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $hdrs,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeoutSeconds,
    ]);

    $response = curl_exec($ch);
    $err      = curl_error($ch);
    $http     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($err) {
        app_log('ERROR', 'cURL Error (GET)', ['url'=>$url, 'err'=>$err]);
        return false;
    }
    if ($http >= 300) {
        app_log('ERROR', 'HTTP Error (GET)', ['url'=>$url, 'http'=>$http, 'resp'=>$response]);
        return false;
    }

    return $response;
}

function apiPostRequest(string $url, string $jsonData, array $headers = [], int $timeoutSeconds = 20)
{
    $ch = curl_init($url);
    $hdrs = array_merge([
        'Content-Type: application/json',
        'Accept: application/json',
    ], $headers);

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $jsonData,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $hdrs,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeoutSeconds,
    ]);

    $response = curl_exec($ch);
    $err      = curl_error($ch);
    $http     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($err) {
        app_log('ERROR', 'cURL Error (POST)', ['url'=>$url, 'err'=>$err]);
        return false;
    }
    if ($http >= 300) {
        app_log('ERROR', 'HTTP Error (POST)', ['url'=>$url, 'http'=>$http, 'resp'=>$response]);
        return false;
    }

    return $response;
}

/**
 * Helper function to build query parameters while preserving existing ones.
 */
function build_query_params(array $new_params = []): string
{
    $current_params = $_GET ?? [];
    foreach ($new_params as $key => $value) {
        $current_params[$key] = $value;
    }
    return '?' . http_build_query($current_params);
}