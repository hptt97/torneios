<?php if (!isset($pageTitle)) $pageTitle = 'Score7 Clone'; ?>
<!DOCTYPE html>
<html lang="pt">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
  <link rel="stylesheet" href="styles.css">
</head>
<body>
<div class="app-shell">
  <aside class="sidebar">
    <div>
      <div class="brand-box"><div class="brand-icon">S</div><div><strong>Score7 Style</strong><small>Gestão de torneios</small></div></div>
      <nav class="nav-links"><a href="index.php">Torneios</a><a href="create_tournament.php">Criar torneio</a></nav>
    </div>
    <div class="sidebar-foot">PHP + MySQL</div>
  </aside>
  <main class="main-content">
