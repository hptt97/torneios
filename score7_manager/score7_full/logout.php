<?php
require_once __DIR__ . '/functions.php';
session_destroy();
session_start();
flash('Sessão terminada.');
redirect_to('login.php');
?>