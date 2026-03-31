<?php
require_once __DIR__ . '/functions.php';
require_admin();
$flash = flash();
$tournaments = tournaments_list();
?><!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title><?= h(APP_NAME) ?></title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
<?php include __DIR__ . '/partials/header.php'; ?>
<main class="container">
    <section class="hero">
        <div>
            <h1>Gestor de Torneios</h1>
            <p>Cria torneios com grupos, eliminatórias, logos e página pública para partilha.</p>
        </div>
        <a class="btn btn-primary" href="create_tournament.php">+ Criar Torneio</a>
    </section>

    <?php if ($flash): ?><div class="flash <?= h($flash['type']) ?>"><?= h($flash['message']) ?></div><?php endif; ?>

    <section class="grid cards-3">
        <div class="card stat"><span>Total de torneios</span><strong><?= count($tournaments) ?></strong></div>
        <div class="card stat"><span>Em curso</span><strong><?= count(array_filter($tournaments, fn($t)=>$t['status'] !== 'finished')) ?></strong></div>
        <div class="card stat"><span>Concluídos</span><strong><?= count(array_filter($tournaments, fn($t)=>$t['status'] === 'finished')) ?></strong></div>
    </section>

    <section class="section">
        <div class="section-head">
            <h2>Torneios</h2>
        </div>
        <div class="list">
            <?php foreach ($tournaments as $t): ?>
                <article class="card tournament-row">
                    <div class="tournament-main">
                        <h3><?= h($t['title']) ?></h3>
                        <p><?= h($t['sport']) ?> · <?= (int)$t['team_count'] ?> equipas · <?= h($t['status']) ?></p>
                        <p class="muted">Link público: <a href="public_tournament.php?slug=<?= urlencode($t['slug']) ?>" target="_blank"><?= h(APP_URL . '/public_tournament.php?slug=' . $t['slug']) ?></a></p>
                    </div>
                    <div class="actions">
                        <a class="btn" href="manage_tournament.php?id=<?= (int)$t['id'] ?>">Gerir</a>
                        <a class="btn" href="public_tournament.php?slug=<?= urlencode($t['slug']) ?>" target="_blank">Ver público</a>
                    </div>
                </article>
            <?php endforeach; ?>
            <?php if (!$tournaments): ?>
                <div class="card empty">Ainda não criaste nenhum torneio.</div>
            <?php endif; ?>
        </div>
    </section>
</main>
</body>
</html>