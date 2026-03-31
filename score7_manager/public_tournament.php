<?php
require_once __DIR__ . '/functions.php';
$slug = $_GET['slug'] ?? '';
$tournament = get_tournament_by_slug($slug);
if (!$tournament) die('Torneio não encontrado.');

$id = (int)$tournament['id'];
$groups = get_groups($id);
$groupTeams = get_group_teams($id);
$groupTable = compute_group_table($id);
$groupMatches = get_matches($id, 'groups');
$knockoutMatches = get_matches($id, 'knockout');
$champion = get_champion($id);
?><!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title><?= h($tournament['title']) ?></title>
    <link rel="stylesheet" href="styles.css">
</head>
<body class="public-page">
<header class="public-hero" <?php if ($tournament['cover_image']): ?>style="background-image:url('<?= h($tournament['cover_image']) ?>')"<?php endif; ?>>
    <div class="overlay container">
        <p class="eyebrow">Torneio público</p>
        <h1><?= h($tournament['title']) ?></h1>
        <p><?= h($tournament['sport']) ?> · <?= (int)$tournament['team_count'] ?> equipas</p>
        <?php if ($champion): ?><div class="champion-badge">Campeão: <?= h($champion['name']) ?></div><?php endif; ?>
    </div>
</header>

<main class="container">
    <section class="grid cards-4">
        <div class="card stat"><span>Equipas</span><strong><?= (int)$tournament['team_count'] ?></strong></div>
        <div class="card stat"><span>Grupos</span><strong><?= (int)$tournament['group_count'] ?></strong></div>
        <div class="card stat"><span>Jogos</span><strong><?= count($groupMatches) + count($knockoutMatches) ?></strong></div>
        <div class="card stat"><span>Estado</span><strong><?= h($tournament['status']) ?></strong></div>
    </section>

    <?php if ($groups): ?>
    <section class="section">
        <div class="section-head"><h2>Grupos</h2></div>
        <div class="grid cards-<?= min(4, max(2, count($groups))) ?>">
            <?php foreach ($groups as $group): ?>
            <article class="card">
                <h3>Grupo <?= h($group['name']) ?></h3>
                <table class="table">
                    <thead><tr><th>#</th><th>Equipa</th><th>Pts</th><th>J</th><th>DG</th></tr></thead>
                    <tbody>
                    <?php foreach (array_values($groupTable[$group['id']] ?? []) as $i => $row): ?>
                        <tr>
                            <td><?= $i+1 ?></td>
                            <td><?= h($row['name']) ?></td>
                            <td><?= $row['pts'] ?></td>
                            <td><?= $row['p'] ?></td>
                            <td><?= $row['gd'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </article>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($groupMatches): ?>
    <section class="section">
        <div class="section-head"><h2>Jogos</h2></div>
        <div class="list">
        <?php foreach ($groupMatches as $match): ?>
            <article class="card match-row">
                <div><p class="muted">Grupo <?= h($match['group_name']) ?></p><strong><?= h($match['home_name']) ?> vs <?= h($match['away_name']) ?></strong></div>
                <div class="result-pill"><?= $match['home_score'] !== null ? (int)$match['home_score'] : '-' ?> : <?= $match['away_score'] !== null ? (int)$match['away_score'] : '-' ?></div>
            </article>
        <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($knockoutMatches): ?>
    <section class="section">
        <div class="section-head"><h2>Eliminatória</h2></div>
        <div class="bracket">
            <?php
            $byRound = [];
            foreach ($knockoutMatches as $m) $byRound[$m['round_name']][] = $m;
            $order = ['Oitavos-de-final', 'Quartos-de-final', 'Meias-finais', 'Final'];
            foreach ($order as $roundName):
                if (empty($byRound[$roundName])) continue;
            ?>
                <div class="bracket-col">
                    <h3><?= h($roundName) ?></h3>
                    <?php foreach ($byRound[$roundName] as $match): ?>
                        <article class="card bracket-match">
                            <div class="pair"><?= h($match['home_name'] ?: 'TBD') ?> <span><?= $match['home_score'] !== null ? (int)$match['home_score'] : '' ?></span></div>
                            <div class="pair"><?= h($match['away_name'] ?: 'TBD') ?> <span><?= $match['away_score'] !== null ? (int)$match['away_score'] : '' ?></span></div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
</main>
</body>
</html>