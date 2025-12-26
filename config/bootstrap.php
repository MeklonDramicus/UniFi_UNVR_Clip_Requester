<?php
// File: %ROOT%/config/bootstrap.php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$projectRoot = realpath(__DIR__ . '/..') ?: (__DIR__ . '/..');

/* Runtime defaults */
date_default_timezone_set((string)(getenv('TIMEZONE') ?: 'UTC'));

$debug = filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN);
if ($debug) {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED & ~E_STRICT);
}

/* Autoload */
$autoload = $projectRoot . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

/* Load .env */
if (class_exists(\Dotenv\Dotenv::class)) {
    $dotenv = \Dotenv\Dotenv::createImmutable($projectRoot);
    $dotenv->safeLoad();
} else {
    $envFile = $projectRoot . '/.env';
    if (is_file($envFile) && is_readable($envFile)) {
        foreach (file($envFile, FILE_IGNORE_NEW_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) continue;
            if (!str_contains($line, '=')) continue;

            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            $v = trim($v);

            if ((str_starts_with($v, '"') && str_ends_with($v, '"')) ||
                (str_starts_with($v, "'") && str_ends_with($v, "'"))) {
                $v = substr($v, 1, -1);
            }

            if ($k !== '' && getenv($k) === false) {
                putenv("$k=$v");
                $_ENV[$k] = $v;
                $_SERVER[$k] = $v;
            }
        }
    }
}

/* env helpers */
if (!function_exists('env')) {
    function env(string $key, $default = null) {
        $v = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if ($v === false || $v === null || $v === '') return $default;
        return $v;
    }
}

if (!function_exists('env_bool')) {
    function env_bool(string $key, bool $default = false): bool {
        $v = env($key, null);
        if ($v === null) return $default;
        return filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }
}

/* Proxy awareness */
if (env_bool('TRUST_PROXY', false)) {
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
        $_SERVER['REQUEST_SCHEME'] = $_SERVER['HTTP_X_FORWARDED_PROTO'];
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_HOST'])) {
        $_SERVER['HTTP_HOST'] = $_SERVER['HTTP_X_FORWARDED_HOST'];
    }
}

/* Include core services + helpers */
require_once $projectRoot . '/config/db.php';
require_once $projectRoot . '/config/redis.php';

require_once $projectRoot . '/src/utils_universal.php';
require_once $projectRoot . '/src/utils_cctv.php';
require_once $projectRoot . '/src/graph.php';

/* Return a config array */
$config = [
    'root' => $projectRoot,
    'app' => [
        'name'         => (string)env('APP_NAME', 'unifi-cctv-requester'),
        'env'          => (string)env('APP_ENV', 'production'),
        'debug'        => env_bool('APP_DEBUG', false),
        'public_base'  => (string)env('CCTV_PUBLIC_BASE_URL', ''),
        'storage_mode' => (string)env('CCTV_STORAGE_MODE', 'local'),
        'export_dir'   => (string)env('CCTV_EXPORT_DIR', '/var/lib/cctv_exports'),
        'approval' => [
            'enabled'   => env_bool('CCTV_APPROVAL_ENABLED', false),
            'approvers' => array_values(array_filter(array_map('trim', explode(',', (string)env('CCTV_APPROVERS', ''))))),
        ],
    ],
];

return $config;