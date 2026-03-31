<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
date_default_timezone_set('Europe/Lisbon');

define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'score7_full');

define('APP_NAME', 'Score7 Full');
define('APP_URL', 'http://localhost/score7_full');

function db() {
    static $conn = null;
    if ($conn instanceof mysqli) {
        return $conn;
    }
    $root = @new mysqli(DB_HOST, DB_USER, DB_PASS);
    if ($root->connect_error) {
        die('Erro de ligação ao MySQL: ' . $root->connect_error);
    }
    $root->query("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $root->close();

    $conn = @new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
        die('Erro de ligação à base de dados: ' . $conn->connect_error);
    }
    $conn->set_charset('utf8mb4');
    return $conn;
}

function ensure_schema() {
    $conn = db();
    $sql = file_get_contents(__DIR__ . '/schema.sql');
    if (!$conn->multi_query($sql)) {
        die('Erro ao criar schema: ' . $conn->error);
    }
    do { if ($res = $conn->store_result()) { $res->free(); } } while ($conn->more_results() && $conn->next_result());

    // Seed admin if missing
    $username = 'admin';
    $passwordHash = password_hash('admin123', PASSWORD_DEFAULT);
    $stmt = $conn->prepare("SELECT id FROM admins WHERE username = ?");
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$exists) {
        $stmt = $conn->prepare("INSERT INTO admins (username, password_hash, created_at) VALUES (?, ?, NOW())");
        $stmt->bind_param('ss', $username, $passwordHash);
        $stmt->execute();
        $stmt->close();
    }
}

ensure_schema();
?>