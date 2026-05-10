<?php
// MySQL check
try {
    $pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'root', '');
    echo "MySQL: CONNECTED" . PHP_EOL;
    $pdo->exec('CREATE DATABASE IF NOT EXISTS multi_vendor_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    echo "Database: multi_vendor_db CREATED/VERIFIED" . PHP_EOL;
    // Check existing tables
    $pdo2 = new PDO('mysql:host=127.0.0.1;port=3306;dbname=multi_vendor_db', 'root', '');
    $tables = $pdo2->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    echo "Existing tables: " . (count($tables) ? implode(', ', $tables) : 'NONE') . PHP_EOL;
} catch (Exception $e) {
    echo "MySQL ERROR: " . $e->getMessage() . PHP_EOL;
}

// Redis check
$sock = @fsockopen('127.0.0.1', 6379, $errno, $errstr, 2);
if ($sock) {
    echo "Redis: REACHABLE" . PHP_EOL;
    fclose($sock);
} else {
    echo "Redis: NOT REACHABLE - " . $errstr . PHP_EOL;
}
