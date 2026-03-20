<?php
/**
 * Database Configuration — Gyanam India Educational Services
 * PDO connection with UTF-8, exception mode, and prepared statements.
 */

define('DB_HOST', 'localhost');
define('DB_NAME', 'u587292075_gyanam_db_1');
define('DB_USER', 'u587292075_Gyanam_db');
define('DB_PASS', 'Gyanam_db@123');
define('DB_CHARSET', 'utf8mb4');

function getDBConnection(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log('Database Connection Error: ' . $e->getMessage());
            die('A system error occurred. Please try again later.');
        }
    }
    return $pdo;
}
