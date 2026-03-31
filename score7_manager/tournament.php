<?php
require_once 'functions.php';
require_login();

$id = (int)($_GET['id'] ?? 0);
$tab = $_GET['tab'] ?? 'overview';
$tournament = get_tournament($id);
if (!$tournament) die('Torneio nÃ£o encontrado.');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirectTab = $tab;
    $redirectExtras = '';

    if (isset($_POST['autosave_team_name'])) {
        $teamId = (int)($_POST['team_id'] ?? 0);
        $name = trim((string)($_POST['team_name'] ?? ''));

        if ($teamId <= 0 || $name === '') {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'invalid_payload']);
            exit;
        }

        $stmt = db()->prepare("SELECT logo, country FROM teams WHERE id = ? AND tournament_id = ?");
        $stmt->bind_param("ii", $teamId, $id);
        $stmt->execute();
        $teamRow = fetch_one_assoc($stmt);
        if (!$teamRow) {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'team_not_found']);
            exit;
        }

        $country = default_team_country($name) ?? ($teamRow['country'] ?? null);
        $logo = $teamRow['logo'] ?? null;
        $autoLogo = auto_team_logo($name);
        if ($autoLogo && ($logo === null || $logo === '' || is_auto_logo($logo))) {
            $logo = $autoLogo;
        }

        $stmt = db()->prepare("UPDATE teams SET name = ?, country = ?, logo = ? WHERE id = ? AND tournament_id = ?");
        $stmt->bind_param("sssii", $name, $country, $logo, $teamId, $id);
        $stmt->execute();

        $now = date('Y-m-d H:i:s');
        $stmt = db()->prepare("UPDATE tournaments SET updated_at = ? WHERE id = ?");
        $stmt->bind_param("si", $now, $id);
        $stmt->execute();

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'name' => $name, 'country' => $country, 'logo' => $logo]);
        exit;
    }

    if (isset($_POST['set_active']) && (string)($tournament['status'] ?? '') !== 'finished') {
        $stmt = db()->prepare("UPDATE tournaments SET status = 'active', updated_at = ? WHERE id = ?");
        $now = date('Y-m-d H:i:s');
        $stmt->bind_param("si", $now, $id);
        $stmt->execute();
    }

    if (isset($_POST['finish_tournament_show'])) {
        $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        if ((string)($tournament['status'] ?? '') === 'finished') {
            if ($isAjax) {
                http_response_code(409);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'error' => 'already_finished']);
                exit;
            }
            redirect_to('tournament.php?id=' . $id . '&tab=overview');
        }

        $finalPair = final_pair_names($id);
        if ($finalPair === null || empty($finalPair['winner_name']) || empty($finalPair['finalist_name'])) {
            if ($isAjax) {
                http_response_code(422);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'error' => 'final_not_played']);
                exit;
            }
            redirect_to('tournament.php?id=' . $id . '&tab=matches');
        }

        sync_tournament_champion_history($id);
        $rotation = apply_federation_rotation_to_global_pots(
            (int)($tournament['teams_count'] ?? 24),
            3,
            6,
            8,
            $id
        );

        if (empty($rotation['ok'])) {
            if ($isAjax) {
                http_response_code(422);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'error' => 'rotation_failed']);
                exit;
            }
            redirect_to('tournament.php?id=' . $id . '&tab=overview');
        }

        $now = date('Y-m-d H:i:s');
        $stmtStatus = db()->prepare("UPDATE tournaments SET status = 'finished', updated_at = ? WHERE id = ?");
        $stmtStatus->bind_param("si", $now, $id);
        $stmtStatus->execute();

        $stmtStats = db()->prepare("
            SELECT
                COUNT(*) AS total_matches,
                SUM(CASE WHEN played = 1 THEN 1 ELSE 0 END) AS played_matches,
                SUM(
                    CASE WHEN played = 1
                        THEN COALESCE(home_score, 0) + COALESCE(away_score, 0) + COALESCE(et_home_score, 0) + COALESCE(et_away_score, 0)
                        ELSE 0
                    END
                ) AS total_goals
            FROM matches
            WHERE tournament_id = ?
        ");
        $stmtStats->bind_param("i", $id);
        $stmtStats->execute();
        $statsRow = fetch_one_assoc($stmtStats) ?: [];
        $playedMatches = (int)($statsRow['played_matches'] ?? 0);
        $totalGoals = (int)($statsRow['total_goals'] ?? 0);

        $countrySeen = [];
        foreach (get_teams($id) as $teamRow) {
            $countryKey = normalize_country_value((string)($teamRow['country'] ?? ''));
            if ($countryKey !== '') {
                $countrySeen[$countryKey] = true;
            }
        }
        $countriesCount = count($countrySeen);
        $avgGoals = $playedMatches > 0 ? round(((float)$totalGoals) / $playedMatches, 2) : 0.0;

        $formatTeamPayload = function (array $row): array {
            $name = trim((string)($row['team_name'] ?? ''));
            $country = trim((string)($row['country'] ?? ''));
            $rawLogo = $row['logo'] ?? null;
            $logo = (is_string($rawLogo) && $rawLogo !== '') ? $rawLogo : (auto_team_logo($name) ?? null);
            return [
                'name' => $name,
                'country' => $country,
                'logo' => is_string($logo) ? $logo : '',
            ];
        };

        $relegatedPayload = array_map($formatTeamPayload, (array)($rotation['relegated'] ?? []));
        $promotedPayload = array_map($formatTeamPayload, (array)($rotation['entrants'] ?? []));
        $federationsPayload = array_map(
            fn(array $fed): array => [
                'country' => (string)($fed['country'] ?? ''),
                'coef' => (float)($fed['coef'] ?? 0),
                'clubs' => (int)($fed['clubs'] ?? 0),
                'pts_total' => (int)($fed['pts_total'] ?? 0),
            ],
            (array)($rotation['federations'] ?? [])
        );

        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok' => true,
                'tournament_name' => (string)($tournament['name'] ?? ''),
                'edition_number' => (int)($tournament['edition_number'] ?? 1),
                'winner_name' => (string)$finalPair['winner_name'],
                'finalist_name' => (string)$finalPair['finalist_name'],
                'status' => 'finished',
                'stats' => [
                    'matches_played' => $playedMatches,
                    'total_goals' => $totalGoals,
                    'avg_goals' => $avgGoals,
                    'countries' => $countriesCount,
                ],
                'relegated' => $relegatedPayload,
                'promoted' => $promotedPayload,
                'federations' => $federationsPayload,
            ]);
            exit;
        }

        redirect_to('tournament.php?id=' . $id . '&tab=overview');
    }

    if (isset($_POST['autosave_match_score'])) {
        $matchId = (int)($_POST['match_id'] ?? 0);
        $homeRaw = trim((string)($_POST['home_score'] ?? ''));
        $awayRaw = trim((string)($_POST['away_score'] ?? ''));
        $etHomeRaw = trim((string)($_POST['et_home_score'] ?? ''));
        $etAwayRaw = trim((string)($_POST['et_away_score'] ?? ''));
        $penHomeRaw = trim((string)($_POST['pen_home_score'] ?? ''));
        $penAwayRaw = trim((string)($_POST['pen_away_score'] ?? ''));
        $homeScore = $homeRaw !== '' ? max(0, (int)$homeRaw) : null;
        $awayScore = $awayRaw !== '' ? max(0, (int)$awayRaw) : null;
        $etHomeScore = $etHomeRaw !== '' ? max(0, (int)$etHomeRaw) : null;
        $etAwayScore = $etAwayRaw !== '' ? max(0, (int)$etAwayRaw) : null;
        $penHomeScore = $penHomeRaw !== '' ? max(0, (int)$penHomeRaw) : null;
        $penAwayScore = $penAwayRaw !== '' ? max(0, (int)$penAwayRaw) : null;

        if ($matchId <= 0) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'invalid_payload']);
            exit;
        }

        $stmt = db()->prepare("SELECT id, stage_type, group_letter FROM matches WHERE id = ? AND tournament_id = ?");
        $stmt->bind_param("ii", $matchId, $id);
        $stmt->execute();
        $matchRow = fetch_one_assoc($stmt);
        if (!$matchRow) {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'match_not_found']);
            exit;
        }

        update_match_score($matchId, $homeScore, $awayScore, $etHomeScore, $etAwayScore, $penHomeScore, $penAwayScore);

        $stmt = db()->prepare("SELECT home_score, away_score, et_home_score, et_away_score, pen_home_score, pen_away_score, played FROM matches WHERE id = ? AND tournament_id = ?");
        $stmt->bind_param("ii", $matchId, $id);
        $stmt->execute();
        $savedMatch = fetch_one_assoc($stmt);
        if (!$savedMatch) {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'match_not_found']);
            exit;
        }

        $groupTablePayload = null;
        $qualifiersPayload = 0;
        $knockoutUpdatesPayload = null;
        $groupStageCompleted = false;
        $round16DrawAvailable = false;
        $matchStage = (string)($matchRow['stage_type'] ?? '');
        $groupLetter = (string)($matchRow['group_letter'] ?? '');
        if ($matchStage === 'group' && $groupLetter !== '') {
            $groupTablePayload = array_map(
                fn(array $row): array => [
                    'team_id' => (int)($row['team_id'] ?? 0),
                    'team_name' => (string)($row['team_name'] ?? ''),
                    'p' => (int)($row['p'] ?? 0),
                    'pts' => (int)($row['pts'] ?? 0),
                ],
                calculate_group_table($id, $groupLetter)
            );
            $qualifiersPayload = (int)($tournament['qualifiers_per_group'] ?? 0);

            $stmtGroupProgress = db()->prepare("
                SELECT
                    COUNT(*) AS total_matches,
                    SUM(CASE WHEN played = 1 THEN 1 ELSE 0 END) AS played_matches
                FROM matches
                WHERE tournament_id = ? AND stage_type = 'group'
            ");
            $stmtGroupProgress->bind_param("i", $id);
            $stmtGroupProgress->execute();
            $groupProgress = fetch_one_assoc($stmtGroupProgress);
            $groupTotalMatches = (int)($groupProgress['total_matches'] ?? 0);
            $groupPlayedMatches = (int)($groupProgress['played_matches'] ?? 0);
            $groupStageCompleted = $groupTotalMatches > 0 && $groupPlayedMatches >= $groupTotalMatches;

            if ($groupStageCompleted) {
                $knockoutSizeNow = knockout_size_from_mode((string)($tournament['placement_mode'] ?? 'top16'));
                if ($knockoutSizeNow === 16) {
                    $stmtRound16 = db()->prepare("
                        SELECT COUNT(*) AS total
                        FROM matches
                        WHERE tournament_id = ? AND stage_type = 'knockout' AND round_order = 1
                    ");
                    $stmtRound16->bind_param("i", $id);
                    $stmtRound16->execute();
                    $round16Row = fetch_one_assoc($stmtRound16);
                    $round16TotalMatches = (int)($round16Row['total'] ?? 0);

                    $stmtKnockoutPlayed = db()->prepare("
                        SELECT COUNT(*) AS total
                        FROM matches
                        WHERE tournament_id = ? AND stage_type = 'knockout' AND played = 1
                    ");
                    $stmtKnockoutPlayed->bind_param("i", $id);
                    $stmtKnockoutPlayed->execute();
                    $knockoutPlayedRow = fetch_one_assoc($stmtKnockoutPlayed);
                    $knockoutPlayedMatches = (int)($knockoutPlayedRow['total'] ?? 0);

                    $round16DrawAvailable = $round16TotalMatches === 8 && $knockoutPlayedMatches === 0;
                }
            }
        } elseif ($matchStage === 'knockout') {
            $teamsById = team_map($id);
            $stmtKnockout = db()->prepare("
                SELECT id, home_team_id, away_team_id
                FROM matches
                WHERE tournament_id = ? AND stage_type = 'knockout'
                ORDER BY round_order ASC, match_order ASC
            ");
            $stmtKnockout->bind_param("i", $id);
            $stmtKnockout->execute();
            $knockoutRows = fetch_all_assoc($stmtKnockout);
            $knockoutUpdatesPayload = [];
            foreach ($knockoutRows as $knockoutRow) {
                $homeId = (int)($knockoutRow['home_team_id'] ?? 0);
                $awayId = (int)($knockoutRow['away_team_id'] ?? 0);
                $homeName = $homeId > 0 ? (string)($teamsById[$homeId]['name'] ?? 'TBD') : 'TBD';
                $awayName = $awayId > 0 ? (string)($teamsById[$awayId]['name'] ?? 'TBD') : 'TBD';
                $homeLogo = $homeId > 0 ? ($teamsById[$homeId]['logo'] ?? null) : null;
                $awayLogo = $awayId > 0 ? ($teamsById[$awayId]['logo'] ?? null) : null;
                $knockoutUpdatesPayload[] = [
                    'match_id' => (int)($knockoutRow['id'] ?? 0),
                    'home_html' => render_team_identity($homeName, is_string($homeLogo) ? $homeLogo : null, 'sm'),
                    'away_html' => render_team_identity($awayName, is_string($awayLogo) ? $awayLogo : null, 'sm'),
                ];
            }
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => true,
            'match_id' => $matchId,
            'home_score' => $savedMatch['home_score'] !== null ? (int)$savedMatch['home_score'] : null,
            'away_score' => $savedMatch['away_score'] !== null ? (int)$savedMatch['away_score'] : null,
            'et_home_score' => $savedMatch['et_home_score'] !== null ? (int)$savedMatch['et_home_score'] : null,
            'et_away_score' => $savedMatch['et_away_score'] !== null ? (int)$savedMatch['et_away_score'] : null,
            'pen_home_score' => $savedMatch['pen_home_score'] !== null ? (int)$savedMatch['pen_home_score'] : null,
            'pen_away_score' => $savedMatch['pen_away_score'] !== null ? (int)$savedMatch['pen_away_score'] : null,
            'played' => (int)($savedMatch['played'] ?? 0) === 1,
            'group_letter' => $groupLetter,
            'group_table' => $groupTablePayload,
            'qualifiers_per_group' => $qualifiersPayload,
            'knockout_updates' => $knockoutUpdatesPayload,
            'group_stage_completed' => $groupStageCompleted,
            'round16_draw_available' => $round16DrawAvailable,
        ]);
        exit;
    }

    if (isset($_POST['save_match'])) {
        $matchId = (int)($_POST['match_id'] ?? 0);
        $homeScore = $_POST['home_score'] !== '' ? (int)$_POST['home_score'] : null;
        $awayScore = $_POST['away_score'] !== '' ? (int)$_POST['away_score'] : null;
        $etHomeScore = isset($_POST['et_home_score']) && $_POST['et_home_score'] !== '' ? (int)$_POST['et_home_score'] : null;
        $etAwayScore = isset($_POST['et_away_score']) && $_POST['et_away_score'] !== '' ? (int)$_POST['et_away_score'] : null;
        $penHomeScore = isset($_POST['pen_home_score']) && $_POST['pen_home_score'] !== '' ? (int)$_POST['pen_home_score'] : null;
        $penAwayScore = isset($_POST['pen_away_score']) && $_POST['pen_away_score'] !== '' ? (int)$_POST['pen_away_score'] : null;
        update_match_score($matchId, $homeScore, $awayScore, $etHomeScore, $etAwayScore, $penHomeScore, $penAwayScore);
    }

    if (isset($_POST['save_settings'])) {
        update_tournament_settings($id, $_POST);
    }

    if (isset($_POST['draw_pots'])) {
        $assignments = regenerate_tournament_structure($id, ['draw_pots' => 1]);
        $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        if ($isAjax) {
            $teamsById = team_map($id);
            $groupsPayload = [];
            foreach ($assignments as $groupIndex => $teamIds) {
                $letter = group_letter((int)$groupIndex);
                $groupTeams = [];
                foreach ($teamIds as $teamId) {
                    $teamId = (int)$teamId;
                    $team = $teamsById[$teamId] ?? null;
                    if (!$team) continue;
                    $groupTeams[] = [
                        'id' => $teamId,
                        'name' => (string)($team['name'] ?? ''),
                        'country' => (string)($team['country'] ?? ''),
                        'logo' => (string)($team['logo'] ?? ''),
                    ];
                }

                $groupsPayload[] = [
                    'letter' => $letter,
                    'name' => 'Grupo ' . $letter,
                    'teams' => $groupTeams,
                ];
            }

            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'groups' => $groupsPayload]);
            exit;
        }

        $redirectTab = 'matches';
        $redirectExtras = '';
    }

    if (isset($_POST['draw_round16_uefa'])) {
        $stmtGroupProgress = db()->prepare("
            SELECT
                COUNT(*) AS total_matches,
                SUM(CASE WHEN played = 1 THEN 1 ELSE 0 END) AS played_matches
            FROM matches
            WHERE tournament_id = ? AND stage_type = 'group'
        ");
        $stmtGroupProgress->bind_param("i", $id);
        $stmtGroupProgress->execute();
        $groupProgress = fetch_one_assoc($stmtGroupProgress) ?: [];
        $groupTotalMatches = (int)($groupProgress['total_matches'] ?? 0);
        $groupPlayedMatches = (int)($groupProgress['played_matches'] ?? 0);
        $groupStageCompletedNow = $groupTotalMatches > 0 && $groupPlayedMatches >= $groupTotalMatches;

        $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        if (!$groupStageCompletedNow) {
            if ($isAjax) {
                http_response_code(422);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'error' => 'group_stage_not_finished']);
                exit;
            }
            $redirectTab = 'matches';
            $redirectExtras = '&draw_error=group_stage_not_finished';
            redirect_to('tournament.php?id=' . $id . '&tab=' . urlencode($redirectTab) . $redirectExtras);
        }

        $result = draw_round_of_16_uefa($id);
        if ($isAjax) {
            if (empty($result['ok'])) {
                $errorCode = (string)($result['error'] ?? 'draw_failed');
                $status = $errorCode === 'knockout_already_started' ? 409 : 422;
                http_response_code($status);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'error' => $errorCode]);
                exit;
            }

            $teamsById = team_map($id);
            $matchesPayload = [];
            foreach (($result['matches'] ?? []) as $m) {
                $homeId = (int)($m['home_team_id'] ?? 0);
                $awayId = (int)($m['away_team_id'] ?? 0);
                $homeTeam = $teamsById[$homeId] ?? null;
                $awayTeam = $teamsById[$awayId] ?? null;
                $matchesPayload[] = [
                    'match_order' => (int)($m['match_order'] ?? 0),
                    'home' => [
                        'id' => $homeId,
                        'seed' => (string)($m['seed_home'] ?? ''),
                        'name' => (string)($homeTeam['name'] ?? 'TBD'),
                        'country' => (string)($homeTeam['country'] ?? ''),
                        'logo' => (string)($homeTeam['logo'] ?? ''),
                    ],
                    'away' => [
                        'id' => $awayId,
                        'seed' => (string)($m['seed_away'] ?? ''),
                        'name' => (string)($awayTeam['name'] ?? 'TBD'),
                        'country' => (string)($awayTeam['country'] ?? ''),
                        'logo' => (string)($awayTeam['logo'] ?? ''),
                    ],
                ];
            }

            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'matches' => $matchesPayload]);
            exit;
        }

        $redirectTab = 'bracket';
        if (empty($result['ok'])) {
            $redirectExtras = '&draw_error=' . urlencode((string)($result['error'] ?? 'draw_failed'));
        } else {
            $redirectExtras = '&draw_anim=1';
        }
    }

    if (isset($_POST['load_default_teams'])) {
        apply_default_team_names($id);
    }

    if (isset($_POST['save_teams'])) {
        foreach (get_teams($id) as $team) {
            $teamId = (int)$team['id'];
            $name = trim($_POST['team_names'][$teamId] ?? $team['name']);
            $country = default_team_country($name) ?? ($team['country'] ?? null);
            $logo = $team['logo'];
            $manualLogoUrl = sanitize_logo_url((string)($_POST['team_logo_urls'][$teamId] ?? ''));
            $hasManualLogoUrl = $manualLogoUrl !== null;
            $uploadedLogo = false;

            if ($hasManualLogoUrl) {
                $logo = $manualLogoUrl;
            }

            if (!empty($_FILES['team_logos']['name'][$teamId]) && ($_FILES['team_logos']['error'][$teamId] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $tmp = $_FILES['team_logos']['tmp_name'][$teamId];
                $orig = $_FILES['team_logos']['name'][$teamId];
                $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
                if (in_array($ext, ['png','jpg','jpeg','webp','gif'], true)) {
                    $safe = uniqid('logo_', true) . '.' . $ext;
                    $dest = UPLOAD_DIR . '/' . $safe;
                    if (move_uploaded_file($tmp, $dest)) {
                        $logo = PUBLIC_UPLOADS . '/' . $safe;
                        $uploadedLogo = true;
                    }
                }
            }

            if (!$uploadedLogo && !$hasManualLogoUrl) {
                $autoLogo = auto_team_logo($name);
                if ($autoLogo && ($logo === null || $logo === '' || is_auto_logo($logo))) {
                    $logo = $autoLogo;
                }
            }

            $stmt = db()->prepare("UPDATE teams SET name = ?, country = ?, logo = ? WHERE id = ?");
            $stmt->bind_param("sssi", $name, $country, $logo, $teamId);
            $stmt->execute();
        }

        $now = date('Y-m-d H:i:s');
        $stmt = db()->prepare("UPDATE tournaments SET updated_at = ? WHERE id = ?");
        $stmt->bind_param("si", $now, $id);
        $stmt->execute();
    }

    redirect_to('tournament.php?id=' . $id . '&tab=' . urlencode($redirectTab) . $redirectExtras);
}

$tournament = get_tournament($id);
$groups = get_groups($id);
$rankings = group_rankings($id);
$overallRankings = overall_group_stage_rankings($id);
$rounds = get_knockout_rounds($id);
$teams = get_teams($id);
$teamCatalog = default_team_catalog();
$teamMap = team_map($id);
$champion = champion_name($id);
$publicLink = 'public.php?id=' . $id;
$allowedGroups = allowed_group_options((int)$tournament['teams_count']);
$winnerHistory = get_winner_history();
$fixedFormat = fixed_tournament_format();
$placementMode = (string)($tournament['placement_mode'] ?? 'top16');
$qualifiersPerGroup = (int)($tournament['qualifiers_per_group'] ?? 0);
$extraQualifierRank = (int)($tournament['extra_qualifier_rank'] ?? 0);
$extraQualifierCount = (int)($tournament['extra_qualifier_count'] ?? 0);
$knockoutSize = knockout_size_from_mode($placementMode);
$firstKnockoutRound = knockout_round_name($knockoutSize);
$groupTotalMatches = 0;
$groupPlayedMatches = 0;
foreach ($groups as $groupRow) {
    foreach (($groupRow['matches'] ?? []) as $groupMatch) {
        $groupTotalMatches++;
        if ((int)($groupMatch['played'] ?? 0) === 1) {
            $groupPlayedMatches++;
        }
    }
}
$groupStageCompleted = $groupTotalMatches > 0 && $groupPlayedMatches >= $groupTotalMatches;
$groupStageRemainingMatches = max(0, $groupTotalMatches - $groupPlayedMatches);
if (!$groupStageCompleted && $tab === 'bracket') {
    $tab = 'matches';
}
$drawAnimation = ($groupStageCompleted && $tab === 'bracket' && (string)($_GET['draw_anim'] ?? '') === '1');
$round16DrawErrorCode = (string)($_GET['draw_error'] ?? '');
$round16DrawErrorMessage = match ($round16DrawErrorCode) {
    'group_stage_not_finished' => 'Termina todos os jogos da fase de grupos para desbloquear o sorteio dos oitavos.',
    'knockout_already_started' => 'Nao podes voltar a sortear os oitavos depois da eliminatoria comecar.',
    'round16_unavailable' => 'Este torneio nao tem oitavos de final disponiveis para sorteio.',
    'invalid_qualifier_mode' => 'Formato atual nao suporta sorteio UEFA de 1.Âº vs 2.Âº.',
    'seed_pool_mismatch' => 'Nao foi possivel montar os potes de vencedores e segundos classificados.',
    default => ($round16DrawErrorCode !== '' ? 'Nao foi possivel concluir o sorteio dos oitavos.' : ''),
};
$potCount = 3;
$potSize = max(1, (int)ceil(count($teams) / $potCount));
$teamsByPot = [];
for ($potIndex = 0; $potIndex < $potCount; $potIndex++) {
    $teamsByPot[$potIndex] = array_slice($teams, $potIndex * $potSize, $potSize);
}
$nextPotByTeamId = [];
$teamsPerNextPot = max(1, (int)ceil(max(1, count($overallRankings)) / $potCount));
foreach ($overallRankings as $index => $row) {
    $teamId = (int)($row['team_id'] ?? 0);
    if ($teamId <= 0) continue;
    $position = $index + 1;
    $nextPot = (int)ceil($position / $teamsPerNextPot);
    $nextPot = max(1, min($potCount, $nextPot));
    $nextPotByTeamId[$teamId] = $nextPot;
}
$tournamentFederationCoefficients = [];
foreach ($overallRankings as $row) {
    $teamId = (int)($row['team_id'] ?? 0);
    if ($teamId <= 0) continue;

    $country = trim((string)($teamMap[$teamId]['country'] ?? ''));
    if ($country === '') {
        $country = (string)(default_team_country((string)($row['team_name'] ?? '')) ?? '');
    }
    if ($country === '') continue;

    $countryKey = normalize_country_value($country);
    if (!isset($tournamentFederationCoefficients[$countryKey])) {
        $tournamentFederationCoefficients[$countryKey] = [
            'country' => $country,
            'clubs' => 0,
            'pts_total' => 0,
            'matches_total' => 0,
            'cap' => competition_country_cap($country, 6),
        ];
    }

    $tournamentFederationCoefficients[$countryKey]['clubs']++;
    $tournamentFederationCoefficients[$countryKey]['pts_total'] += (int)($row['pts'] ?? 0);
    $tournamentFederationCoefficients[$countryKey]['matches_total'] += (int)($row['p'] ?? 0);
}
foreach ($tournamentFederationCoefficients as &$fed) {
    $clubs = max(1, (int)$fed['clubs']);
    $matches = max(1, (int)$fed['matches_total']);
    $fed['coef'] = round(((float)$fed['pts_total']) / $clubs, 2);
    $fed['ppg'] = round(((float)$fed['pts_total']) / $matches, 2);
    $fed['slots_left'] = max(0, (int)$fed['cap'] - (int)$fed['clubs']);
}
unset($fed);
$tournamentFederationCoefficients = array_values($tournamentFederationCoefficients);
usort($tournamentFederationCoefficients, function (array $a, array $b): int {
    if ((float)$a['coef'] !== (float)$b['coef']) {
        return (float)$b['coef'] <=> (float)$a['coef'];
    }
    if ((int)$a['pts_total'] !== (int)$b['pts_total']) {
        return (int)$b['pts_total'] <=> (int)$a['pts_total'];
    }
    if ((int)$a['clubs'] !== (int)$b['clubs']) {
        return (int)$b['clubs'] <=> (int)$a['clubs'];
    }
    return strcmp((string)$a['country'], (string)$b['country']);
});
$firstRoundMatches = $rounds[0]['matches'] ?? [];
$hasRoundOf16 = $knockoutSize === 16 && count($firstRoundMatches) === 8;
$relegationSlots = min(3, count($overallRankings));
$relegationStartIndex = max(0, count($overallRankings) - $relegationSlots);
$knockoutStarted = false;
foreach ($rounds as $round) {
    foreach (($round['matches'] ?? []) as $match) {
        if ((int)($match['played'] ?? 0) === 1) {
            $knockoutStarted = true;
            break 2;
        }
    }
}

$finalSummaryPair = final_pair_names($id);
$finalSummaryWinner = trim((string)($finalSummaryPair['winner_name'] ?? ''));
$finalSummaryFinalist = trim((string)($finalSummaryPair['finalist_name'] ?? ''));
if ($finalSummaryWinner === '') {
    $finalSummaryWinner = trim((string)($champion ?? ''));
}
if ($finalSummaryWinner === '') {
    $finalSummaryWinner = '-';
}
if ($finalSummaryFinalist === '') {
    $finalSummaryFinalist = '-';
}

$stmtOverviewStats = db()->prepare("
    SELECT
        COUNT(*) AS total_matches,
        SUM(CASE WHEN played = 1 THEN 1 ELSE 0 END) AS played_matches,
        SUM(
            CASE WHEN played = 1
                THEN COALESCE(home_score, 0) + COALESCE(away_score, 0) + COALESCE(et_home_score, 0) + COALESCE(et_away_score, 0)
                ELSE 0
            END
        ) AS total_goals
    FROM matches
    WHERE tournament_id = ?
");
$stmtOverviewStats->bind_param("i", $id);
$stmtOverviewStats->execute();
$overviewStatsRow = fetch_one_assoc($stmtOverviewStats) ?: [];
$overviewTotalMatches = (int)($overviewStatsRow['total_matches'] ?? 0);
$overviewPlayedMatches = (int)($overviewStatsRow['played_matches'] ?? 0);
$overviewTotalGoals = (int)($overviewStatsRow['total_goals'] ?? 0);
$overviewAvgGoals = $overviewPlayedMatches > 0 ? round(((float)$overviewTotalGoals) / $overviewPlayedMatches, 2) : 0.0;

$overviewCountriesSeen = [];
foreach ($teams as $teamRow) {
    $countryKey = normalize_country_value((string)($teamRow['country'] ?? ''));
    if ($countryKey === '') continue;
    $overviewCountriesSeen[$countryKey] = true;
}
$overviewCountriesCount = count($overviewCountriesSeen);

$pageTitle = $tournament['name'];
include 'partials/header.php';
?>
<div class="app-shell">
  <aside class="sidebar">
    <div class="brand">
      <div class="brand-mini">S7</div>
      <div><strong>Score7 MySQL</strong><small><?= esc($tournament['name']) ?></small></div>
    </div>
    <nav class="side-nav">
      <a href="index.php">Torneios</a>
      <a href="classificacao.php">Classificacao geral</a>
      <a class="<?= nav_active('overview', $tab) ?>" href="tournament.php?id=<?= $id ?>&tab=overview">Overview</a>
      <a class="<?= nav_active('matches', $tab) ?>" href="tournament.php?id=<?= $id ?>&tab=matches">Jogos</a>
      <a class="<?= nav_active('standings', $tab) ?>" href="tournament.php?id=<?= $id ?>&tab=standings">ClassificaÃ§Ã£o</a>
      <?php if ($groupStageCompleted): ?>
        <a class="<?= nav_active('bracket', $tab) ?>" href="tournament.php?id=<?= $id ?>&tab=bracket">Bracket</a>
      <?php endif; ?>
      <a class="<?= nav_active('teams', $tab) ?>" href="tournament.php?id=<?= $id ?>&tab=teams">Equipas</a>
      <a class="<?= nav_active('settings', $tab) ?>" href="tournament.php?id=<?= $id ?>&tab=settings">ConfiguraÃ§Ãµes</a>
    </nav>
    <div class="side-foot"><a target="_blank" href="<?= esc($publicLink) ?>">Ver pÃ¡gina pÃºblica</a></div>
  </aside>

  <main class="main">
    <div class="hero">
      <?php if (!empty($tournament['cover_image'])): ?>
        <img src="<?= esc($tournament['cover_image']) ?>" alt="">
      <?php endif; ?>
      <div>
        <div class="eyebrow">Torneio</div>
        <h1><?= esc($tournament['name']) ?></h1>
        <p><?= (int)$tournament['teams_count'] ?> equipas Â· <?= (int)$tournament['groups_count'] ?> grupos Â· estado <strong data-tournament-status><?= esc($tournament['status']) ?></strong></p>
      </div>
      <div class="hero-actions">
        <a class="btn ghost" target="_blank" href="<?= esc($publicLink) ?>">Link pÃºblico</a>
        <button type="button" class="btn ghost js-copy-share-link" data-share-path="<?= esc($publicLink) ?>">Copiar link pÃºblico</button>
        <?php if ((string)($tournament['status'] ?? '') !== 'finished'): ?>
          <form method="post">
            <button name="set_active" value="1" class="btn primary">Ativar torneio</button>
          </form>
          <form method="post" class="finish-tournament-form">
            <button name="finish_tournament_show" value="1" class="btn danger">Terminar torneio</button>
          </form>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($tab === 'overview'): ?>
      <div class="grid cards4">
        <div class="stat-card"><span>Equipas</span><strong><?= count($teams) ?></strong></div>
        <div class="stat-card"><span>Grupos</span><strong><?= count($groups) ?></strong></div>
        <div class="stat-card"><span>Jogos</span><strong><?= array_sum(array_map(fn($g) => count($g['matches']), $groups)) + array_sum(array_map(fn($r) => count($r['matches']), $rounds)) ?></strong></div>
        <div class="stat-card"><span>CampeÃ£o</span><strong><?= esc($champion ?? 'â€”') ?></strong></div>
      </div>

      <?php if ((string)($tournament['status'] ?? '') === 'finished'): ?>
      <section class="panel">
        <div class="panel-head"><h2>Estatisticas finais da edicao</h2></div>
        <div class="finish-stats">
          <article class="finish-stat"><span>Campeao</span><strong><?= esc($finalSummaryWinner) ?></strong></article>
          <article class="finish-stat"><span>Finalista</span><strong><?= esc($finalSummaryFinalist) ?></strong></article>
          <article class="finish-stat"><span>Jogos disputados</span><strong><?= $overviewPlayedMatches ?></strong></article>
          <article class="finish-stat"><span>Jogos totais</span><strong><?= $overviewTotalMatches ?></strong></article>
          <article class="finish-stat"><span>Golos totais</span><strong><?= $overviewTotalGoals ?></strong></article>
          <article class="finish-stat"><span>Media g/j</span><strong><?= number_format($overviewAvgGoals, 2, '.', '') ?></strong></article>
          <article class="finish-stat"><span>Paises</span><strong><?= $overviewCountriesCount ?></strong></article>
          <article class="finish-stat"><span>Encerrado em</span><strong><?= esc((string)($tournament['updated_at'] ?? '-')) ?></strong></article>
        </div>
      </section>
      <?php endif; ?>

      <div class="grid two">
        <section class="panel">
          <div class="panel-head"><h2>Resumo dos grupos</h2></div>
          <div class="chips">
            <?php foreach ($groups as $g): ?>
              <span class="chip"><?= esc($g['name']) ?> Â· <?= count($g['teams']) ?> equipas</span>
            <?php endforeach; ?>
          </div>
        </section>

        <section class="panel">
          <div class="panel-head"><h2>Resumo da eliminatÃ³ria</h2></div>
          <div class="stack-list">
            <?php foreach ($rounds as $round): ?>
              <div class="line-between"><span><?= esc($round['round_name']) ?></span><strong><?= count($round['matches']) ?> jogos</strong></div>
            <?php endforeach; ?>
          </div>
        </section>
      </div>

      <section class="panel">
        <div class="panel-head"><h2>Historico de vencedores</h2></div>
        <?php if (!$winnerHistory): ?>
          <div class="empty">Ainda nao existe historico registado.</div>
        <?php else: ?>
          <div class="history-list compact">
            <?php foreach (array_slice($winnerHistory, 0, 8) as $entry): ?>
              <article class="history-card">
                <span><?= esc($entry['tournament_label']) ?></span>
                <strong><?= esc($entry['winner_name']) ?></strong>
                <small>Finalista: <?= esc($entry['finalist_name']) ?></small>
              </article>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>

    <?php elseif ($tab === 'matches'): ?>
      <section class="panel">
        <div class="panel-head"><h2>Fase de grupos</h2></div>
        <?php if ($round16DrawErrorCode === 'group_stage_not_finished' && $round16DrawErrorMessage !== ''): ?>
          <div class="alert error" style="margin-bottom:12px;"><?= esc($round16DrawErrorMessage) ?></div>
        <?php endif; ?>
        <?php foreach ($groups as $g): ?>
          <?php $groupTablePreview = $rankings[$g['letter']] ?? []; ?>
          <div class="sub-block">
            <h3><?= esc($g['name']) ?></h3>
            <div class="group-stage-layout">
              <div class="match-list">
                <?php foreach ($g['matches'] as $m): ?>
                  <div class="match-card autosave-match" data-match-id="<?= (int)$m['id'] ?>">
                    <div class="team-row"><?= render_team_identity(team_name($teamMap, $m['home_team_id']), team_logo($teamMap, $m['home_team_id']), 'sm') ?></div>
                    <input class="score-input autosave-score" type="number" min="0" inputmode="numeric" name="home_score" value="<?= $m['home_score'] ?? '' ?>" data-side="home">
                    <span class="vs">vs</span>
                    <input class="score-input autosave-score" type="number" min="0" inputmode="numeric" name="away_score" value="<?= $m['away_score'] ?? '' ?>" data-side="away">
                    <div class="team-row"><?= render_team_identity(team_name($teamMap, $m['away_team_id']), team_logo($teamMap, $m['away_team_id']), 'sm') ?></div>
                    <small class="match-save-status" aria-live="polite">Guardado automatico</small>
                  </div>
                <?php endforeach; ?>
              </div>
              <aside class="group-mini-standings">
                <h4>Classificacao rapida</h4>
                <div class="table-wrap">
                  <table class="mini-standings-table">
                    <thead>
                      <tr>
                        <th>#</th>
                        <th>Equipa</th>
                        <th>P</th>
                        <th>Pts</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($groupTablePreview as $idx => $row): ?>
                        <?php $isMiniQualified = ($idx + 1) <= $qualifiersPerGroup; ?>
                        <tr class="<?= $isMiniQualified ? 'mini-row-qualified' : '' ?>">
                          <td><?= $idx + 1 ?></td>
                          <td><span class="mini-team-name"><?= esc((string)($row['team_name'] ?? '')) ?></span></td>
                          <td><?= (int)($row['p'] ?? 0) ?></td>
                          <td><strong><?= (int)($row['pts'] ?? 0) ?></strong></td>
                        </tr>
                      <?php endforeach; ?>
                      <?php if (!$groupTablePreview): ?>
                        <tr><td colspan="4">Sem dados.</td></tr>
                      <?php endif; ?>
                    </tbody>
                  </table>
                </div>
              </aside>
            </div>
          </div>
        <?php endforeach; ?>
      </section>

      <?php if ($groupStageCompleted): ?>
      <section class="panel">
        <div class="panel-head"><h2>EliminatÃ³ria</h2></div>
        <?php foreach ($rounds as $round): ?>
          <div class="sub-block">
            <h3><?= esc($round['round_name']) ?></h3>
            <div class="match-list">
              <?php foreach ($round['matches'] as $m): ?>
                <div class="match-card autosave-match" data-match-id="<?= (int)$m['id'] ?>">
                  <div class="team-row"><?= render_team_identity(team_name($teamMap, $m['home_team_id']), team_logo($teamMap, $m['home_team_id']), 'sm') ?></div>
                  <input class="score-input autosave-score" type="number" min="0" inputmode="numeric" name="home_score" value="<?= $m['home_score'] ?? '' ?>" data-side="home">
                  <span class="vs">vs</span>
                  <input class="score-input autosave-score" type="number" min="0" inputmode="numeric" name="away_score" value="<?= $m['away_score'] ?? '' ?>" data-side="away">
                  <div class="team-row"><?= render_team_identity(team_name($teamMap, $m['away_team_id']), team_logo($teamMap, $m['away_team_id']), 'sm') ?></div>
                  <div class="knockout-extra-line">
                    <span class="knockout-extra-title">Prol.</span>
                    <input class="score-input autosave-score sm" type="number" min="0" inputmode="numeric" name="et_home_score" value="<?= $m['et_home_score'] ?? '' ?>">
                    <span class="vs">vs</span>
                    <input class="score-input autosave-score sm" type="number" min="0" inputmode="numeric" name="et_away_score" value="<?= $m['et_away_score'] ?? '' ?>">
                    <span class="knockout-extra-title">Pen.</span>
                    <input class="score-input autosave-score sm" type="number" min="0" inputmode="numeric" name="pen_home_score" value="<?= $m['pen_home_score'] ?? '' ?>">
                    <span class="vs">vs</span>
                    <input class="score-input autosave-score sm" type="number" min="0" inputmode="numeric" name="pen_away_score" value="<?= $m['pen_away_score'] ?? '' ?>">
                  </div>
                  <small class="knockout-extra-note">Empate no tempo normal: usa Prol. Se continuar empatado, usa Pen.</small>
                  <small class="match-save-status" aria-live="polite">Guardado automatico</small>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </section>
      <?php else: ?>
      <section class="panel">
        <div class="note-box">
          A eliminatÃ³ria e o bracket sÃ³ ficam disponÃ­veis quando todos os jogos da fase de grupos terminarem.
          Faltam <strong><?= (int)$groupStageRemainingMatches ?></strong> jogos de grupos.
        </div>
      </section>
      <?php endif; ?>

    <?php elseif ($tab === 'standings'): ?>
      <section class="panel">
        <div class="panel-head"><h2>Apuramento</h2></div>
        <div class="standings-note">
          <span class="qualify-pill primary"><?= (int)$qualifiersPerGroup ?> diretos por grupo</span>
          <p>Os <?= (int)$qualifiersPerGroup ?> primeiros de cada grupo avancam para <?= esc(strtolower($firstKnockoutRound)) ?>.</p>
          <?php if ($extraQualifierCount > 0 && $extraQualifierRank > 0): ?>
            <p>Tambem contam <?= (int)$extraQualifierCount ?> melhores classificados em <?= (int)$extraQualifierRank ?>.Âº lugar.</p>
          <?php endif; ?>
        </div>
      </section>

      <section class="panel">
        <div class="panel-head"><h2>Coeficientes das federacoes (torneio atual)</h2></div>
        <div class="standings-note">
          <p>Coeficiente desta edicao: pontos totais dos clubes da federacao / numero de clubes da federacao no torneio.</p>
          <p>Estas federacoes ajudam a definir as vagas de entrada para a proxima edicao.</p>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>#</th>
                <th>Federacao</th>
                <th>Clubes</th>
                <th>Limite</th>
                <th>Livres</th>
                <th>Pontos</th>
                <th>Coef.</th>
                <th>PPJ</th>
                <th>Vagas</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($tournamentFederationCoefficients as $i => $countryRow): ?>
                <?php
                  $fedRowClass = '';
                  $fedSlotsLabel = '-';
                  if ($i === 0) {
                      $fedRowClass = 'fed-row-1';
                      $fedSlotsLabel = '2 vagas';
                  } elseif ($i === 1) {
                      $fedRowClass = 'fed-row-2';
                      $fedSlotsLabel = '1 vaga';
                  }
                ?>
                <tr class="<?= $fedRowClass ?>">
                  <td><?= $i + 1 ?></td>
                  <td><?= esc((string)($countryRow['country'] ?? '-')) ?></td>
                  <td><strong><?= (int)($countryRow['clubs'] ?? 0) ?></strong></td>
                  <td><?= (int)($countryRow['cap'] ?? 6) ?></td>
                  <td><?= (int)($countryRow['slots_left'] ?? 0) ?></td>
                  <td><?= (int)($countryRow['pts_total'] ?? 0) ?></td>
                  <td><strong><?= number_format((float)($countryRow['coef'] ?? 0), 2, '.', '') ?></strong></td>
                  <td><?= number_format((float)($countryRow['ppg'] ?? 0), 2, '.', '') ?></td>
                  <td><span class="coef-slot-pill"><?= esc($fedSlotsLabel) ?></span></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$tournamentFederationCoefficients): ?>
                <tr><td colspan="9">Ainda nao existem dados para calcular coeficientes nesta edicao.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <section class="panel">
        <div class="panel-head"><h2>Tabela geral (24 equipas)</h2></div>
        <div class="standings-note">
          <p>Classificacao global continua a contar na fase de grupos e tambem na eliminatoria. As ultimas <?= (int)$relegationSlots ?> equipas ficam marcadas para trocar no fim da edicao.</p>
          <p>Definicao de potes para proxima epoca: lugares 1-8 = Pote 1, 9-16 = Pote 2, 17-24 = Pote 3.</p>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr><th>#</th><th>Equipa</th><th>Pote prox.</th><th>Grupo</th><th>P</th><th>V</th><th>E</th><th>D</th><th>GM</th><th>GS</th><th>DG</th><th>Pts</th><th>Status</th></tr>
            </thead>
            <tbody>
              <?php foreach ($overallRankings as $i => $row): ?>
              <?php
                $isRelegated = $i >= $relegationStartIndex;
                $rowClass = $isRelegated ? 'row-drop' : 'row-safe';
                $rowTeamId = (int)($row['team_id'] ?? 0);
                $teamPot = (int)($nextPotByTeamId[$rowTeamId] ?? 0);
              ?>
              <tr class="<?= $rowClass ?>">
                <td><?= (int)($row['overall_position'] ?? ($i + 1)) ?></td>
                <td><?= render_team_identity($row['team_name'], $row['logo'] ?? null, 'sm') ?></td>
                <td>
                  <?php if ($teamPot >= 1 && $teamPot <= 3): ?>
                    <span class="pot-pill pot-<?= $teamPot ?>">Pote <?= $teamPot ?></span>
                  <?php else: ?>
                    <span class="pot-pill">-</span>
                  <?php endif; ?>
                </td>
                <td>Grupo <?= esc((string)($row['group_letter'] ?? '')) ?></td>
                <td><?= (int)$row['p'] ?></td>
                <td><?= (int)$row['w'] ?></td>
                <td><?= (int)$row['d'] ?></td>
                <td><?= (int)$row['l'] ?></td>
                <td><?= (int)$row['gf'] ?></td>
                <td><?= (int)$row['ga'] ?></td>
                <td><?= (int)$row['gd'] ?></td>
                <td><strong><?= (int)$row['pts'] ?></strong></td>
                <td>
                  <?php if ($isRelegated): ?>
                    <span class="qualify-pill warn">Troca</span>
                  <?php else: ?>
                    <span class="qualify-pill primary">Mantem</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
      <?php foreach ($groups as $g): $table = $rankings[$g['letter']] ?? []; ?>
      <section class="panel">
        <div class="panel-head"><h2><?= esc($g['name']) ?></h2></div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr><th>#</th><th>Equipa</th><th>Pote prox.</th><th>P</th><th>V</th><th>E</th><th>D</th><th>GM</th><th>GS</th><th>DG</th><th>Pts</th><th>Ap.</th></tr>
            </thead>
            <tbody>
              <?php foreach ($table as $i => $row): ?>
              <?php
                $position = $i + 1;
                $isDirect = $position <= $qualifiersPerGroup;
                $isExtraCandidate = !$isDirect && $extraQualifierCount > 0 && $extraQualifierRank > 0 && $position === $extraQualifierRank;
                $rowClass = $isDirect ? 'row-qualified' : ($isExtraCandidate ? 'row-extra' : 'row-eliminated');
                $rowTeamId = (int)($row['team_id'] ?? 0);
                $teamPot = (int)($nextPotByTeamId[$rowTeamId] ?? 0);
              ?>
              <tr class="<?= $rowClass ?>">
                <td><?= $position ?></td>
                <td><?= render_team_identity($row['team_name'], $row['logo'] ?? null, 'sm') ?></td>
                <td>
                  <?php if ($teamPot >= 1 && $teamPot <= 3): ?>
                    <span class="pot-pill pot-<?= $teamPot ?>">Pote <?= $teamPot ?></span>
                  <?php else: ?>
                    <span class="pot-pill">-</span>
                  <?php endif; ?>
                </td>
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
                    <span class="qualify-pill warn">Melhor <?= (int)$extraQualifierRank ?>.Âº</span>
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
      <section class="panel uefa-bracket-panel">
        <div class="panel-head"><h2>Bracket</h2></div>
        <div class="uefa-bracket-stages" aria-hidden="true">
          <span class="uefa-bracket-chip active">Oitavos</span>
          <span class="uefa-bracket-dot"></span>
          <span class="uefa-bracket-chip">Quartos</span>
          <span class="uefa-bracket-dot"></span>
          <span class="uefa-bracket-chip">Meias</span>
          <span class="uefa-bracket-dot"></span>
          <span class="uefa-bracket-chip">Final</span>
        </div>
        <?php if ($round16DrawErrorMessage !== ''): ?>
          <div class="alert error"><?= esc($round16DrawErrorMessage) ?></div>
        <?php endif; ?>
        <?php if ($hasRoundOf16 && !$knockoutStarted): ?>
          <div class="line-between uefa-draw-toolbar">
            <span>Sorteio dos oitavos estilo UEFA (1.Âº vs 2.Âº e evita mesmo pais)</span>
            <form method="post" class="draw-oitavos-form">
              <label class="draw-manual-toggle">
                <input type="checkbox" name="draw_round16_manual" value="1" checked>
                Modo manual (eu decido)
              </label>
              <button class="btn ghost sm" name="draw_round16_uefa" value="1">Sortear oitavos</button>
            </form>
          </div>
        <?php elseif ($hasRoundOf16): ?>
          <div class="note-box">A eliminatoria ja comecou. O sorteio dos oitavos fica bloqueado para nao perder resultados.</div>
        <?php endif; ?>
        <?php
          $round16Matches = array_values($rounds[0]['matches'] ?? []);
          $quarterMatches = array_values($rounds[1]['matches'] ?? []);
          $semiMatches = array_values($rounds[2]['matches'] ?? []);
          $finalMatches = array_values($rounds[3]['matches'] ?? []);
          $isDualBracket = count($round16Matches) === 8 && count($quarterMatches) === 4 && count($semiMatches) === 2 && count($finalMatches) === 1;
        ?>

        <?php if ($isDualBracket): ?>
          <?php
            $treeSlots = 16;
            $dualColumns = [
              ['title' => (string)($rounds[0]['round_name'] ?? 'Oitavos de final'), 'matches' => array_slice($round16Matches, 0, 4), 'span' => 1, 'side' => 'left'],
              ['title' => (string)($rounds[1]['round_name'] ?? 'Quartos de final'), 'matches' => array_slice($quarterMatches, 0, 2), 'span' => 2, 'side' => 'left'],
              ['title' => (string)($rounds[2]['round_name'] ?? 'Meias-finais'), 'matches' => array_slice($semiMatches, 0, 1), 'span' => 4, 'side' => 'left'],
              ['title' => (string)($rounds[3]['round_name'] ?? 'Final'), 'matches' => array_slice($finalMatches, 0, 1), 'span' => 8, 'side' => 'center'],
              ['title' => (string)($rounds[2]['round_name'] ?? 'Meias-finais'), 'matches' => array_slice($semiMatches, 1, 1), 'span' => 4, 'side' => 'right'],
              ['title' => (string)($rounds[1]['round_name'] ?? 'Quartos de final'), 'matches' => array_slice($quarterMatches, 2, 2), 'span' => 2, 'side' => 'right'],
              ['title' => (string)($rounds[0]['round_name'] ?? 'Oitavos de final'), 'matches' => array_slice($round16Matches, 4, 4), 'span' => 1, 'side' => 'right'],
            ];
          ?>
          <div class="bracket bracket-dual" data-draw-animation="<?= $drawAnimation ? '1' : '0' ?>" style="--tree-slots:<?= (int)$treeSlots ?>;">
            <?php foreach ($dualColumns as $colIndex => $column): ?>
              <div class="bracket-round" data-round-index="<?= (int)$colIndex ?>" data-side="<?= esc((string)$column['side']) ?>">
                <div class="round-title"><?= esc((string)$column['title']) ?></div>
                <div class="bracket-tree-matches">
                  <?php foreach (($column['matches'] ?? []) as $matchIndex => $m): ?>
                    <?php
                      $winnerId = (int)($m['winner_team_id'] ?? 0);
                      $homeId = (int)($m['home_team_id'] ?? 0);
                      $awayId = (int)($m['away_team_id'] ?? 0);
                      $treeSpan = (int)($column['span'] ?? 1);
                      $treeRowStart = (int)(((($matchIndex * 2) + 1) * $treeSpan));
                      $homeRowClass = 'bm-team';
                      $awayRowClass = 'bm-team';
                      if ($winnerId > 0) {
                          if ($winnerId === $homeId) {
                              $homeRowClass .= ' is-winner';
                              if ($awayId > 0) $awayRowClass .= ' is-loser';
                          } elseif ($winnerId === $awayId) {
                              $awayRowClass .= ' is-winner';
                              if ($homeId > 0) $homeRowClass .= ' is-loser';
                          }
                      }
                    ?>
                    <div class="bracket-match" style="--tree-row-start:<?= $treeRowStart ?>;">
                      <div class="<?= $homeRowClass ?>"><span><?= render_team_identity(team_name($teamMap, $m['home_team_id']), team_logo($teamMap, $m['home_team_id']), 'sm') ?></span> <strong><?= $m['home_score'] ?? '' ?></strong></div>
                      <div class="<?= $awayRowClass ?>"><span><?= render_team_identity(team_name($teamMap, $m['away_team_id']), team_logo($teamMap, $m['away_team_id']), 'sm') ?></span> <strong><?= $m['away_score'] ?? '' ?></strong></div>
                    </div>
                  <?php endforeach; ?>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <?php
            $totalBracketRounds = count($rounds);
            $treeSlots = max(2, (int)count($firstRoundMatches) * 2);
          ?>
          <div class="bracket" data-draw-animation="<?= $drawAnimation ? '1' : '0' ?>" style="--tree-slots:<?= (int)$treeSlots ?>;">
            <?php foreach ($rounds as $roundIndex => $round): ?>
            <?php
              $isLastRoundColumn = $roundIndex === ($totalBracketRounds - 1);
              $treeSpan = max(1, (1 << $roundIndex));
            ?>
            <div class="bracket-round" data-round-index="<?= (int)$roundIndex ?>" data-last-round="<?= $isLastRoundColumn ? '1' : '0' ?>" style="--tree-span:<?= (int)$treeSpan ?>;">
              <div class="round-title"><?= esc($round['round_name']) ?></div>
              <div class="bracket-tree-matches">
              <?php foreach ($round['matches'] as $matchIndex => $m): ?>
              <?php
                $winnerId = (int)($m['winner_team_id'] ?? 0);
                $homeId = (int)($m['home_team_id'] ?? 0);
                $awayId = (int)($m['away_team_id'] ?? 0);
                $treeRowStart = (int)(((($matchIndex * 2) + 1) * $treeSpan));
                $homeRowClass = 'bm-team';
                $awayRowClass = 'bm-team';
                if ($winnerId > 0) {
                    if ($winnerId === $homeId) {
                        $homeRowClass .= ' is-winner';
                        if ($awayId > 0) $awayRowClass .= ' is-loser';
                    } elseif ($winnerId === $awayId) {
                        $awayRowClass .= ' is-winner';
                        if ($homeId > 0) $homeRowClass .= ' is-loser';
                    }
                }
              ?>
              <div class="bracket-match" style="--tree-row-start:<?= $treeRowStart ?>;">
                <div class="<?= $homeRowClass ?>"><span><?= render_team_identity(team_name($teamMap, $m['home_team_id']), team_logo($teamMap, $m['home_team_id']), 'sm') ?></span> <strong><?= $m['home_score'] ?? '' ?></strong></div>
                <div class="<?= $awayRowClass ?>"><span><?= render_team_identity(team_name($teamMap, $m['away_team_id']), team_logo($teamMap, $m['away_team_id']), 'sm') ?></span> <strong><?= $m['away_score'] ?? '' ?></strong></div>
              </div>
              <?php endforeach; ?>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>

    <?php elseif ($tab === 'teams'): ?>
      <section class="panel">
        <div class="panel-head">
          <h2>Equipas e logos</h2>
          <form method="post">
            <button class="btn ghost sm" name="load_default_teams" value="1">Carregar base de equipas</button>
          </form>
        </div>
        <div class="note-box">
          As equipas estao organizadas por 3 potes. Agora escolhes apenas pelo select da base de dados de clubes e o pais do clube fica guardado automaticamente para regras de sorteio. O sorteio dos grupos por potes esta no separador Configuracoes e a selecao guarda automaticamente sem refresh.
        </div>
        <form method="post" enctype="multipart/form-data" class="teams-form">
          <div class="pots-grid">
            <?php foreach ($teamsByPot as $potIndex => $potTeams): ?>
            <section class="pot-card">
              <h3>Pote <?= $potIndex + 1 ?></h3>
              <div class="pot-teams">
                <?php foreach ($potTeams as $team): ?>
                <div class="team-edit">
                  <div class="team-logo">
                    <?php
                      $resolvedLogo = team_logo($teamMap, $team['id']);
                      $fallbackLogo = generated_team_badge_logo((string)$team['name']);
                      $teamInitials = team_initials((string)$team['name']);
                    ?>
                    <?php if (!empty($resolvedLogo)): ?>
                      <img
                        src="<?= esc($resolvedLogo) ?>"
                        alt="<?= esc($team['name']) ?>"
                        loading="lazy"
                        decoding="async"
                        <?= (!empty($fallbackLogo) && $fallbackLogo !== $resolvedLogo) ? 'data-logo-fallback="' . esc((string)$fallbackLogo) . '"' : '' ?>
                      >
                      <span class="team-logo-fallback"><?= esc($teamInitials) ?></span>
                    <?php else: ?>
                      <span class="team-logo-fallback is-visible"><?= esc($teamInitials) ?></span>
                    <?php endif; ?>
                  </div>
                  <div class="team-name-wrap">
                    <input
                      class="team-name-input"
                      id="team_name_<?= (int)$team['id'] ?>"
                      type="hidden"
                      name="team_names[<?= (int)$team['id'] ?>]"
                      data-team-id="<?= (int)$team['id'] ?>"
                      value="<?= esc($team['name']) ?>"
                    >
                    <select class="team-catalog-select" data-target-input="team_name_<?= (int)$team['id'] ?>">
                      <option value="">Escolher da base...</option>
                      <?php foreach ($teamCatalog as $catalogTeam): ?>
                        <option
                          value="<?= esc($catalogTeam['name']) ?>"
                          data-country="<?= esc($catalogTeam['country']) ?>"
                          <?= ($catalogTeam['name'] === $team['name'] ? 'selected' : '') ?>
                        >
                          <?= esc($catalogTeam['name']) ?> (<?= esc($catalogTeam['country']) ?>)
                        </option>
                      <?php endforeach; ?>
                    </select>
                    <input
                      type="url"
                      name="team_logo_urls[<?= (int)$team['id'] ?>]"
                      placeholder="https://site.com/logo.png"
                      value="<?= (is_string($team['logo']) && preg_match('/^https?:\/\//i', $team['logo'])) ? esc($team['logo']) : '' ?>"
                    >
                    <small class="team-save-status" aria-live="polite"></small>
                  </div>
                  <input type="file" name="team_logos[<?= (int)$team['id'] ?>]" accept=".png,.jpg,.jpeg,.webp,.gif">
                </div>
                <?php endforeach; ?>
              </div>
            </section>
            <?php endforeach; ?>
          </div>
          <div class="actions-end">
            <button class="btn primary" name="save_teams" value="1">Guardar equipas</button>
          </div>
        </form>
      </section>

    <?php elseif ($tab === 'settings'): ?>
      <section class="panel">
        <div class="panel-head"><h2>Formato fixo</h2></div>
        <div class="note-box">
          Este projeto esta bloqueado ao vosso formato: 24 equipas, 8 grupos, uma volta e eliminatoria top 16 (com oitavos de final). Mesmo que mudes os campos abaixo, ao regenerar o torneio o sistema volta sempre a este modelo.
        </div>
      </section>

      <section class="panel">
        <div class="panel-head"><h2>ConfiguraÃ§Ãµes do torneio</h2></div>
        <div class="line-between">
          <span>Sorteio dos grupos por potes (3 potes e evita mesmo pais por grupo)</span>
          <form method="post" class="draw-pots-form">
            <label class="draw-manual-toggle">
              <input type="checkbox" name="draw_manual" value="1" checked>
              Modo manual (eu decido)
            </label>
            <button class="btn ghost sm" name="draw_pots" value="1">Sortear grupos por potes</button>
          </form>
        </div>
        <form method="post" class="wizard">
          <div class="grid two">
            <label>NÃºmero de grupos
              <select name="groups_count" id="groups_count">
                <?php foreach ($allowedGroups as $g): ?>
                  <option value="<?= $g ?>" <?= ((int)$tournament['groups_count'] === $g ? 'selected' : '') ?>><?= $g ?></option>
                <?php endforeach; ?>
              </select>
            </label>

            <label>NÃºmero de voltas fase de grupos
              <select name="group_rounds">
                <option value="1" <?= ((int)($tournament['group_rounds'] ?? 1) === 1 ? 'selected' : '') ?>>1</option>
                <option value="2" <?= ((int)($tournament['group_rounds'] ?? 1) === 2 ? 'selected' : '') ?>>2</option>
              </select>
            </label>

            <label>Pontos por vitÃ³ria
              <input type="number" name="points_win" min="0" value="<?= (int)($tournament['points_win'] ?? 3) ?>">
            </label>

            <label>Pontos por empate
              <input type="number" name="points_draw" min="0" value="<?= (int)($tournament['points_draw'] ?? 1) ?>">
            </label>

            <label>Pontos por derrota
              <input type="number" name="points_loss" min="0" value="<?= (int)($tournament['points_loss'] ?? 0) ?>">
            </label>

            <label>Primeira rodada eliminatÃ³ria
              <select name="knockout_seeding">
                <option value="seeded" <?= (($tournament['knockout_seeding'] ?? 'seeded') === 'seeded' ? 'selected' : '') ?>>CabeÃ§as de chave</option>
                <option value="random" <?= (($tournament['knockout_seeding'] ?? '') === 'random' ? 'selected' : '') ?>>AleatÃ³rio</option>
              </select>
            </label>

            <label>NÃºmero de voltas eliminatÃ³ria
              <select name="knockout_legs">
                <option value="1" <?= ((int)($tournament['knockout_legs'] ?? 1) === 1 ? 'selected' : '') ?>>1</option>
                <option value="2" <?= ((int)($tournament['knockout_legs'] ?? 1) === 2 ? 'selected' : '') ?>>2</option>
              </select>
            </label>

            <label>ColocaÃ§Ãµes
              <select name="placement_mode" id="placement_mode">
                <option value="top2" <?= (($tournament['placement_mode'] ?? 'top16') === 'top2' ? 'selected' : '') ?>>Apenas final para 1Âº/2Âº lugar</option>
                <option value="top4" <?= (($tournament['placement_mode'] ?? 'top16') === 'top4' ? 'selected' : '') ?>>Top 4</option>
                <option value="top8" <?= (($tournament['placement_mode'] ?? 'top16') === 'top8' ? 'selected' : '') ?>>Top 8</option>
                <option value="top16" <?= (($tournament['placement_mode'] ?? 'top16') === 'top16' ? 'selected' : '') ?>>Top 16</option>
              </select>
            </label>
          </div>

          <div class="actions-end">
            <button class="btn primary" name="save_settings" value="1">Guardar e regenerar torneio</button>
          </div>
        </form>

        <div class="note-box">
          Ao guardar estas configuraÃ§Ãµes, o sistema refaz automaticamente os grupos, apaga e recria os jogos da fase de grupos
          e volta a gerar a eliminatÃ³ria com base nas novas opÃ§Ãµes.
        </div>
      </section>
    <?php endif; ?>
  </main>
</div>
<?php include 'partials/footer.php'; ?>

