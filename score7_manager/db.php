<?php
require_once __DIR__ . '/config.php';
$conn = @new mysqli($db_host, $db_user, $db_pass, $db_name);
if ($conn->connect_error) {
    die('Erro na ligação à base de dados: ' . $conn->connect_error);
}
$conn->set_charset('utf8mb4');
?>
