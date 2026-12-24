<?php
declare(strict_types=1);

function erp_config(): array {
    $file = __DIR__ . '/../config/config.php';
    if (is_file($file)) {
        $cfg = require $file;
        if (is_array($cfg)) return $cfg;
    }
    return [
        'db_host' => getenv('ERP_DB_HOST') ?: 'localhost',
        'db_name' => getenv('ERP_DB_NAME') ?: 'enterprise_erp',
        'db_user' => getenv('ERP_DB_USER') ?: 'root',
        'db_pass' => getenv('ERP_DB_PASS') ?: '',
        'app_name' => 'Enterprise ERP',
        'company' => 'Morning-IT',
    ];
}

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $c = erp_config();
    $dsn = 'mysql:host=' . $c['db_host'] . ';dbname=' . $c['db_name'] . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $c['db_user'], $c['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function e($v): string {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}
function money($v): string {
    return '৳' . number_format((float)$v, 2);
}
function num($v): float {
    $n = filter_var($v, FILTER_VALIDATE_FLOAT);
    return $n === false ? 0.0 : (float)$n;
}
function today_bd(): string {
    $tz = new DateTimeZone('Asia/Dhaka');
    return (new DateTime('now', $tz))->format('Y-m-d');
}
