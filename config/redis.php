<?php
// File: %ROOT%/config/redis.php
declare(strict_types=1);

/**
 * Optional Redis client.
 * Assumes env() exists (from bootstrap).
 */

if (!function_exists('getRedisClient')) {
    function getRedisClient(): ?Redis
    {
        static $client = null;
        static $attempted = false;

        if ($attempted) {
            return $client;
        }
        $attempted = true;

        if (!class_exists('Redis')) {
            $client = null;
            return null;
        }

        $host = (string)env('REDIS_HOST', '');
        $port = (int)env('REDIS_PORT', 6379);
        $pass = (string)env('REDIS_PASS', '');
        $db   = (int)env('REDIS_DB', 0);

        if ($host === '') {
            $client = null;
            return null;
        }

        try {
            $r = new Redis();

            $timeout = (float)env('REDIS_TIMEOUT', '1.5');
            $r->connect($host, $port, $timeout);

            if ($pass !== '') {
                $r->auth($pass);
            }

            if ($db > 0) {
                $r->select($db);
            }
			
            $client = $r;
            return $client;
        } catch (Throwable $e) {
            if (function_exists('app_log')) {
                app_log('WARN', 'Redis unavailable (continuing without cache)', [
                    'error' => $e->getMessage(),
                    'host'  => $host,
                    'port'  => $port,
                ]);
            }
            $client = null;
            return null;
        }
    }
}

/**
 * Backward-compat alias for older code that calls getRedisInstance()
 */
if (!function_exists('getRedisInstance')) {
    function getRedisInstance(): ?Redis
    {
        return getRedisClient();
    }
}