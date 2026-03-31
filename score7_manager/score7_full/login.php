<?php
require_once __DIR__ . '/functions.php';

if (is_admin()) redirect_to('index.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    $conn = db();
    $stmt = $conn->prepare("SELECT * FROM admins WHERE username = ?");
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $admin = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($admin && password_verify($password, $admin['password_hash'])) {
        $_SESSION['admin_id'] = $admin['id'];
        $_SESSION['admin_username'] = $admin['username'];
        flash('Login efetuado com sucesso.');
        redirect_to('index.php');
    } else {
        flash('Credenciais inválidas.', 'error');
    }
}
$flash = flash();
?><!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Login Admin</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body class="auth-page">
<div class="auth-card">
    <h1>Painel Admin</h1>
    <p>Entra para gerir torneios.</p>
    <?php if ($flash): ?><div class="flash <?= h($flash['type']) ?>"><?= h($flash['message']) ?></div><?php endif; ?>
    <form method="post" class="stack">
        <label>Utilizador
            <input type="text" name="username" required value="admin">
        </label>
        <label>Palavra-passe
            <input type="password" name="password" required value="admin123">
        </label>
        <button class="btn btn-primary">Entrar</button>
    </form>
    <p class="muted">Credenciais por defeito: admin / admin123</p>
</div>
</body>
</html>