<?php
require_once 'functions.php';
require_login();

$potFilter = (string)($_GET['pot'] ?? ($_POST['pot_filter'] ?? 'all'));
$potFilter = in_array($potFilter, ['all', '1', '2', '3'], true) ? $potFilter : 'all';
$remainingCountryFilter = (string)($_GET['remaining_country'] ?? ($_POST['remaining_country_filter'] ?? 'all'));
$remainingCountryFilter = trim($remainingCountryFilter) !== '' ? trim($remainingCountryFilter) : 'all';
$remainingCountryFilterKey = $remainingCountryFilter === 'all' ? 'all' : normalize_country_value($remainingCountryFilter);
$potsAutoApplied = (string)($_GET['pots_auto'] ?? '') === '1';
$potsAutoCount = max(0, (int)($_GET['pots_count'] ?? 0));
$poolRebuilt = (string)($_GET['pool_rebuilt'] ?? '') === '1';
$poolRebuiltCount = max(0, (int)($_GET['pots_count'] ?? 0));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_pot_override'])) {
    $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    $teamName = trim((string)($_POST['team_name'] ?? ''));
    $country = trim((string)($_POST['country'] ?? ''));
    $newPot = (int)($_POST['team_pot'] ?? 0);
    save_global_pot_override($teamName, $country, $newPot);
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => true,
            'team_name' => $teamName,
            'country' => $country,
            'team_pot' => $newPot,
        ]);
        exit;
    }
    redirect_to(
        'classificacao.php?pot='
        . urlencode($potFilter)
        . '&remaining_country='
        . urlencode($remainingCountryFilterKey)
    );
}

$tournaments = get_tournaments();
$potOverrides = get_global_pot_overrides();
$potCount = 3;
$rowsBase = overall_rankings_all_tournaments();
$seenClubKeys = [];

foreach ($rowsBase as $idx => $row) {
    $clubKey = (string)($row['club_key'] ?? global_club_key((string)($row['team_name'] ?? ''), (string)($row['country'] ?? '')));
    if ($clubKey === '') {
        continue;
    }
    $rowsBase[$idx]['club_key'] = $clubKey;
    $seenClubKeys[$clubKey] = true;
}

foreach (default_team_catalog() as $club) {
    $teamName = trim((string)($club['name'] ?? ''));
    if ($teamName === '') {
        continue;
    }
    $country = trim((string)($club['country'] ?? ''));
    $clubKey = global_club_key($teamName, $country);
    if ($clubKey === '' || isset($seenClubKeys[$clubKey])) {
        continue;
    }

    $rowsBase[] = [
        'club_key' => $clubKey,
        'team_name' => $teamName,
        'country' => $country,
        'logo' => auto_team_logo($teamName),
        'p' => 0,
        'w' => 0,
        'd' => 0,
        'l' => 0,
        'gf' => 0,
        'ga' => 0,
        'gd' => 0,
        'pts' => 0,
        'tournaments_count' => 0,
        'overall_position' => 0,
    ];
    $seenClubKeys[$clubKey] = true;
}

usort($rowsBase, function (array $a, array $b): int {
    if ((int)($a['pts'] ?? 0) !== (int)($b['pts'] ?? 0)) return (int)($b['pts'] ?? 0) <=> (int)($a['pts'] ?? 0);
    if ((int)($a['gd'] ?? 0) !== (int)($b['gd'] ?? 0)) return (int)($b['gd'] ?? 0) <=> (int)($a['gd'] ?? 0);
    if ((int)($a['gf'] ?? 0) !== (int)($b['gf'] ?? 0)) return (int)($b['gf'] ?? 0) <=> (int)($a['gf'] ?? 0);
    if ((int)($a['w'] ?? 0) !== (int)($b['w'] ?? 0)) return (int)($b['w'] ?? 0) <=> (int)($a['w'] ?? 0);
    return strcmp((string)($a['team_name'] ?? ''), (string)($b['team_name'] ?? ''));
});

foreach ($rowsBase as $index => &$row) {
    $row['overall_position'] = $index + 1;
}
unset($row);

$buildSuggestedCompetitionRows = static function (array $rankedRows, int $capacity, int $maxCountry): array {
    $selected = [];
    $countryUsed = [];
    foreach ($rankedRows as $row) {
        if (count($selected) >= $capacity) {
            break;
        }
        $countryRaw = trim((string)($row['country'] ?? ''));
        $countryKey = $countryRaw !== '' ? normalize_country_value($countryRaw) : '__unknown__';
        $countryCap = competition_country_cap($countryRaw, $maxCountry);
        if ((int)($countryUsed[$countryKey] ?? 0) >= $countryCap) {
            continue;
        }
        $selected[] = $row;
        $countryUsed[$countryKey] = (int)($countryUsed[$countryKey] ?? 0) + 1;
    }
    return $selected;
};

$buildRankedRowsByKeys = static function (array $rankedRows, array $keysMap, int $capacity): array {
    if (!$keysMap) {
        return [];
    }
    $selected = [];
    foreach ($rankedRows as $row) {
        if (count($selected) >= $capacity) {
            break;
        }
        $clubKey = (string)($row['club_key'] ?? '');
        if ($clubKey === '' || !isset($keysMap[$clubKey])) {
            continue;
        }
        $selected[] = $row;
    }
    return $selected;
};

$manualCompetitionKeys = [];
foreach ($potOverrides as $clubKey => $potValue) {
    $pot = (int)$potValue;
    if ($pot >= 1 && $pot <= 3) {
        $manualCompetitionKeys[(string)$clubKey] = true;
    }
}

$suggestedCompetitionRows = $buildRankedRowsByKeys($rowsBase, $manualCompetitionKeys, 24);
if (!$suggestedCompetitionRows) {
    $suggestedCompetitionRows = $buildSuggestedCompetitionRows($rowsBase, 24, 6);
}

$suggestedPotByClubKey = [];
foreach ($suggestedCompetitionRows as $index => $row) {
    $clubKey = (string)($row['club_key'] ?? '');
    if ($clubKey === '') {
        continue;
    }
    $suggestedPotByClubKey[$clubKey] = max(1, min(3, (int)floor($index / 8) + 1));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_pots_from_global_ranking'])) {
    db()->query("DELETE FROM global_pot_overrides");

    foreach ($suggestedCompetitionRows as $index => $row) {
        $teamName = trim((string)($row['team_name'] ?? ''));
        if ($teamName === '') {
            continue;
        }
        $country = trim((string)($row['country'] ?? ''));
        $pot = (int)floor($index / 8) + 1;
        $pot = max(1, min(3, $pot));
        save_global_pot_override($teamName, $country, $pot);
    }

    redirect_to(
        'classificacao.php?pot='
        . urlencode($potFilter)
        . '&remaining_country='
        . urlencode($remainingCountryFilterKey)
        . '&pots_auto=1&pots_count='
        . count($suggestedCompetitionRows)
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['rebuild_qualified_pool'])) {
    $latestCompletedId = latest_completed_tournament_id();
    $rebuiltCount = 0;
    if ($latestCompletedId > 0) {
        $rebuild = apply_federation_rotation_to_global_pots(
            24,
            3,
            6,
            8,
            $latestCompletedId
        );
        if (!empty($rebuild['ok'])) {
            $rebuiltCount = count((array)($rebuild['competition'] ?? []));
        }
    }

    redirect_to(
        'classificacao.php?pot='
        . urlencode($potFilter)
        . '&remaining_country='
        . urlencode($remainingCountryFilterKey)
        . '&pool_rebuilt=1&pots_count='
        . $rebuiltCount
    );
}

$competitionCapacity = 24;
$relegationCount = 3;
$maxCountryInCompetition = 6;
$potCapacity = 8;
$rowsWithPot = [];
$potStats = [1 => 0, 2 => 0, 3 => 0];
$manualPotByClubKey = [];
$manualSelectedPotByClubKey = [];
foreach ($potOverrides as $clubKey => $potValue) {
    $pot = (int)$potValue;
    if ($pot >= 0 && $pot <= 3) {
        $manualPotByClubKey[(string)$clubKey] = $pot;
        if ($pot >= 1 && $pot <= 3) {
            $manualSelectedPotByClubKey[(string)$clubKey] = $pot;
        }
    }
}
$manualMode = !empty($manualSelectedPotByClubKey);

$competitionPool = [];
$nonCompetitionPool = [];

if ($manualMode) {
    // Fully manual mode: only clubs manually set to P1/P2/P3 enter competition.
    $selectedCompetitionKeys = [];
    $countrySlotsUsed = [];
    $potSlotsLeft = [1 => $potCapacity, 2 => $potCapacity, 3 => $potCapacity];

    foreach ($rowsBase as $row) {
        $clubKey = (string)($row['club_key'] ?? '');
        $wantedPot = (int)($manualSelectedPotByClubKey[$clubKey] ?? 0);
        if ($wantedPot < 1 || $wantedPot > 3) continue;
        if (count($competitionPool) >= $competitionCapacity) break;
        if (($potSlotsLeft[$wantedPot] ?? 0) <= 0) continue;

        $countryRaw = trim((string)($row['country'] ?? ''));
        $countryKey = $countryRaw !== '' ? normalize_country_value($countryRaw) : '__unknown__';
        $countryCap = competition_country_cap($countryRaw, $maxCountryInCompetition);
        if ((int)($countrySlotsUsed[$countryKey] ?? 0) >= $countryCap) continue;

        $row['team_pot'] = $wantedPot;
        $row['auto_pot'] = 0;
        $row['is_manual_pot'] = true;
        $competitionPool[] = $row;
        $selectedCompetitionKeys[$clubKey] = true;
        $potSlotsLeft[$wantedPot]--;
        $potStats[$wantedPot]++;
        $countrySlotsUsed[$countryKey] = (int)($countrySlotsUsed[$countryKey] ?? 0) + 1;
    }

    foreach ($rowsBase as $row) {
        $clubKey = (string)($row['club_key'] ?? '');
        if ($clubKey !== '' && isset($selectedCompetitionKeys[$clubKey])) continue;
        $row['team_pot'] = 0;
        $row['auto_pot'] = 0;
        $row['is_manual_pot'] = false;
        $nonCompetitionPool[] = $row;
    }
} else {
    // Automatic mode with federation coefficients:
    // bottom 3 leave, then enter 2 clubs from federation #1 and 1 from federation #2.
    $activeCandidates = array_values(array_filter(
        $rowsBase,
        fn(array $row): bool => (int)($row['tournaments_count'] ?? 0) > 0
    ));
    $inactiveCandidates = array_values(array_filter(
        $rowsBase,
        fn(array $row): bool => (int)($row['tournaments_count'] ?? 0) <= 0
    ));
    $candidates = array_merge($activeCandidates, $inactiveCandidates);

    $baselineCountrySlotsUsed = [];
    $baselineCompetitionPool = [];
    foreach ($candidates as $row) {
        $countryRaw = trim((string)($row['country'] ?? ''));
        $countryKey = $countryRaw !== '' ? normalize_country_value($countryRaw) : '__unknown__';
        $countryUsed = (int)($baselineCountrySlotsUsed[$countryKey] ?? 0);
        $countryCap = competition_country_cap($countryRaw, $maxCountryInCompetition);
        if (count($baselineCompetitionPool) < $competitionCapacity && $countryUsed < $countryCap) {
            $baselineCompetitionPool[] = $row;
            $baselineCountrySlotsUsed[$countryKey] = $countryUsed + 1;
        }
    }

    $keepersCount = max(0, $competitionCapacity - $relegationCount);
    $keepers = array_slice($baselineCompetitionPool, 0, $keepersCount);
    $relegated = array_slice($baselineCompetitionPool, -$relegationCount);

    $baselineCompetitionKeys = [];
    foreach ($baselineCompetitionPool as $row) {
        $baselineCompetitionKeys[(string)($row['club_key'] ?? '')] = true;
    }

    $entrantPool = [];
    foreach ($rowsBase as $row) {
        $clubKey = (string)($row['club_key'] ?? '');
        if ($clubKey === '' || isset($baselineCompetitionKeys[$clubKey])) continue;
        $entrantPool[] = $row;
    }

    $federationRanking = [];
    foreach ($baselineCompetitionPool as $row) {
        $country = trim((string)($row['country'] ?? ''));
        if ($country === '') continue;
        $countryKey = normalize_country_value($country);
        if (!isset($federationRanking[$countryKey])) {
            $federationRanking[$countryKey] = [
                'country_key' => $countryKey,
                'country' => $country,
                'clubs' => 0,
                'pts_total' => 0,
            ];
        }
        $federationRanking[$countryKey]['clubs']++;
        $federationRanking[$countryKey]['pts_total'] += (int)($row['pts'] ?? 0);
    }
    foreach ($federationRanking as &$fed) {
        $fed['coef'] = round(((float)$fed['pts_total']) / max(1, (int)$fed['clubs']), 2);
    }
    unset($fed);
    $federationRanking = array_values($federationRanking);
    usort($federationRanking, function (array $a, array $b): int {
        if ((float)$a['coef'] !== (float)$b['coef']) return (float)$b['coef'] <=> (float)$a['coef'];
        if ((int)$a['pts_total'] !== (int)$b['pts_total']) return (int)$b['pts_total'] <=> (int)$a['pts_total'];
        return strcmp((string)$a['country'], (string)$b['country']);
    });

    $countrySlotsUsed = [];
    foreach ($keepers as $row) {
        $country = trim((string)($row['country'] ?? ''));
        $countryKey = $country !== '' ? normalize_country_value($country) : '__unknown__';
        $countrySlotsUsed[$countryKey] = (int)($countrySlotsUsed[$countryKey] ?? 0) + 1;
    }

    $selectedEntrants = [];
    $selectedEntrantKeys = [];
    $promotionQuotaQueue = [];
    if (isset($federationRanking[0])) {
        $promotionQuotaQueue[] = $federationRanking[0]['country_key'];
        $promotionQuotaQueue[] = $federationRanking[0]['country_key'];
    }
    if (isset($federationRanking[1])) {
        $promotionQuotaQueue[] = $federationRanking[1]['country_key'];
    }

    $unresolvedQuotaSlots = 0;
    foreach ($promotionQuotaQueue as $countryTarget) {
        $pickedIndex = null;
        $pickedRelegated = null;
        foreach ($entrantPool as $idx => $candidate) {
            $candidateKey = (string)($candidate['club_key'] ?? '');
            if ($candidateKey === '' || isset($selectedEntrantKeys[$candidateKey])) continue;
            $candidateCountry = trim((string)($candidate['country'] ?? ''));
            $candidateCountryKey = $candidateCountry !== '' ? normalize_country_value($candidateCountry) : '__unknown__';
            if ($candidateCountryKey !== $countryTarget) continue;
            $candidateCountryCap = competition_country_cap($candidateCountry, $maxCountryInCompetition);
            if ((int)($countrySlotsUsed[$candidateCountryKey] ?? 0) >= $candidateCountryCap) continue;
            $pickedIndex = $idx;
            break;
        }
        if ($pickedIndex === null) {
            // If no external entrant exists for the federation quota,
            // allow one relegated club of that same federation to return.
            foreach ($relegated as $candidate) {
                $candidateKey = (string)($candidate['club_key'] ?? '');
                if ($candidateKey === '' || isset($selectedEntrantKeys[$candidateKey])) continue;
                $candidateCountry = trim((string)($candidate['country'] ?? ''));
                $candidateCountryKey = $candidateCountry !== '' ? normalize_country_value($candidateCountry) : '__unknown__';
                if ($candidateCountryKey !== $countryTarget) continue;
                $candidateCountryCap = competition_country_cap($candidateCountry, $maxCountryInCompetition);
                if ((int)($countrySlotsUsed[$candidateCountryKey] ?? 0) >= $candidateCountryCap) continue;
                $pickedRelegated = $candidate;
                break;
            }
        }
        if ($pickedIndex === null && $pickedRelegated === null) {
            $unresolvedQuotaSlots++;
            continue;
        }
        $picked = $pickedRelegated ?? $entrantPool[$pickedIndex];
        $pickedKey = (string)($picked['club_key'] ?? '');
        $pickedCountry = trim((string)($picked['country'] ?? ''));
        $pickedCountryKey = $pickedCountry !== '' ? normalize_country_value($pickedCountry) : '__unknown__';
        $selectedEntrants[] = $picked;
        $selectedEntrantKeys[$pickedKey] = true;
        $countrySlotsUsed[$pickedCountryKey] = (int)($countrySlotsUsed[$pickedCountryKey] ?? 0) + 1;
    }

    for ($slot = 0; $slot < $unresolvedQuotaSlots; $slot++) {
        $pickedIndex = null;
        foreach ($federationRanking as $fed) {
            $fedKey = (string)($fed['country_key'] ?? '');
            if ($fedKey === '') continue;
            $fedCap = competition_country_cap($fedKey, $maxCountryInCompetition);
            if ((int)($countrySlotsUsed[$fedKey] ?? 0) >= $fedCap) continue;
            foreach ($entrantPool as $idx => $candidate) {
                $candidateKey = (string)($candidate['club_key'] ?? '');
                if ($candidateKey === '' || isset($selectedEntrantKeys[$candidateKey])) continue;
                $candidateCountry = trim((string)($candidate['country'] ?? ''));
                $candidateCountryKey = $candidateCountry !== '' ? normalize_country_value($candidateCountry) : '__unknown__';
                if ($candidateCountryKey !== $fedKey) continue;
                $pickedIndex = $idx;
                break 2;
            }
        }
        if ($pickedIndex === null) break;

        $picked = $entrantPool[$pickedIndex];
        $pickedKey = (string)($picked['club_key'] ?? '');
        $pickedCountry = trim((string)($picked['country'] ?? ''));
        $pickedCountryKey = $pickedCountry !== '' ? normalize_country_value($pickedCountry) : '__unknown__';
        $selectedEntrants[] = $picked;
        $selectedEntrantKeys[$pickedKey] = true;
        $countrySlotsUsed[$pickedCountryKey] = (int)($countrySlotsUsed[$pickedCountryKey] ?? 0) + 1;
    }

    while (count($selectedEntrants) < $relegationCount) {
        $pickedIndex = null;
        foreach ($entrantPool as $idx => $candidate) {
            $candidateKey = (string)($candidate['club_key'] ?? '');
            if ($candidateKey === '' || isset($selectedEntrantKeys[$candidateKey])) continue;
            $candidateCountry = trim((string)($candidate['country'] ?? ''));
            $candidateCountryKey = $candidateCountry !== '' ? normalize_country_value($candidateCountry) : '__unknown__';
            $candidateCountryCap = competition_country_cap($candidateCountry, $maxCountryInCompetition);
            if ((int)($countrySlotsUsed[$candidateCountryKey] ?? 0) >= $candidateCountryCap) continue;
            $pickedIndex = $idx;
            break;
        }
        if ($pickedIndex === null) break;

        $picked = $entrantPool[$pickedIndex];
        $pickedKey = (string)($picked['club_key'] ?? '');
        $pickedCountry = trim((string)($picked['country'] ?? ''));
        $pickedCountryKey = $pickedCountry !== '' ? normalize_country_value($pickedCountry) : '__unknown__';
        $selectedEntrants[] = $picked;
        $selectedEntrantKeys[$pickedKey] = true;
        $countrySlotsUsed[$pickedCountryKey] = (int)($countrySlotsUsed[$pickedCountryKey] ?? 0) + 1;
    }

    if (count($selectedEntrants) < $relegationCount) {
        foreach ($relegated as $fallbackClub) {
            if (count($selectedEntrants) >= $relegationCount) break;
            $clubKey = (string)($fallbackClub['club_key'] ?? '');
            if ($clubKey === '' || isset($selectedEntrantKeys[$clubKey])) continue;
            $country = trim((string)($fallbackClub['country'] ?? ''));
            $countryKey = $country !== '' ? normalize_country_value($country) : '__unknown__';
            $countryCap = competition_country_cap($country, $maxCountryInCompetition);
            if ((int)($countrySlotsUsed[$countryKey] ?? 0) >= $countryCap) continue;
            $selectedEntrants[] = $fallbackClub;
            $selectedEntrantKeys[$clubKey] = true;
            $countrySlotsUsed[$countryKey] = (int)($countrySlotsUsed[$countryKey] ?? 0) + 1;
        }
    }

    $competitionPool = array_merge($keepers, array_slice($selectedEntrants, 0, $relegationCount));
    $competitionKeys = [];
    foreach ($competitionPool as $row) {
        $competitionKeys[(string)($row['club_key'] ?? '')] = true;
    }
    foreach ($rowsBase as $row) {
        $clubKey = (string)($row['club_key'] ?? '');
        if ($clubKey === '' || isset($competitionKeys[$clubKey])) continue;
        $nonCompetitionPool[] = $row;
    }

    $potSlotsLeft = [1 => $potCapacity, 2 => $potCapacity, 3 => $potCapacity];
    foreach ($competitionPool as &$row) {
        $assignedPot = 0;
        foreach ([1, 2, 3] as $pot) {
            if (($potSlotsLeft[$pot] ?? 0) > 0) {
                $assignedPot = $pot;
                $potSlotsLeft[$pot]--;
                $potStats[$pot]++;
                break;
            }
        }
        $row['team_pot'] = $assignedPot;
        $row['auto_pot'] = $assignedPot;
        $row['is_manual_pot'] = false;
    }
    unset($row);
}

foreach ($competitionPool as $row) {
    $rowsWithPot[] = $row;
}
foreach ($nonCompetitionPool as $row) {
    $row['team_pot'] = 0;
    $row['auto_pot'] = 0;
    $row['is_manual_pot'] = false;
    $rowsWithPot[] = $row;
}

usort($rowsWithPot, function (array $a, array $b): int {
    return (int)($a['overall_position'] ?? 0) <=> (int)($b['overall_position'] ?? 0);
});

$competitionRowsCount = count(array_filter(
    $rowsWithPot,
    fn(array $row): bool => (int)($row['team_pot'] ?? 0) > 0
));
$noCompetitionRowsCount = count($rowsWithPot) - $competitionRowsCount;
$federationCoefficients = [];
foreach ($rowsWithPot as $row) {
    if ((int)($row['team_pot'] ?? 0) <= 0) {
        continue;
    }
    $country = trim((string)($row['country'] ?? ''));
    if ($country === '') {
        continue;
    }
    $countryKey = normalize_country_value($country);
    if (!isset($federationCoefficients[$countryKey])) {
        $federationCoefficients[$countryKey] = [
            'country' => $country,
            'clubs' => 0,
            'pts_total' => 0,
            'matches_total' => 0,
        ];
    }
    $federationCoefficients[$countryKey]['clubs']++;
    $federationCoefficients[$countryKey]['pts_total'] += (int)($row['pts'] ?? 0);
    $federationCoefficients[$countryKey]['matches_total'] += (int)($row['p'] ?? 0);
}

$outsideClubsByCountry = [];
foreach ($rowsWithPot as $row) {
    if ((int)($row['team_pot'] ?? 0) > 0) {
        continue;
    }
    $country = trim((string)($row['country'] ?? ''));
    $teamName = trim((string)($row['team_name'] ?? ''));
    if ($country === '' || $teamName === '') {
        continue;
    }
    $countryKey = normalize_country_value($country);
    if (!isset($outsideClubsByCountry[$countryKey])) {
        $outsideClubsByCountry[$countryKey] = [];
    }
    $outsideClubsByCountry[$countryKey][] = $teamName;
}

foreach ($federationCoefficients as &$fed) {
    $clubs = max(1, (int)$fed['clubs']);
    $matches = max(1, (int)$fed['matches_total']);
    $countryCap = competition_country_cap((string)($fed['country'] ?? ''), $maxCountryInCompetition);
    $countryKey = normalize_country_value((string)($fed['country'] ?? ''));
    $outsideClubs = (array)($outsideClubsByCountry[$countryKey] ?? []);
    $fed['coef'] = round(((float)$fed['pts_total']) / $clubs, 2);
    $fed['ppg'] = round(((float)$fed['pts_total']) / $matches, 2);
    $fed['cap'] = $countryCap;
    $fed['slots_left'] = max(0, $countryCap - (int)$fed['clubs']);
    $fed['occupancy'] = (int)$fed['clubs'] . '/' . (int)$countryCap;
    $fed['outside_count'] = count($outsideClubs);
    $fed['outside_names'] = implode(', ', $outsideClubs);
}
unset($fed);

usort($federationCoefficients, function (array $a, array $b): int {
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

$competitionCountriesCount = count($federationCoefficients);

$historicalCountryRanking = [];
foreach ($rowsBase as $row) {
    $country = trim((string)($row['country'] ?? ''));
    if ($country === '') {
        continue;
    }
    $countryKey = normalize_country_value($country);
    if (!isset($historicalCountryRanking[$countryKey])) {
        $historicalCountryRanking[$countryKey] = [
            'country' => $country,
            'clubs' => 0,
            'p' => 0,
            'w' => 0,
            'd' => 0,
            'l' => 0,
            'gf' => 0,
            'ga' => 0,
            'gd' => 0,
            'pts_total' => 0,
            'matches_total' => 0,
        ];
    }
    $historicalCountryRanking[$countryKey]['clubs']++;
    $historicalCountryRanking[$countryKey]['p'] += (int)($row['p'] ?? 0);
    $historicalCountryRanking[$countryKey]['w'] += (int)($row['w'] ?? 0);
    $historicalCountryRanking[$countryKey]['d'] += (int)($row['d'] ?? 0);
    $historicalCountryRanking[$countryKey]['l'] += (int)($row['l'] ?? 0);
    $historicalCountryRanking[$countryKey]['gf'] += (int)($row['gf'] ?? 0);
    $historicalCountryRanking[$countryKey]['ga'] += (int)($row['ga'] ?? 0);
    $historicalCountryRanking[$countryKey]['pts_total'] += (int)($row['pts'] ?? 0);
    $historicalCountryRanking[$countryKey]['matches_total'] += (int)($row['p'] ?? 0);
}
foreach ($historicalCountryRanking as &$countryRow) {
    $clubs = max(1, (int)$countryRow['clubs']);
    $matches = max(1, (int)$countryRow['matches_total']);
    $countryRow['gd'] = (int)$countryRow['gf'] - (int)$countryRow['ga'];
    $countryRow['coef'] = round(((float)$countryRow['pts_total']) / $clubs, 2);
    $countryRow['ppg'] = round(((float)$countryRow['pts_total']) / $matches, 2);
}
unset($countryRow);
$historicalCountryRanking = array_values($historicalCountryRanking);
usort($historicalCountryRanking, function (array $a, array $b): int {
    if ((int)$a['pts_total'] !== (int)$b['pts_total']) {
        return (int)$b['pts_total'] <=> (int)$a['pts_total'];
    }
    if ((int)$a['gd'] !== (int)$b['gd']) {
        return (int)$b['gd'] <=> (int)$a['gd'];
    }
    if ((int)$a['gf'] !== (int)$b['gf']) {
        return (int)$b['gf'] <=> (int)$a['gf'];
    }
    if ((int)$a['w'] !== (int)$b['w']) {
        return (int)$b['w'] <=> (int)$a['w'];
    }
    if ((int)$a['clubs'] !== (int)$b['clubs']) {
        return (int)$b['clubs'] <=> (int)$a['clubs'];
    }
    return strcmp((string)$a['country'], (string)$b['country']);
});

$visibleRows = [];
$remainingRows = [];
$remainingTitle = '';
if ($potFilter === 'all') {
    $visibleRows = array_values(array_filter(
        $rowsWithPot,
        fn(array $row): bool => (int)($row['team_pot'] ?? 0) > 0
    ));
    $remainingRows = array_values(array_filter(
        $rowsWithPot,
        fn(array $row): bool => (int)($row['team_pot'] ?? 0) <= 0
    ));
    $remainingTitle = 'Resto dos clubes (sem pote)';
} else {
    $wantedPot = (int)$potFilter;
    $visibleRows = array_values(array_filter(
        $rowsWithPot,
        fn(array $row): bool => (int)($row['team_pot'] ?? 0) === $wantedPot
    ));
    $remainingRows = array_values(array_filter(
        $rowsWithPot,
        fn(array $row): bool => (int)($row['team_pot'] ?? 0) !== $wantedPot
    ));
    $remainingTitle = 'Resto dos clubes (outros potes)';
}

$remainingCountryOptions = [];
foreach ($remainingRows as $row) {
    $country = trim((string)($row['country'] ?? ''));
    if ($country === '') {
        continue;
    }
    $countryKey = normalize_country_value($country);
    if ($countryKey === '') {
        continue;
    }
    if (!isset($remainingCountryOptions[$countryKey])) {
        $remainingCountryOptions[$countryKey] = $country;
    }
}
natcasesort($remainingCountryOptions);

if ($remainingCountryFilterKey !== 'all' && !isset($remainingCountryOptions[$remainingCountryFilterKey])) {
    $remainingCountryFilterKey = 'all';
}

$filteredRemainingRows = $remainingRows;
if ($remainingCountryFilterKey !== 'all') {
    $filteredRemainingRows = array_values(array_filter(
        $remainingRows,
        fn(array $row): bool => normalize_country_value((string)($row['country'] ?? '')) === $remainingCountryFilterKey
    ));
}

$remainingCountryQuery = '&remaining_country=' . urlencode($remainingCountryFilterKey);

$potMismatchCount = 0;
foreach ($rowsWithPot as $row) {
    $clubKey = (string)($row['club_key'] ?? '');
    if ($clubKey === '') {
        continue;
    }
    $currentPot = (int)($row['team_pot'] ?? 0);
    $suggestedPot = (int)($suggestedPotByClubKey[$clubKey] ?? 0);
    if ($currentPot !== $suggestedPot) {
        $potMismatchCount++;
    }
}

$pageTitle = 'Classificacao geral';
include 'partials/header.php';
?>
<div class="app-shell">
  <aside class="sidebar">
    <div class="brand">
      <div class="brand-mini">S7</div>
      <div><strong>Score7 MySQL</strong><small>Admin</small></div>
    </div>
    <nav class="side-nav">
      <a href="index.php">Torneios</a>
      <a href="create_tournament.php">Criar torneio</a>
      <a class="active" href="classificacao.php">Classificacao geral</a>
    </nav>
    <div class="side-foot"><a href="logout.php">Terminar sessao</a></div>
  </aside>

  <main class="main">
    <div class="page-head">
      <div>
        <h1>Classificacao geral</h1>
        <p>Ranking unico com todos os clubes de todos os torneios, atualizado automaticamente.</p>
      </div>
    </div>

    <?php if (!$tournaments): ?>
      <section class="panel">
        <div class="empty">Ainda nao ha torneios criados. Cria primeiro um torneio.</div>
      </section>
    <?php else: ?>
      <?php if ($potsAutoApplied): ?>
      <section class="panel">
        <div class="note-box">
          Potes atualizados pela classificacao global de clubes.
          Regra aplicada: lugares 1-8 = Pote 1, 9-16 = Pote 2, 17-24 = Pote 3 (com limite por pais).
          Clubes marcados nesta atualizacao: <strong><?= $potsAutoCount ?></strong>.
        </div>
      </section>
      <?php endif; ?>
      <?php if ($poolRebuilt): ?>
      <section class="panel">
        <div class="note-box">
          Qualificados recalculados pelas regras de subidas/descidas da ultima edicao concluida.
          Clubes qualificados: <strong><?= $poolRebuiltCount ?></strong>.
        </div>
      </section>
      <?php endif; ?>

      <section class="panel">
        <div class="panel-head">
          <h2>Escolher dados por pote</h2>
          <div class="table-actions">
            <form method="post">
              <input type="hidden" name="pot_filter" value="<?= esc($potFilter) ?>">
              <input type="hidden" name="remaining_country_filter" value="<?= esc($remainingCountryFilterKey) ?>">
              <button class="btn ghost sm" name="rebuild_qualified_pool" value="1">Recalcular 24 qualificados</button>
            </form>
            <form method="post">
              <input type="hidden" name="pot_filter" value="<?= esc($potFilter) ?>">
              <input type="hidden" name="remaining_country_filter" value="<?= esc($remainingCountryFilterKey) ?>">
              <button class="btn ghost sm" name="set_pots_from_global_ranking" value="1">Atualizar potes pela classificacao</button>
            </form>
          </div>
        </div>
        <div class="chips">
          <a class="chip <?= $potFilter === 'all' ? 'active' : '' ?>" href="classificacao.php?pot=all<?= esc($remainingCountryQuery) ?>">Todos</a>
          <a class="chip <?= $potFilter === '1' ? 'active' : '' ?>" href="classificacao.php?pot=1<?= esc($remainingCountryQuery) ?>">Pote 1</a>
          <a class="chip <?= $potFilter === '2' ? 'active' : '' ?>" href="classificacao.php?pot=2<?= esc($remainingCountryQuery) ?>">Pote 2</a>
          <a class="chip <?= $potFilter === '3' ? 'active' : '' ?>" href="classificacao.php?pot=3<?= esc($remainingCountryQuery) ?>">Pote 3</a>
        </div>
        <?php if ($potMismatchCount > 0): ?>
          <div class="note-box" style="margin-top:12px;">
            Existem <strong><?= $potMismatchCount ?></strong> clubes com pote diferente do recomendado pela classificacao global atual.
            Clica em <strong>Atualizar potes pela classificacao</strong> para alinhar automaticamente.
          </div>
        <?php endif; ?>
      </section>

      <div class="grid cards4">
        <div class="stat-card"><span>Em competicao</span><strong><?= $competitionRowsCount ?></strong></div>
        <div class="stat-card"><span>Sem competicao</span><strong><?= $noCompetitionRowsCount ?></strong></div>
        <div class="stat-card"><span>Pote 1</span><strong><?= (int)$potStats[1] ?></strong></div>
        <div class="stat-card"><span>Paises (participam)</span><strong><?= $competitionCountriesCount ?></strong></div>
      </div>

      <section class="panel">
        <div class="panel-head"><h2>Paises em competicao (agora)</h2></div>
        <div class="standings-note">
          <p>Resumo atual dos clubes participantes por pais (ex: Portugal 4/4).</p>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>#</th>
                <th>Pais</th>
                <th>Clubes</th>
                <th>Limite</th>
                <th>Ocupacao</th>
                <th>Fora (mesmo pais)</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($federationCoefficients as $i => $fed): ?>
                <tr data-club-key="<?= esc((string)$clubKey) ?>">
                  <td><?= $i + 1 ?></td>
                  <td><?= esc((string)($fed['country'] ?? '-')) ?></td>
                  <td><strong><?= (int)($fed['clubs'] ?? 0) ?></strong></td>
                  <td><?= (int)($fed['cap'] ?? 0) ?></td>
                  <td><strong><?= esc((string)($fed['occupancy'] ?? '0/0')) ?></strong></td>
                  <td>
                    <?php if ((int)($fed['outside_count'] ?? 0) > 0): ?>
                      <strong><?= (int)($fed['outside_count'] ?? 0) ?></strong>
                      <small class="country-outside-list"><?= esc((string)($fed['outside_names'] ?? '')) ?></small>
                    <?php else: ?>
                      -
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$federationCoefficients): ?>
                <tr><td colspan="6">Sem clubes em competicao neste momento.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <section class="panel">
        <div class="panel-head"><h2>Classificacao por paises (desde o inicio)</h2></div>
        <div class="standings-note">
          <p>Resumo historico de todos os torneios para ter contexto por pais.</p>
          <p>Informativo apenas: nao altera vagas, potes ou regras automaticas.</p>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>#</th>
                <th>Pais</th>
                <th>Clubes</th>
                <th>Jogos</th>
                <th>V</th>
                <th>E</th>
                <th>D</th>
                <th>GM</th>
                <th>GS</th>
                <th>DG</th>
                <th>Pontos</th>
                <th>Coef.</th>
                <th>PPJ</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($historicalCountryRanking as $i => $countryRow): ?>
                <tr data-club-key="<?= esc((string)$otherClubKey) ?>">
                  <td><?= $i + 1 ?></td>
                  <td><?= esc((string)($countryRow['country'] ?? '-')) ?></td>
                  <td><strong><?= (int)($countryRow['clubs'] ?? 0) ?></strong></td>
                  <td><?= (int)($countryRow['p'] ?? 0) ?></td>
                  <td><?= (int)($countryRow['w'] ?? 0) ?></td>
                  <td><?= (int)($countryRow['d'] ?? 0) ?></td>
                  <td><?= (int)($countryRow['l'] ?? 0) ?></td>
                  <td><?= (int)($countryRow['gf'] ?? 0) ?></td>
                  <td><?= (int)($countryRow['ga'] ?? 0) ?></td>
                  <td><?= (int)($countryRow['gd'] ?? 0) ?></td>
                  <td><strong><?= (int)($countryRow['pts_total'] ?? 0) ?></strong></td>
                  <td><strong><?= number_format((float)($countryRow['coef'] ?? 0), 2, '.', '') ?></strong></td>
                  <td><?= number_format((float)($countryRow['ppg'] ?? 0), 2, '.', '') ?></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$historicalCountryRanking): ?>
                <tr><td colspan="12">Sem dados historicos por pais ainda.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <section class="panel">
        <div class="panel-head"><h2>Tabela global de clubes</h2></div>
        <div class="standings-note">
          <p><strong>Aviso:</strong> os 3 relegados ficam fora mesmo com muitos pontos globais. So os 24 qualificados atuais entram em competicao.</p>
          <p>"Atualizar potes pela classificacao" so reorganiza esses 24 (1-8 P1, 9-16 P2, 17-24 P3), sem puxar clubes de fora.</p>
          <p>Regra fixa: so 24 clubes em competicao (8 por pote).</p>
          <p>Regra de potes: maximo de 8 clubes por pote (P1, P2, P3).</p>
          <p>Regra por pais: Portugal max 4, Netherlands max 3 e restantes paises max 6.</p>
          <p>Subidas por coeficiente: federacao #1 recebe 2 vagas e federacao #2 recebe 1 vaga.</p>
          <p>Se uma federacao ja estiver no limite do pais (ex: Portugal 4/4, Netherlands 3/3), a vaga desce para a proxima federacao elegivel (#2, depois #3, etc).</p>
          <p>Se nao existir clube novo disponivel dessa federacao, pode regressar um clube eliminado da mesma federacao.</p>
          <?php if ($manualMode): ?>
            <p><strong>Modo manual ativo:</strong> so entram clubes que tu definiste em P1/P2/P3 (sem preenchimento automatico).</p>
            <p>Regras aplicadas na tua escolha: maximo 8 por pote e limite por pais (Portugal 4, Netherlands 3, restantes 6).</p>
          <?php endif; ?>
          <p>Potes atuais: P1 = <?= (int)$potStats[1] ?>, P2 = <?= (int)$potStats[2] ?>, P3 = <?= (int)$potStats[3] ?>.</p>
          <p>Clubes sem competicao ficam automaticamente sem pote.</p>
          <p>Esta classificacao junta todos os jogos de todos os torneios (<?= count($tournaments) ?> no total).</p>
          <?php if ($potFilter === 'all'): ?>
            <p>Em "Todos", a tabela de cima mostra os 24 clubes em competicao e a de baixo os restantes sem competicao.</p>
          <?php endif; ?>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>#</th>
                <th>Equipa</th>
                <th>Pais</th>
                <th>Limite pais</th>
                <th>Torneios</th>
                <th>Pote</th>
                <th>Editar</th>
                <th>P</th>
                <th>V</th>
                <th>E</th>
                <th>D</th>
                <th>GM</th>
                <th>GS</th>
                <th>DG</th>
                <th>Pts</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($visibleRows as $i => $row): ?>
                <?php
                  $teamPot = (int)($row['team_pot'] ?? 0);
                  $teamCountry = trim((string)($row['country'] ?? ''));
                  $teamCountryCap = $teamCountry !== '' ? competition_country_cap($teamCountry, $maxCountryInCompetition) : null;
                  $clubKey = (string)($row['club_key'] ?? '');
                  $requestedPot = (int)($potOverrides[$clubKey] ?? 0);
                  $editPot = ($requestedPot >= 0 && $requestedPot <= 3) ? $requestedPot : $teamPot;
                  $suggestedPot = (int)($suggestedPotByClubKey[$clubKey] ?? 0);
                  $isPotMismatch = $teamPot !== $suggestedPot;
                ?>
                <tr>
                  <td><?= (int)($row['overall_position'] ?? ($i + 1)) ?></td>
                  <td><?= render_team_identity($row['team_name'], $row['logo'] ?? null, 'sm') ?></td>
                  <td><?= esc($teamCountry !== '' ? $teamCountry : '-') ?></td>
                  <td><?= $teamCountryCap !== null ? (int)$teamCountryCap : '-' ?></td>
                  <td><?= (int)($row['tournaments_count'] ?? 0) ?></td>
                  <td>
                    <?php if ($teamPot >= 1 && $teamPot <= 3): ?>
                      <span class="pot-pill pot-<?= $teamPot ?>">Pote <?= $teamPot ?></span>
                      <?php if ($isPotMismatch): ?>
                        <small>Manual</small>
                      <?php endif; ?>
                      <?php if ($suggestedPot >= 1 && $suggestedPot <= 3 && $isPotMismatch): ?>
                        <small>Auto: P<?= $suggestedPot ?></small>
                      <?php endif; ?>
                    <?php else: ?>
                      <span class="pot-pill">-</span>
                      <?php if ($suggestedPot >= 1 && $suggestedPot <= 3): ?>
                        <small>Auto: P<?= $suggestedPot ?></small>
                      <?php endif; ?>
                    <?php endif; ?>
                  </td>
                  <td>
                    <form method="post" class="pot-edit-form">
                      <input type="hidden" name="save_pot_override" value="1">
                      <input type="hidden" name="pot_filter" value="<?= esc($potFilter) ?>">
                      <input type="hidden" name="remaining_country_filter" value="<?= esc($remainingCountryFilterKey) ?>">
                      <input type="hidden" name="team_name" value="<?= esc((string)($row['team_name'] ?? '')) ?>">
                      <input type="hidden" name="country" value="<?= esc((string)($row['country'] ?? '')) ?>">
                      <select name="team_pot" class="pot-edit-select" onchange="this.form.submit()">
                        <option value="0" <?= $editPot <= 0 ? 'selected' : '' ?>>-</option>
                        <option value="1" <?= $editPot === 1 ? 'selected' : '' ?>>P1</option>
                        <option value="2" <?= $editPot === 2 ? 'selected' : '' ?>>P2</option>
                        <option value="3" <?= $editPot === 3 ? 'selected' : '' ?>>P3</option>
                      </select>
                    </form>
                  </td>
                  <td><?= (int)$row['p'] ?></td>
                  <td><?= (int)$row['w'] ?></td>
                  <td><?= (int)$row['d'] ?></td>
                  <td><?= (int)$row['l'] ?></td>
                  <td><?= (int)$row['gf'] ?></td>
                  <td><?= (int)$row['ga'] ?></td>
                  <td><?= (int)$row['gd'] ?></td>
                  <td><strong><?= (int)$row['pts'] ?></strong></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$visibleRows): ?>
                <tr><td colspan="15">Nao existem clubes para o filtro escolhido.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <?php if ($potFilter !== 'all' || $remainingRows): ?>
      <section class="panel">
        <div class="panel-head">
          <h2><?= esc($remainingTitle) ?></h2>
          <div class="table-actions">
            <form method="get" class="country-filter-form">
              <input type="hidden" name="pot" value="<?= esc($potFilter) ?>">
              <select name="remaining_country" onchange="this.form.submit()">
                <option value="all" <?= $remainingCountryFilterKey === 'all' ? 'selected' : '' ?>>Todos os paises</option>
                <?php foreach ($remainingCountryOptions as $countryKey => $countryLabel): ?>
                  <option value="<?= esc((string)$countryKey) ?>" <?= $remainingCountryFilterKey === (string)$countryKey ? 'selected' : '' ?>>
                    <?= esc((string)$countryLabel) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </form>
          </div>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>#</th>
                <th>Equipa</th>
                <th>Pais</th>
                <th>Limite pais</th>
                <th>Pote</th>
                <th>Editar</th>
                <th>Pts</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($filteredRemainingRows as $row): ?>
                <?php
                  $otherPot = (int)($row['team_pot'] ?? 0);
                  $otherCountry = trim((string)($row['country'] ?? ''));
                  $otherCountryCap = $otherCountry !== '' ? competition_country_cap($otherCountry, $maxCountryInCompetition) : null;
                  $otherClubKey = (string)($row['club_key'] ?? '');
                  $otherRequestedPot = (int)($potOverrides[$otherClubKey] ?? 0);
                  $otherEditPot = ($otherRequestedPot >= 0 && $otherRequestedPot <= 3) ? $otherRequestedPot : $otherPot;
                  $otherSuggestedPot = (int)($suggestedPotByClubKey[$otherClubKey] ?? 0);
                ?>
                <tr>
                  <td><?= (int)($row['overall_position'] ?? 0) ?></td>
                  <td><?= render_team_identity($row['team_name'], $row['logo'] ?? null, 'sm') ?></td>
                  <td><?= esc($otherCountry !== '' ? $otherCountry : '-') ?></td>
                  <td><?= $otherCountryCap !== null ? (int)$otherCountryCap : '-' ?></td>
                  <td>
                    <?php if ($otherPot >= 1 && $otherPot <= 3): ?>
                      <span class="pot-pill pot-<?= $otherPot ?>">Pote <?= $otherPot ?></span>
                    <?php else: ?>
                      <span class="pot-pill">-</span>
                    <?php endif; ?>
                    <?php if ($otherSuggestedPot >= 1 && $otherSuggestedPot <= 3 && $otherSuggestedPot !== $otherPot): ?>
                      <small>Auto: P<?= $otherSuggestedPot ?></small>
                    <?php endif; ?>
                  </td>
                  <td>
                    <form method="post" class="pot-edit-form">
                      <input type="hidden" name="save_pot_override" value="1">
                      <input type="hidden" name="pot_filter" value="<?= esc($potFilter) ?>">
                      <input type="hidden" name="remaining_country_filter" value="<?= esc($remainingCountryFilterKey) ?>">
                      <input type="hidden" name="team_name" value="<?= esc((string)($row['team_name'] ?? '')) ?>">
                      <input type="hidden" name="country" value="<?= esc((string)($row['country'] ?? '')) ?>">
                      <select name="team_pot" class="pot-edit-select" onchange="this.form.submit()">
                        <option value="0" <?= $otherEditPot <= 0 ? 'selected' : '' ?>>-</option>
                        <option value="1" <?= $otherEditPot === 1 ? 'selected' : '' ?>>P1</option>
                        <option value="2" <?= $otherEditPot === 2 ? 'selected' : '' ?>>P2</option>
                        <option value="3" <?= $otherEditPot === 3 ? 'selected' : '' ?>>P3</option>
                      </select>
                    </form>
                  </td>
                  <td><strong><?= (int)($row['pts'] ?? 0) ?></strong></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$filteredRemainingRows): ?>
                <tr><td colspan="7">Sem clubes adicionais.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
      <?php endif; ?>
    <?php endif; ?>
  </main>
</div>
<?php include 'partials/footer.php'; ?>
