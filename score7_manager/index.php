<?php
require_once 'functions.php';
require_login();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['delete_tournament'])) {
        delete_tournament((int)($_POST['tournament_id'] ?? 0));
    }
    if (isset($_POST['save_history_entry'])) {
        add_winner_history_entry($_POST);
    }
    if (isset($_POST['delete_history_entry'])) {
        delete_winner_history_entry((int)($_POST['history_id'] ?? 0));
    }
    if (isset($_POST['clear_history'])) {
        clear_manual_winner_history();
    }
    redirect_to('index.php');
}
$tournaments = get_tournaments();
$winnerHistory = get_winner_history();
$fixedFormat = fixed_tournament_format();
$nextEdition = next_tournament_edition();

$pageTitle = 'Torneios';
include 'partials/header.php';
?>
<div class="app-shell">
  <aside class="sidebar">
    <div class="brand">
      <div class="brand-mini">S7</div>
      <div><strong>Score7 MySQL</strong><small>Admin</small></div>
    </div>
    <nav class="side-nav">
      <a class="active" href="index.php">Torneios</a>
      <a href="create_tournament.php">Criar torneio</a>
      <a href="classificacao.php">Classificacao geral</a>
    </nav>
    <div class="side-foot"><a href="logout.php">Terminar sessão</a></div>
  </aside>

  <main class="main">
    <div class="page-head">
      <div>
        <h1>Os teus torneios</h1>
        <p>Painel claro, cards, overview e navegação mais próxima do estilo que querias.</p>
      </div>
      <a class="btn primary" href="create_tournament.php">Novo torneio</a>
    </div>

    <div class="grid cards4">
      <div class="stat-card"><span>Total</span><strong><?= count($tournaments) ?></strong></div>
      <div class="stat-card"><span>Ativos</span><strong><?= count(array_filter($tournaments, fn($t) => ($t['status'] ?? '') === 'active')) ?></strong></div>
      <div class="stat-card"><span>Rascunho</span><strong><?= count(array_filter($tournaments, fn($t) => ($t['status'] ?? '') === 'draft')) ?></strong></div>
      <div class="stat-card"><span>Equipas</span><strong><?= array_sum(array_map(fn($t) => (int)$t['teams_count'], $tournaments)) ?></strong></div>
    </div>

    <section class="panel">
      <div class="panel-head"><h2>Lista de torneios</h2></div>
      <?php if (!$tournaments): ?>
        <div class="empty">Ainda não criaste nenhum torneio.</div>
      <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Nome</th>
              <th>Equipas</th>
              <th>Grupos</th>
              <th>Estado</th>
              <th>Atualizado</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($tournaments as $t): ?>
            <tr>
              <td><strong><?= esc($t['name']) ?></strong><br><small><?= esc($t['slug']) ?></small></td>
              <td><?= (int)$t['teams_count'] ?></td>
              <td><?= (int)$t['groups_count'] ?></td>
              <td><span class="badge"><?= esc($t['status']) ?></span></td>
              <td><?= esc($t['updated_at']) ?></td>
              <td>
                <div class="table-actions">
                  <a class="btn ghost sm" href="tournament.php?id=<?= (int)$t['id'] ?>">Abrir</a>
                  <a class="btn ghost sm" target="_blank" href="public.php?id=<?= (int)$t['id'] ?>">Publico</a>
                  <button
                    type="button"
                    class="btn ghost sm js-copy-share-link"
                    data-share-path="public.php?id=<?= (int)$t['id'] ?>"
                  >
                    Copiar link
                  </button>
                  <form method="post" onsubmit="return confirm('Eliminar este torneio? Esta acao nao pode ser revertida.');">
                    <input type="hidden" name="tournament_id" value="<?= (int)$t['id'] ?>">
                    <button class="btn danger sm" name="delete_tournament" value="1">Eliminar</button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </section>

    <div class="grid two">
      <section class="panel">
        <div class="panel-head"><h2>Adicionar final antiga</h2></div>
        <form method="post" class="wizard">
          <label>Nome da serie
            <input type="text" value="<?= esc(tournament_series_name()) ?>" readonly>
          </label>

          <label>Numero da edicao
            <input type="number" name="edition_number" min="1" value="<?= $nextEdition ?>" required>
          </label>

          <label>Vencedor
            <input type="text" name="winner_name" required placeholder="Ex.: Real Madrid">
          </label>

          <label>Finalista
            <input type="text" name="finalist_name" required placeholder="Ex.: Barcelona">
          </label>

          <div class="actions-end">
            <button class="btn primary" name="save_history_entry" value="1">Guardar no historico</button>
          </div>
        </form>
      </section>

      <section class="panel">
        <div class="panel-head">
          <h2>Historico de vencedores</h2>
          <?php if ($winnerHistory): ?>
            <form method="post">
              <button class="btn ghost sm" name="clear_history" value="1">Apagar historico</button>
            </form>
          <?php endif; ?>
        </div>
        <?php if (!$winnerHistory): ?>
          <div class="empty">Ainda nao existe historico registado.</div>
        <?php else: ?>
          <div class="history-list">
            <?php foreach ($winnerHistory as $entry): ?>
              <article class="history-card">
                <div class="history-card-head">
                  <div>
                    <small class="history-series"><?= esc(tournament_series_name()) ?></small>
                    <strong class="history-season">Edicao <?= (int)($entry['edition_number'] ?? 1) ?></strong>
                  </div>
                </div>

                <?php $winnerLogo = auto_team_logo($entry['winner_name']); ?>
                <div class="history-line">
                  <div class="history-badge">
                    <?php if ($winnerLogo): ?>
                      <img src="<?= esc($winnerLogo) ?>" alt="<?= esc($entry['winner_name']) ?>" width="44" height="44">
                    <?php else: ?>
                      <span><?= esc(team_initials($entry['winner_name'])) ?></span>
                    <?php endif; ?>
                  </div>
                  <div class="history-copy">
                    <strong class="history-team-name"><?= esc($entry['winner_name']) ?></strong>
                    <small class="history-role">Vencedor</small>
                  </div>
                </div>

                <?php $finalistLogo = auto_team_logo($entry['finalist_name']); ?>
                <div class="history-line">
                  <div class="history-badge">
                    <?php if ($finalistLogo): ?>
                      <img src="<?= esc($finalistLogo) ?>" alt="<?= esc($entry['finalist_name']) ?>" width="44" height="44">
                    <?php else: ?>
                      <span><?= esc(team_initials($entry['finalist_name'])) ?></span>
                    <?php endif; ?>
                  </div>
                  <div class="history-copy">
                    <strong class="history-team-name"><?= esc($entry['finalist_name']) ?></strong>
                    <small class="history-role">Vice</small>
                  </div>
                </div>

                <form method="post" class="history-actions">
                  <input type="hidden" name="history_id" value="<?= (int)$entry['id'] ?>">
                  <button class="btn ghost sm" name="delete_history_entry" value="1">Apagar</button>
                </form>
              </article>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>
    </div>
  </main>
</div>
<?php include 'partials/footer.php'; ?>
