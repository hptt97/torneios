<?php
require_once 'functions.php';
$id = (int)($_GET['id'] ?? 0);
$tab = $_GET['tab'] ?? 'overview';
$tournament = get_tournament($id);
if (!$tournament) die('Torneio não encontrado.');

$groups = get_groups($id);
$rankings = group_rankings($id);
$rounds = get_knockout_rounds($id);
$teamMap = team_map($id);
$champion = champion_name($id);
$placementMode = (string)($tournament['placement_mode'] ?? 'top16');
$qualifiersPerGroup = (int)($tournament['qualifiers_per_group'] ?? 0);
$extraQualifierRank = (int)($tournament['extra_qualifier_rank'] ?? 0);
$extraQualifierCount = (int)($tournament['extra_qualifier_count'] ?? 0);
$knockoutSize = knockout_size_from_mode($placementMode);
$firstKnockoutRound = knockout_round_name($knockoutSize);

$pageTitle = $tournament['name'];
include 'partials/header.php';
?>
<div class="public-shell">
  <header class="public-topbar">
    <div class="brand-inline"><div class="brand-mini">S7</div><strong><?= esc($tournament['name']) ?></strong></div>
    <nav>
      <a class="<?= nav_active('overview', $tab) ?>" href="public.php?id=<?= $id ?>&tab=overview">Overview</a>
      <a class="<?= nav_active('matches', $tab) ?>" href="public.php?id=<?= $id ?>&tab=matches">Jogos</a>
      <a class="<?= nav_active('standings', $tab) ?>" href="public.php?id=<?= $id ?>&tab=standings">Classificação</a>
      <a class="<?= nav_active('bracket', $tab) ?>" href="public.php?id=<?= $id ?>&tab=bracket">Bracket</a>
    </nav>
  </header>

  <main class="public-main">
    <section class="hero public">
      <?php if (!empty($tournament['cover_image'])): ?><img src="<?= esc($tournament['cover_image']) ?>" alt=""><?php endif; ?>
      <div>
        <div class="eyebrow">Página pública</div>
        <h1><?= esc($tournament['name']) ?></h1>
        <p><?= (int)$tournament['teams_count'] ?> equipas · campeão <?= esc($champion ?? 'por definir') ?></p>
      </div>
    </section>

    <?php if ($tab === 'overview'): ?>
      <div class="grid cards4">
        <div class="stat-card"><span>Equipas</span><strong><?= (int)$tournament['teams_count'] ?></strong></div>
        <div class="stat-card"><span>Grupos</span><strong><?= (int)$tournament['groups_count'] ?></strong></div>
        <div class="stat-card"><span>Estado</span><strong><?= esc($tournament['status']) ?></strong></div>
        <div class="stat-card"><span>Campeão</span><strong><?= esc($champion ?? '—') ?></strong></div>
      </div>
    <?php elseif ($tab === 'matches'): ?>
      <?php foreach ($groups as $g): ?>
      <section class="panel">
        <div class="panel-head"><h2><?= esc($g['name']) ?></h2></div>
        <div class="public-list">
          <?php foreach ($g['matches'] as $m): ?>
          <div class="public-match">
            <span><?= render_team_identity(team_name($teamMap, $m['home_team_id']), team_logo($teamMap, $m['home_team_id']), 'sm') ?></span>
            <strong><?= ($m['home_score'] ?? '-') . ' : ' . ($m['away_score'] ?? '-') ?></strong>
            <span><?= render_team_identity(team_name($teamMap, $m['away_team_id']), team_logo($teamMap, $m['away_team_id']), 'sm') ?></span>
          </div>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endforeach; ?>
    <?php elseif ($tab === 'standings'): ?>
      <section class="panel">
        <div class="panel-head"><h2>Apuramento</h2></div>
        <div class="standings-note">
          <span class="qualify-pill primary"><?= (int)$qualifiersPerGroup ?> diretos por grupo</span>
          <p>Os <?= (int)$qualifiersPerGroup ?> primeiros de cada grupo avancam para <?= esc(strtolower($firstKnockoutRound)) ?>.</p>
          <?php if ($extraQualifierCount > 0 && $extraQualifierRank > 0): ?>
            <p>Tambem contam <?= (int)$extraQualifierCount ?> melhores classificados em <?= (int)$extraQualifierRank ?>.º lugar.</p>
          <?php endif; ?>
        </div>
      </section>
      <?php foreach ($groups as $g): $table = $rankings[$g['letter']] ?? []; ?>
      <section class="panel">
        <div class="panel-head"><h2><?= esc($g['name']) ?></h2></div>
        <div class="table-wrap">
          <table>
            <thead><tr><th>#</th><th>Equipa</th><th>P</th><th>V</th><th>E</th><th>D</th><th>GM</th><th>GS</th><th>DG</th><th>Pts</th><th>Ap.</th></tr></thead>
            <tbody>
              <?php foreach ($table as $i => $row): ?>
              <?php
                $position = $i + 1;
                $isDirect = $position <= $qualifiersPerGroup;
                $isExtraCandidate = !$isDirect && $extraQualifierCount > 0 && $extraQualifierRank > 0 && $position === $extraQualifierRank;
                $rowClass = $isDirect ? 'row-qualified' : ($isExtraCandidate ? 'row-extra' : 'row-eliminated');
              ?>
              <tr class="<?= $rowClass ?>">
                <td><?= $position ?></td>
                <td><?= render_team_identity($row['team_name'], $row['logo'] ?? null, 'sm') ?></td>
                <td><?= $row['p'] ?></td>
                <td><?= $row['w'] ?></td>
                <td><?= $row['d'] ?></td>
                <td><?= $row['l'] ?></td>
                <td><?= $row['gf'] ?></td>
                <td><?= $row['ga'] ?></td>
                <td><?= $row['gd'] ?></td>
                <td><strong><?= $row['pts'] ?></strong></td>
                <td>
                  <?php if ($isDirect): ?>
                    <span class="qualify-pill primary">Direto</span>
                  <?php elseif ($isExtraCandidate): ?>
                    <span class="qualify-pill warn">Melhor <?= (int)$extraQualifierRank ?>.º</span>
                  <?php else: ?>
                    <span class="qualify-pill neutral">Fora</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
      <?php endforeach; ?>
    <?php elseif ($tab === 'bracket'): ?>
      <section class="panel">
        <div class="panel-head"><h2>Bracket</h2></div>
        <div class="bracket">
          <?php foreach ($rounds as $round): ?>
          <div class="bracket-round">
            <div class="round-title"><?= esc($round['round_name']) ?></div>
            <?php foreach ($round['matches'] as $m): ?>
            <div class="bracket-match">
              <div class="bm-team"><span><?= render_team_identity(team_name($teamMap, $m['home_team_id']), team_logo($teamMap, $m['home_team_id']), 'sm') ?></span> <strong><?= $m['home_score'] ?? '' ?></strong></div>
              <div class="bm-team"><span><?= render_team_identity(team_name($teamMap, $m['away_team_id']), team_logo($teamMap, $m['away_team_id']), 'sm') ?></span> <strong><?= $m['away_score'] ?? '' ?></strong></div>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endif; ?>
  </main>
</div>
<?php include 'partials/footer.php'; ?>
