<?php
require_once __DIR__ . '/functions.php';
require_admin();

$id = (int)($_GET['id'] ?? 0);
$tournament = get_tournament($id);
if (!$tournament) die('Torneio não encontrado.');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $action = $_POST['action'] ?? '';
        $conn = db();

        if ($action === 'draw_groups') {
            generate_groups_and_matches($id);
            flash('Grupos e jogos gerados com sucesso.');
        } elseif ($action === 'save_team_names') {
            foreach ($_POST['team_name'] ?? [] as $teamId => $name) {
                $clean = trim($name);
                $teamId = (int)$teamId;
                if ($clean === '') continue;
                $stmt = $conn->prepare("UPDATE teams SET name = ? WHERE id = ? AND tournament_id = ?");
                $stmt->bind_param('sii', $clean, $teamId, $id);
                $stmt->execute();
                $stmt->close();
            }
            flash('Nomes das equipas atualizados.');
        } elseif ($action === 'upload_team_logos') {
            foreach (get_teams($id) as $team) {
                $field = 'logo_' . $team['id'];
                if (!empty($_FILES[$field]['name'])) {
                    $path = upload_file($field);
                    $stmt = $conn->prepare("UPDATE teams SET logo_path = ? WHERE id = ? AND tournament_id = ?");
                    $stmt->bind_param('sii', $path, $team['id'], $id);
                    $stmt->execute();
                    $stmt->close();
                }
            }
            flash('Logos atualizados.');
        } elseif ($action === 'save_match') {
            $matchId = (int)($_POST['match_id'] ?? 0);
            $home = (int)($_POST['home_score'] ?? 0);
            $away = (int)($_POST['away_score'] ?? 0);
            update_match_score($matchId, $home, $away);
            flash('Resultado guardado.');
        } elseif ($action === 'generate_knockout') {
            generate_knockout($id);
            flash('Fase eliminatória criada.');
        }
        redirect_to('manage_tournament.php?id=' . $id);
    } catch (Exception $e) {
        flash($e->getMessage(), 'error');
        redirect_to('manage_tournament.php?id=' . $id);
    }
}

$flash = flash();
$teams = get_teams($id);
$groups = get_groups($id);
$groupTeams = get_group_teams($id);
$groupTable = compute_group_table($id);
$groupMatches = get_matches($id, 'groups');
$knockoutMatches = get_matches($id, 'knockout');
$champion = get_champion($id);
$thirds = ((int)$tournament['team_count'] === 24) ? get_third_place_ranking($id) : [];
?><!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title><?= h($tournament['title']) ?> · Gestão</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
<?php include __DIR__ . '/partials/header.php'; ?>
<main class="container">
    <?php if ($flash): ?><div class="flash <?= h($flash['type']) ?>"><?= h($flash['message']) ?></div><?php endif; ?>

    <section class="hero hero-cover" <?php if ($tournament['cover_image']): ?>style="background-image:url('<?= h($tournament['cover_image']) ?>')"<?php endif; ?>>
        <div class="overlay">
            <div>
                <p class="eyebrow">Painel do torneio</p>
                <h1><?= h($tournament['title']) ?></h1>
                <p><?= h($tournament['sport']) ?> · <?= (int)$tournament['team_count'] ?> equipas · Estado: <?= h($tournament['status']) ?></p>
                <p class="muted">Link público: <a href="public_tournament.php?slug=<?= urlencode($tournament['slug']) ?>" target="_blank"><?= h(APP_URL . '/public_tournament.php?slug=' . $tournament['slug']) ?></a></p>
            </div>
            <div class="actions">
                <a class="btn" target="_blank" href="public_tournament.php?slug=<?= urlencode($tournament['slug']) ?>">Abrir público</a>
                <?php if (!$groups): ?>
                <form method="post"><input type="hidden" name="action" value="draw_groups"><button class="btn btn-primary">Sortear grupos</button></form>
                <?php endif; ?>
                <?php if ($groups && !$knockoutMatches && all_group_matches_played($id)): ?>
                <form method="post"><input type="hidden" name="action" value="generate_knockout"><button class="btn btn-primary">Gerar eliminatória</button></form>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <section class="grid cards-4">
        <div class="card stat"><span>Equipas</span><strong><?= count($teams) ?></strong></div>
        <div class="card stat"><span>Grupos</span><strong><?= (int)$tournament['group_count'] ?></strong></div>
        <div class="card stat"><span>Jogos da fase de grupos</span><strong><?= count($groupMatches) ?></strong></div>
        <div class="card stat"><span>Eliminatória</span><strong><?= (int)$tournament['knockout_size'] ?></strong></div>
    </section>

    <section class="section">
        <div class="section-head"><h2>Equipas</h2></div>
        <div class="grid two-col">
            <form method="post" class="card stack">
                <input type="hidden" name="action" value="save_team_names">
                <?php foreach ($teams as $team): ?>
                    <label>
                        <?= h('Equipa #' . $team['id']) ?>
                        <input type="text" name="team_name[<?= (int)$team['id'] ?>]" value="<?= h($team['name']) ?>">
                    </label>
                <?php endforeach; ?>
                <button class="btn btn-primary">Guardar nomes</button>
            </form>

            <form method="post" enctype="multipart/form-data" class="card stack">
                <input type="hidden" name="action" value="upload_team_logos">
                <?php foreach ($teams as $team): ?>
                    <div class="logo-field">
                        <div class="team-inline">
                            <?php if ($team['logo_path']): ?><img class="logo" src="<?= h($team['logo_path']) ?>" alt=""><?php else: ?><div class="logo placeholder"><?= strtoupper(substr($team['name'],0,1)) ?></div><?php endif; ?>
                            <span><?= h($team['name']) ?></span>
                        </div>
                        <input type="file" name="logo_<?= (int)$team['id'] ?>" accept=".png,.jpg,.jpeg,.webp,.gif">
                    </div>
                <?php endforeach; ?>
                <button class="btn btn-primary">Guardar logos</button>
            </form>
        </div>
    </section>

    <?php if ($groups): ?>
    <section class="section">
        <div class="section-head"><h2>Grupos</h2></div>
        <div class="grid cards-<?= min(4, max(2, count($groups))) ?>">
            <?php foreach ($groups as $group): ?>
                <article class="card">
                    <h3>Grupo <?= h($group['name']) ?></h3>
                    <div class="team-list">
                        <?php foreach (($groupTeams[$group['id']] ?? []) as $row): ?>
                            <div class="team-inline">
                                <?php if ($row['logo_path']): ?><img class="logo" src="<?= h($row['logo_path']) ?>" alt=""><?php else: ?><div class="logo placeholder"><?= strtoupper(substr($row['team_name'],0,1)) ?></div><?php endif; ?>
                                <span><?= h($row['team_name']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="section">
        <div class="section-head"><h2>Classificações</h2></div>
        <div class="grid cards-<?= min(3, max(2, count($groups))) ?>">
            <?php foreach ($groups as $group): ?>
                <?php $rows = array_values($groupTable[$group['id']] ?? []); ?>
                <article class="card">
                    <h3>Grupo <?= h($group['name']) ?></h3>
                    <table class="table">
                        <thead><tr><th>#</th><th>Equipa</th><th>Pts</th><th>J</th><th>DG</th></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $i => $row): ?>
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
        <?php if ($thirds): ?>
            <div class="card mt-16">
                <h3>Melhores terceiros</h3>
                <table class="table">
                    <thead><tr><th>#</th><th>Grupo</th><th>Equipa</th><th>Pts</th><th>DG</th><th>GM</th></tr></thead>
                    <tbody>
                    <?php foreach ($thirds as $i => $row): ?>
                        <tr>
                            <td><?= $i+1 ?></td>
                            <td><?= h($row['group_name']) ?></td>
                            <td><?= h($row['name']) ?></td>
                            <td><?= $row['pts'] ?></td>
                            <td><?= $row['gd'] ?></td>
                            <td><?= $row['gf'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="muted">Nos formatos com vagas extra, o sistema apura automaticamente os melhores classificados adicionais da posição seguinte entre todos os grupos.</p>
            </div>
        <?php endif; ?>
    </section>

    <section class="section">
        <div class="section-head"><h2>Jogos da fase de grupos</h2></div>
        <div class="list">
            <?php foreach ($groupMatches as $match): ?>
                <article class="card match-row">
                    <div>
                        <p class="muted">Grupo <?= h($match['group_name']) ?></p>
                        <strong><?= h($match['home_name'] ?: 'TBD') ?> vs <?= h($match['away_name'] ?: 'TBD') ?></strong>
                    </div>
                    <form method="post" class="score-form inline-form">
                        <input type="hidden" name="action" value="save_match">
                        <input type="hidden" name="match_id" value="<?= (int)$match['id'] ?>">
                        <input type="number" name="home_score" min="0" value="<?= h($match['home_score']) ?>" required>
                        <span>-</span>
                        <input type="number" name="away_score" min="0" value="<?= h($match['away_score']) ?>" required>
                        <button class="btn">Guardar</button>
                    </form>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($knockoutMatches): ?>
    <section class="section">
        <div class="section-head"><h2>Eliminatória</h2></div>
        <?php if ($champion): ?>
            <div class="card champion">
                <span>Campeão</span>
                <strong><?= h($champion['name']) ?></strong>
            </div>
        <?php endif; ?>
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
                            <div class="muted"><?= h($match['notes']) ?></div>
                            <div class="pair"><?= h($match['home_name'] ?: 'TBD') ?> <span><?= $match['home_score'] !== null ? (int)$match['home_score'] : '' ?></span></div>
                            <div class="pair"><?= h($match['away_name'] ?: 'TBD') ?> <span><?= $match['away_score'] !== null ? (int)$match['away_score'] : '' ?></span></div>
                            <?php if ($match['home_team_id'] && $match['away_team_id']): ?>
                            <form method="post" class="score-form inline-form mt-12">
                                <input type="hidden" name="action" value="save_match">
                                <input type="hidden" name="match_id" value="<?= (int)$match['id'] ?>">
                                <input type="number" name="home_score" min="0" value="<?= h($match['home_score']) ?>" required>
                                <span>-</span>
                                <input type="number" name="away_score" min="0" value="<?= h($match['away_score']) ?>" required>
                                <button class="btn">Guardar</button>
                            </form>
                            <?php endif; ?>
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