<?php
require_once 'functions.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = create_tournament($_POST);
    redirect_to('tournament.php?id=' . $id . '&tab=settings&auto_draw_pots=1');
}

$pageTitle = 'Criar torneio';
include 'partials/header.php';
?>
<div class="app-shell">
  <aside class="sidebar">
    <div class="brand">
      <div class="brand-mini">S7</div>
      <div><strong>Score7 MySQL</strong><small>Assistente</small></div>
    </div>
    <nav class="side-nav">
      <a href="index.php">Torneios</a>
      <a class="active" href="create_tournament.php">Criar torneio</a>
      <a href="classificacao.php">Classificacao geral</a>
    </nav>
  </aside>

  <main class="main">
    <?php $fixedFormat = fixed_tournament_format(); ?>
    <div class="page-head">
      <div>
        <h1>Criar torneio</h1>
        <p>O formato e sempre fixo para o vosso torneio.</p>
      </div>
    </div>

    <section class="panel">
      <div class="panel-head"><h2>Formato fixo</h2></div>
      <div class="preview-box">
        <div class="preview-item"><span>Equipas</span><strong><?= $fixedFormat['teams_count'] ?></strong></div>
        <div class="preview-item"><span>Grupos</span><strong><?= $fixedFormat['groups_count'] ?></strong></div>
        <div class="preview-item"><span>Fase de grupos</span><strong>1 volta</strong></div>
        <div class="preview-item"><span>Eliminatoria</span><strong>Top 16 (oitavos)</strong></div>
      </div>
    </section>

    <form method="post" enctype="multipart/form-data" class="wizard">
      <section class="panel">
        <div class="panel-head"><h2>Capa do torneio (opcional)</h2></div>
        <label>Imagem de capa
          <input type="file" name="cover_image" accept=".png,.jpg,.jpeg,.webp,.gif">
        </label>
      </section>

      <section class="panel">
        <div class="panel-head"><h2>O que esta versao ja faz</h2></div>
        <div class="preview-box">
          <div class="preview-item"><span>Configuracoes</span><strong>Editaveis dentro do torneio</strong></div>
          <div class="preview-item"><span>Grupos</span><strong>Regenera quando mudas</strong></div>
          <div class="preview-item"><span>Jogos</span><strong>Fase de grupos + eliminatoria</strong></div>
          <div class="preview-item"><span>Pagina publica</span><strong>Partilha por link</strong></div>
        </div>
        <div class="standings-note">
          <p>Ao criar nova edicao, as 3 equipas que descem sao substituidas automaticamente por coeficientes das federacoes (2 vagas para #1 e 1 vaga para #2), com limite por pais: Portugal 4, Netherlands 3 e restantes 6. Se uma federacao estiver no limite, a vaga passa para a seguinte no ranking. Se nao houver clube novo dessa federacao, pode voltar um eliminado da mesma federacao.</p>
        </div>
      </section>

      <div class="actions-end">
        <a class="btn ghost" href="index.php">Cancelar</a>
        <button class="btn primary">Criar torneio</button>
      </div>
    </form>
  </main>
</div>
<?php include 'partials/footer.php'; ?>
