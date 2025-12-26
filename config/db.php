<?php
// File: %ROOT%/config/db.php
declare(strict_types=1);

/**
 * Database factory.
 * Assumes env() exists (from bootstrap).
 */

if (!function_exists('db')) {
    function db(): PDO
    {
        static $pdo = null;
        if ($pdo instanceof PDO) {
            return $pdo;
        }

        $host = (string)env('DB_HOST', '127.0.0.1');
        $port = (string)env('DB_PORT', '3306');
        $name = (string)env('DB_NAME', '');
        $user = (string)env('DB_USER', '');
        $pass = (string)env('DB_PASS', '');

        if ($name === '' || $user === '') {
            throw new RuntimeException('Database configuration incomplete: DB_NAME and DB_USER must be set.');
        }

        $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";

        try {
            $pdo = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            throw new RuntimeException('Database connection failed: ' . $e->getMessage(), 0, $e);
        }

        return $pdo;
    }
}