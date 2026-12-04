<?php

use Pinga\Db\PdoDatabase;

require_once __DIR__ . '/config.php';

$driver = envi('DB_DRIVER', 'sqlite');
$database = envi('DB_DATABASE', 'var/credena.sqlite');
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
if ($driver === 'sqlite') {
    $path = str_starts_with($database, '/') ? $database : dirname(__DIR__) . '/' . $database;
    $pdo = new PDO('sqlite:' . $path, options: $options);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
} elseif (in_array($driver, ['mysql', 'pgsql'], true)) {
    $host = envi('DB_HOST', '127.0.0.1');
    $port = envi('DB_PORT') ?: ($driver === 'mysql' ? '3306' : '5432');
    $dsn = "$driver:host=$host;port=$port;dbname=$database";
    if ($driver === 'mysql') {
        $dsn .= ';charset=utf8mb4';
    }
    $pdo = new PDO($dsn, envi('DB_USERNAME', ''), envi('DB_PASSWORD', ''), $options);
} else {
    throw new RuntimeException('Unsupported DB_DRIVER.');
}
$db = PdoDatabase::fromPdo($pdo);
