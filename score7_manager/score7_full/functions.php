<?php
require_once __DIR__ . '/config.php';

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function redirect_to($url) {
    header("Location: $url");
    exit;
}

function flash($message = null, $type = 'success') {
    if ($message !== null) {
        $_SESSION['flash'] = ['message' => $message, 'type' => $type];
        return;
    }
    if (!empty($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $flash;
    }
    return null;
}

function is_admin() {
    return !empty($_SESSION['admin_id']);
}

function require_admin() {
    if (!is_admin()) {
        flash('Faz login para continuar.', 'error');
        redirect_to('login.php');
    }
}

function slugify($text) {
    $text = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
    $text = preg_replace('~[^\\pL\\d]+~u', '-', $text);
    $text = trim($text, '-');
    $text = strtolower($text);
    $text = preg_replace('~[^-a-z0-9]+~', '', $text);
    return $text ?: 'torneio';
}

function unique_slug($title) {
    $conn = db();
    $base = slugify($title);
    $slug = $base;
    $i = 2;
    while (true) {
        $stmt = $conn->prepare("SELECT id FROM tournaments WHERE slug = ?");
        $stmt->bind_param('s', $slug);
        $stmt->execute();
        $exists = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$exists) return $slug;
        $slug = $base . '-' . $i;
        $i++;
    }
}

function tournament_format($teamCount) {
    $map = [
        8 => ['group_count' => 2, 'teams_per_group' => 4, 'knockout_size' => 4],
        16 => ['group_count' => 4, 'teams_per_group' => 4, 'knockout_size' => 8],
        24 => ['group_count' => 6, 'teams_per_group' => 4, 'knockout_size' => 16],
        32 => ['group_count' => 8, 'teams_per_group' => 4, 'knockout_size' => 16],
    ];
    return $map[$teamCount] ?? null;
}

function create_tournament_with_teams($title, $sport, $teamCount, $teamNames, $coverImage = null) {
    $format = tournament_format((int)$teamCount);
    if (!$format) {
        throw new Exception('Número de equipas inválido. Usa 8, 16, 24 ou 32.');
    }
    $conn = db();
    $slug = unique_slug($title);
    $publicToken = bin2hex(random_bytes(16));

    $stmt = $conn->prepare("INSERT INTO tournaments (title, slug, sport, team_count, group_count, teams_per_group, knockout_size, public_token, cover_image, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft')");
    $stmt->bind_param('sssiiiiss', $title, $slug, $sport, $teamCount, $format['group_count'], $format['teams_per_group'], $format['knockout_size'], $publicToken, $coverImage);
    $stmt->execute();
    $tournamentId = $stmt->insert_id;
    $stmt->close();

    $stmt = $conn->prepare("INSERT INTO teams (tournament_id, name) VALUES (?, ?)");
    foreach ($teamNames as $name) {
        $clean = trim($name);
        if ($clean === '') continue;
        $stmt->bind_param('is', $tournamentId, $clean);
        $stmt->execute();
    }
    $stmt->close();

    return $tournamentId;
}

function get_tournament($id) {
    $conn = db();
    $stmt = $conn->prepare("SELECT * FROM tournaments WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row;
}

function get_tournament_by_slug($slug) {
    $conn = db();
    $stmt = $conn->prepare("SELECT * FROM tournaments WHERE slug = ?");
    $stmt->bind_param('s', $slug);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row;
}

function get_teams($tournamentId) {
    $conn = db();
    $stmt = $conn->prepare("SELECT * FROM teams WHERE tournament_id = ? ORDER BY id ASC");
    $stmt->bind_param('i', $tournamentId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function get_groups($tournamentId) {
    $conn = db();
    $stmt = $conn->prepare("SELECT * FROM groups WHERE tournament_id = ? ORDER BY sort_order ASC, id ASC");
    $stmt->bind_param('i', $tournamentId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function get_group_teams($tournamentId) {
    $conn = db();
    $sql = "SELECT gt.*, g.name AS group_name, t.name AS team_name, t.logo_path
            FROM group_teams gt
            JOIN groups g ON g.id = gt.group_id
            JOIN teams t ON t.id = gt.team_id
            WHERE gt.tournament_id = ?
            ORDER BY g.sort_order ASC, gt.seed_no ASC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $tournamentId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $out = [];
    foreach ($rows as $row) {
        $out[$row['group_id']][] = $row;
    }
    return $out;
}

function generate_groups_and_matches($tournamentId) {
    $conn = db();
    $tournament = get_tournament($tournamentId);
    if (!$tournament) throw new Exception('Torneio não encontrado.');

    $existing = get_groups($tournamentId);
    if ($existing) {
        return;
    }

    $teams = get_teams($tournamentId);
    if (count($teams) != (int)$tournament['team_count']) {
        throw new Exception('O número de equipas não corresponde ao formato do torneio.');
    }

    shuffle($teams);
    $groupCount = (int)$tournament['group_count'];
    $teamsPerGroup = (int)$tournament['teams_per_group'];

    $stmtGroup = $conn->prepare("INSERT INTO groups (tournament_id, name, sort_order) VALUES (?, ?, ?)");
    $stmtGT = $conn->prepare("INSERT INTO group_teams (tournament_id, group_id, team_id, seed_no) VALUES (?, ?, ?, ?)");
    $stmtMatch = $conn->prepare("INSERT INTO matches (tournament_id, phase_type, phase_name, group_id, home_team_id, away_team_id, position_order) VALUES (?, 'groups', 'Fase de Grupos', ?, ?, ?, ?)");

    $teamMatrix = array_fill(0, $groupCount, []);
    $index = 0;
    for ($row = 0; $row < $teamsPerGroup; $row++) {
        $order = range(0, $groupCount - 1);
        if ($row % 2 === 1) $order = array_reverse($order); // snake seeding
        foreach ($order as $col) {
            $teamMatrix[$col][] = $teams[$index++];
        }
    }

    for ($i = 0; $i < $groupCount; $i++) {
        $groupName = chr(65 + $i);
        $sortOrder = $i + 1;
        $stmtGroup->bind_param('isi', $tournamentId, $groupName, $sortOrder);
        $stmtGroup->execute();
        $groupId = $stmtGroup->insert_id;

        foreach ($teamMatrix[$i] as $seed => $team) {
            $seedNo = $seed + 1;
            $teamId = $team['id'];
            $stmtGT->bind_param('iiii', $tournamentId, $groupId, $teamId, $seedNo);
            $stmtGT->execute();
        }

        $pairs = round_robin_pairs(array_column($teamMatrix[$i], 'id'));
        $orderPos = 1;
        foreach ($pairs as $pair) {
            [$home, $away] = $pair;
            $stmtMatch->bind_param('iiiii', $tournamentId, $groupId, $home, $away, $orderPos);
            $stmtMatch->execute();
            $orderPos++;
        }
    }
    $stmtGroup->close();
    $stmtGT->close();
    $stmtMatch->close();

    $conn->query("UPDATE tournaments SET status = 'groups_drawn' WHERE id = " . (int)$tournamentId);
}

function round_robin_pairs($teamIds) {
    $n = count($teamIds);
    $pairs = [];
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            $pairs[] = [$teamIds[$i], $teamIds[$j]];
        }
    }
    return $pairs;
}

function get_matches($tournamentId, $phaseType = null) {
    $conn = db();
    if ($phaseType) {
        $stmt = $conn->prepare("SELECT m.*, g.name AS group_name, th.name AS home_name, th.logo_path AS home_logo, ta.name AS away_name, ta.logo_path AS away_logo
                                FROM matches m
                                LEFT JOIN groups g ON g.id = m.group_id
                                LEFT JOIN teams th ON th.id = m.home_team_id
                                LEFT JOIN teams ta ON ta.id = m.away_team_id
                                WHERE m.tournament_id = ? AND m.phase_type = ?
                                ORDER BY m.phase_type ASC, COALESCE(g.sort_order, 999) ASC, m.position_order ASC, m.id ASC");
        $stmt->bind_param('is', $tournamentId, $phaseType);
    } else {
        $stmt = $conn->prepare("SELECT m.*, g.name AS group_name, th.name AS home_name, th.logo_path AS home_logo, ta.name AS away_name, ta.logo_path AS away_logo
                                FROM matches m
                                LEFT JOIN groups g ON g.id = m.group_id
                                LEFT JOIN teams th ON th.id = m.home_team_id
                                LEFT JOIN teams ta ON ta.id = m.away_team_id
                                WHERE m.tournament_id = ?
                                ORDER BY FIELD(m.phase_type, 'groups', 'knockout'), COALESCE(g.sort_order, 999) ASC, m.position_order ASC, m.id ASC");
        $stmt->bind_param('i', $tournamentId);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function compute_group_table($tournamentId) {
    $groups = get_group_teams($tournamentId);
    $matches = get_matches($tournamentId, 'groups');
    $table = [];

    foreach ($groups as $groupId => $groupTeams) {
        foreach ($groupTeams as $gt) {
            $table[$groupId][$gt['team_id']] = [
                'team_id' => $gt['team_id'],
                'name' => $gt['team_name'],
                'logo' => $gt['logo_path'],
                'pts' => 0, 'p' => 0, 'w' => 0, 'd' => 0, 'l' => 0, 'gf' => 0, 'ga' => 0, 'gd' => 0
            ];
        }
    }

    foreach ($matches as $m) {
        if ($m['home_score'] === null || $m['away_score'] === null || empty($m['group_id'])) continue;
        $gid = $m['group_id'];
        $homeId = $m['home_team_id'];
        $awayId = $m['away_team_id'];
        if (!isset($table[$gid][$homeId]) || !isset($table[$gid][$awayId])) continue;

        $home = &$table[$gid][$homeId];
        $away = &$table[$gid][$awayId];
        $hs = (int)$m['home_score'];
        $as = (int)$m['away_score'];

        $home['p']++; $away['p']++;
        $home['gf'] += $hs; $home['ga'] += $as;
        $away['gf'] += $as; $away['ga'] += $hs;

        if ($hs > $as) {
            $home['w']++; $home['pts'] += 3; $away['l']++;
        } elseif ($hs < $as) {
            $away['w']++; $away['pts'] += 3; $home['l']++;
        } else {
            $home['d']++; $away['d']++; $home['pts']++; $away['pts']++;
        }
        $home['gd'] = $home['gf'] - $home['ga'];
        $away['gd'] = $away['gf'] - $away['ga'];
        unset($home, $away);
    }

    foreach ($table as $gid => &$rows) {
        usort($rows, function($a, $b) {
            return [$b['pts'], $b['gd'], $b['gf'], $a['ga'], strcmp($a['name'], $b['name'])] <=> [$a['pts'], $a['gd'], $a['gf'], $b['ga'], strcmp($b['name'], $a['name'])];
        });
    }
    unset($rows);
    return $table;
}

function all_group_matches_played($tournamentId) {
    $conn = db();
    $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM matches WHERE tournament_id = ? AND phase_type = 'groups' AND (home_score IS NULL OR away_score IS NULL)");
    $stmt->bind_param('i', $tournamentId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)$row['total'] === 0;
}

function generate_knockout($tournamentId) {
    $conn = db();
    $tournament = get_tournament($tournamentId);
    if (!$tournament) throw new Exception('Torneio não encontrado.');
    if (!all_group_matches_played($tournamentId)) throw new Exception('Primeiro tens de inserir todos os resultados da fase de grupos.');

    $existsStmt = $conn->prepare("SELECT COUNT(*) AS total FROM matches WHERE tournament_id = ? AND phase_type = 'knockout'");
    $existsStmt->bind_param('i', $tournamentId);
    $existsStmt->execute();
    $existing = $existsStmt->get_result()->fetch_assoc();
    $existsStmt->close();
    if ((int)$existing['total'] > 0) return;

    $groups = get_groups($tournamentId);
    $tables = compute_group_table($tournamentId);
    $qualified = [];

    foreach ($groups as $group) {
        $gid = $group['id'];
        $rows = array_values($tables[$gid] ?? []);
        $qualified[] = ['source' => $group['name'] . '1', 'team_id' => $rows[0]['team_id'] ?? null];
        $qualified[] = ['source' => $group['name'] . '2', 'team_id' => $rows[1]['team_id'] ?? null];
    }

    if ((int)$tournament['team_count'] === 24) {
        $thirds = [];
        foreach ($groups as $group) {
            $gid = $group['id'];
            $rows = array_values($tables[$gid] ?? []);
            if (isset($rows[2])) {
                $thirds[] = ['source' => $group['name'] . '3', 'team_id' => $rows[2]['team_id'], 'pts' => $rows[2]['pts'], 'gd' => $rows[2]['gd'], 'gf' => $rows[2]['gf'], 'ga' => $rows[2]['ga'], 'name' => $rows[2]['name']];
            }
        }
        usort($thirds, function($a, $b) {
            return [$b['pts'], $b['gd'], $b['gf'], $a['ga'], strcmp($a['name'], $b['name'])] <=> [$a['pts'], $a['gd'], $a['gf'], $b['ga'], strcmp($b['name'], $a['name'])];
        });
        $qualified = array_merge($qualified, array_slice($thirds, 0, 4));
    }

    $size = count($qualified);
    $roundNameMap = [4 => 'Meias-finais', 8 => 'Quartos-de-final', 16 => 'Oitavos-de-final'];
    $firstRound = $roundNameMap[$size] ?? 'Eliminatória';
    $pairings = seed_pairings($qualified);

    $stmt = $conn->prepare("INSERT INTO matches (tournament_id, phase_type, phase_name, round_name, bracket_slot, home_team_id, away_team_id, position_order, notes) VALUES (?, 'knockout', 'Fase Eliminatória', ?, ?, ?, ?, ?, ?)");
    $slot = 1;
    foreach ($pairings as $p) {
        $home = $p[0]['team_id'] ?? null;
        $away = $p[1]['team_id'] ?? null;
        $notes = ($p[0]['source'] ?? '') . ' vs ' . ($p[1]['source'] ?? '');
        $position = $slot;
        $stmt->bind_param('isiiiis', $tournamentId, $firstRound, $slot, $home, $away, $position, $notes);
        $stmt->execute();
        $slot++;
    }
    $stmt->close();

    $conn->query("UPDATE tournaments SET status = 'knockout_ready' WHERE id = " . (int)$tournamentId);
}

function seed_pairings($qualified) {
    $size = count($qualified);
    $seedOrder = [
        4 => [1,4,2,3],
        8 => [1,8,4,5,2,7,3,6],
        16 => [1,16,8,9,4,13,5,12,2,15,7,10,3,14,6,11],
    ];
    $order = $seedOrder[$size] ?? range(1, $size);
    $seeded = [];
    foreach ($order as $position) {
        $seeded[] = $qualified[$position - 1] ?? ['source' => 'TBD', 'team_id' => null];
    }
    return array_chunk($seeded, 2);
}

function get_team($teamId) {
    $conn = db();
    $stmt = $conn->prepare("SELECT * FROM teams WHERE id = ?");
    $stmt->bind_param('i', $teamId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row;
}

function update_match_score($matchId, $homeScore, $awayScore) {
    $conn = db();
    $stmt = $conn->prepare("SELECT * FROM matches WHERE id = ?");
    $stmt->bind_param('i', $matchId);
    $stmt->execute();
    $match = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$match) throw new Exception('Jogo não encontrado.');

    $winnerId = null;
    if ($match['phase_type'] === 'knockout') {
        if ($homeScore == $awayScore) throw new Exception('Na eliminatória não pode haver empate.');
        $winnerId = $homeScore > $awayScore ? $match['home_team_id'] : $match['away_team_id'];
    }

    $playedAt = date('Y-m-d H:i:s');
    $stmt = $conn->prepare("UPDATE matches SET home_score = ?, away_score = ?, winner_team_id = ?, played_at = ? WHERE id = ?");
    $stmt->bind_param('iiisi', $homeScore, $awayScore, $winnerId, $playedAt, $matchId);
    $stmt->execute();
    $stmt->close();

    if ($match['phase_type'] === 'knockout') {
        propagate_knockout((int)$match['tournament_id']);
    }
}

function propagate_knockout($tournamentId) {
    $conn = db();
    $matches = get_matches($tournamentId, 'knockout');
    $rounds = [];
    foreach ($matches as $m) {
        $rounds[$m['round_name']][] = $m;
    }

    $orderedNames = ['Oitavos-de-final', 'Quartos-de-final', 'Meias-finais', 'Final'];
    $present = array_values(array_intersect($orderedNames, array_keys($rounds)));
    if (!$present) return;

    // Build next rounds if previous fully complete
    for ($i = 0; $i < count($present); $i++) {
        $currentName = $present[$i];
        $currentMatches = $rounds[$currentName];
        usort($currentMatches, fn($a,$b)=>$a['bracket_slot']<=>$b['bracket_slot']);

        $allDone = true;
        $winners = [];
        foreach ($currentMatches as $m) {
            if (empty($m['winner_team_id'])) { $allDone = false; break; }
            $winners[] = $m['winner_team_id'];
        }
        if (!$allDone) break;

        $currentCount = count($currentMatches) * 2;
        $nextCount = intdiv($currentCount, 2);
        if ($nextCount < 2) break;
        $nextName = [8 => 'Quartos-de-final', 4 => 'Meias-finais', 2 => 'Final'][$nextCount] ?? null;
        if (!$nextName) break;

        // Check if round already exists
        $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM matches WHERE tournament_id = ? AND phase_type = 'knockout' AND round_name = ?");
        $stmt->bind_param('is', $tournamentId, $nextName);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ((int)$existing['total'] === 0) {
            $insert = $conn->prepare("INSERT INTO matches (tournament_id, phase_type, phase_name, round_name, bracket_slot, home_team_id, away_team_id, position_order, notes) VALUES (?, 'knockout', 'Fase Eliminatória', ?, ?, ?, ?, ?, ?)");
            $pairs = array_chunk($winners, 2);
            $slot = 1;
            foreach ($pairs as $pair) {
                $home = $pair[0] ?? null;
                $away = $pair[1] ?? null;
                $notes = 'Vencedores do jogo anterior';
                $position = $slot;
                $insert->bind_param('isiiiis', $tournamentId, $nextName, $slot, $home, $away, $position, $notes);
                $insert->execute();
                $slot++;
            }
            $insert->close();
        } else {
            // Fill any empty slots if already created
            $stmt = $conn->prepare("SELECT * FROM matches WHERE tournament_id = ? AND phase_type = 'knockout' AND round_name = ? ORDER BY bracket_slot ASC");
            $stmt->bind_param('is', $tournamentId, $nextName);
            $stmt->execute();
            $nextMatches = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            $pairs = array_chunk($winners, 2);
            foreach ($nextMatches as $idx => $nm) {
                $home = $pairs[$idx][0] ?? null;
                $away = $pairs[$idx][1] ?? null;
                $up = $conn->prepare("UPDATE matches SET home_team_id = ?, away_team_id = ? WHERE id = ?");
                $up->bind_param('iii', $home, $away, $nm['id']);
                $up->execute();
                $up->close();
            }
        }
    }

    // update status champion
    $stmt = $conn->prepare("SELECT * FROM matches WHERE tournament_id = ? AND phase_type = 'knockout' AND round_name = 'Final' LIMIT 1");
    $stmt->bind_param('i', $tournamentId);
    $stmt->execute();
    $final = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($final && !empty($final['winner_team_id'])) {
        $conn->query("UPDATE tournaments SET status = 'finished' WHERE id = " . (int)$tournamentId);
    }
}

function get_champion($tournamentId) {
    $conn = db();
    $sql = "SELECT t.* FROM matches m JOIN teams t ON t.id = m.winner_team_id WHERE m.tournament_id = ? AND m.phase_type = 'knockout' AND m.round_name = 'Final' LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $tournamentId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row;
}

function get_third_place_ranking($tournamentId) {
    $groups = get_groups($tournamentId);
    $tables = compute_group_table($tournamentId);
    $thirds = [];
    foreach ($groups as $group) {
        $gid = $group['id'];
        $rows = array_values($tables[$gid] ?? []);
        if (isset($rows[2])) {
            $r = $rows[2];
            $r['group_name'] = $group['name'];
            $thirds[] = $r;
        }
    }
    usort($thirds, function($a, $b) {
        return [$b['pts'], $b['gd'], $b['gf'], $a['ga'], strcmp($a['name'], $b['name'])] <=> [$a['pts'], $a['gd'], $a['gf'], $b['ga'], strcmp($b['name'], $a['name'])];
    });
    return $thirds;
}

function upload_file($field, $folder = 'uploads') {
    if (empty($_FILES[$field]['name'])) return null;
    if (!is_dir(__DIR__ . '/' . $folder)) {
        mkdir(__DIR__ . '/' . $folder, 0777, true);
    }
    $tmp = $_FILES[$field]['tmp_name'];
    $name = basename($_FILES[$field]['name']);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $allowed = ['png', 'jpg', 'jpeg', 'webp', 'gif'];
    if (!in_array($ext, $allowed, true)) {
        throw new Exception('Formato de imagem inválido.');
    }
    $safe = uniqid() . '_' . preg_replace('/[^a-zA-Z0-9_.-]/', '_', $name);
    $target = __DIR__ . '/' . $folder . '/' . $safe;
    if (!move_uploaded_file($tmp, $target)) {
        throw new Exception('Não foi possível enviar a imagem.');
    }
    return $folder . '/' . $safe;
}

function tournaments_list() {
    $conn = db();
    $res = $conn->query("SELECT * FROM tournaments ORDER BY id DESC");
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}
?>