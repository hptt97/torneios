<?php
require_once __DIR__ . '/functions.php';
require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $title = trim($_POST['title'] ?? '');
        $sport = trim($_POST['sport'] ?? 'Futebol');
        $teamCount = (int)($_POST['team_count'] ?? 0);
        $rawTeams = trim($_POST['teams'] ?? '');

        if ($title === '') throw new Exception('Escreve o nome do torneio.');
        $format = tournament_format($teamCount);
        if (!$format) throw new Exception('Escolhe 8, 16, 24 ou 32 equipas.');

        $lines = preg_split('/\r\n|\r|\n/', $rawTeams);
        $teamNames = array_values(array_filter(array_map('trim', $lines), fn($n) => $n !== ''));
        if (count($teamNames) !== $teamCount) {
            throw new Exception("Tens de indicar exatamente $teamCount equipas.");
        }

        $cover = null;
        if (!empty($_FILES['cover_image']['name'])) {
            $cover = upload_file('cover_image');
        }

        $tournamentId = create_tournament_with_teams($title, $sport, $teamCount, $teamNames, $cover);
        flash('Torneio criado com sucesso.');
        redirect_to('manage_tournament.php?id=' . $tournamentId);
    } catch (Exception $e) {
        flash($e->getMessage(), 'error');
    }
}

$flash = flash();
?><!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <title>Criar Torneio</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
<?php include __DIR__ . '/partials/header.php'; ?>
<main class="container narrow">
    <section class="section">
        <div class="section-head"><h1>Criar Torneio</h1></div>
        <?php if ($flash): ?><div class="flash <?= h($flash['type']) ?>"><?= h($flash['message']) ?></div><?php endif; ?>
        <form method="post" enctype="multipart/form-data" class="stack card">
            <label>Nome do torneio
                <input type="text" name="title" required placeholder="Liga de Amigos 2026">
            </label>
            <div class="grid form-grid">
                <label>Esporte
                    <input type="text" name="sport" value="Futebol" required>
                </label>
                <label>Número de equipas
                    <select name="team_count" required>
                        <option value="">Seleciona</option>
                        <option value="8">8</option>
                        <option value="16">16</option>
                        <option value="24">24</option>
                        <option value="32">32</option>
                    </select>
                </label>
            </div>
            <label>Imagem/capa do torneio
                <input type="file" name="cover_image" accept=".png,.jpg,.jpeg,.webp,.gif">
            </label>
            <label>Equipas
                <textarea name="teams" rows="16" required placeholder="Uma equipa por linha"></textarea>
            </label>
            <p class="muted">Formatos automáticos: 8 → 2 grupos + meias, 16 → 4 grupos + quartos, 24 → 6 grupos + oitavos com melhores terceiros, 32 → 8 grupos + oitavos.</p>
            <button class="btn btn-primary">Criar torneio</button>
        </form>
    </section>
</main>
</body>
</html>