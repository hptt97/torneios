<?php
declare(strict_types=1);
session_start();

define('APP_NAME', 'Score7 MySQL');
define('DB_HOST', '127.0.0.1');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'score7_mysql');
define('UPLOAD_DIR', __DIR__ . '/uploads');
define('PUBLIC_UPLOADS', 'uploads');

if (!is_dir(UPLOAD_DIR)) {
    mkdir(UPLOAD_DIR, 0777, true);
}

function db(): mysqli {
    static $conn = null;
    if ($conn instanceof mysqli) return $conn;

    $tmp = new mysqli(DB_HOST, DB_USER, DB_PASS);
    if ($tmp->connect_error) {
        die('Erro ao ligar ao MySQL: ' . $tmp->connect_error);
    }
    $tmp->set_charset('utf8mb4');
    $tmp->query("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $tmp->select_db(DB_NAME);

    $schema = file_get_contents(__DIR__ . '/schema.sql');
    if ($schema !== false) {
        $tmp->multi_query($schema);
        do {
            if ($res = $tmp->store_result()) $res->free();
        } while ($tmp->more_results() && $tmp->next_result());
    }

    $conn = $tmp;
    return $conn;
}

const ADMIN_USER = 'admin';
const ADMIN_PASS = 'admin123';
