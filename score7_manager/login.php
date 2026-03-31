<?php
require_once 'functions.php';
db();
ensure_schema_upgrades();

if (is_logged_in()) redirect_to('index.php');
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = trim($_POST['username'] ?? '');
    $p = trim($_POST['password'] ?? '');
    if ($u === ADMIN_USER && $p === ADMIN_PASS) {
        $_SESSION['user'] = ADMIN_USER;
        redirect_to('index.php');
    } else {
        $error = 'Credenciais inválidas.';
    }
}

$pageTitle = 'Login';
include 'partials/header.php';
?>
<div class="auth-shell">
  <div class="auth-card">
    <div class="brand-mini">S7</div>
    <h1>Entrar no painel</h1>
    <p>Versão MySQL com visual mais claro e organização mais próxima do que pediste.</p>
    <?php if ($error): ?><div class="alert error"><?= esc($error) ?></div><?php endif; ?>
    <form method="post" class="stack-lg">
      <label>Utilizador
        <input type="text" name="username" value="admin" required>
      </label>
      <label>Palavra-passe
        <input type="password" name="password" value="admin123" required>
      </label>
      <button class="btn primary wide">Entrar</button>
    </form>
    <div class="helper">Demo: <strong>admin</strong> / <strong>admin123</strong></div>
  </div>
</div>
<?php include 'partials/footer.php'; ?>
