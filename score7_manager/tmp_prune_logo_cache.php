<?php
require __DIR__ . '/functions.php';
$rows = global_ranked_club_rows();
$allowed = [];
foreach ($rows as $row) {
    $name = trim((string)($row['team_name'] ?? ''));
    if ($name === '') continue;
    $key = normalize_team_lookup($name);
    if ($key === '') continue;
    $allowed[$key] = true;
}
$cache = load_team_logo_cache();
$filtered = [];
foreach ($cache as $k => $v) {
    $key = normalize_team_lookup((string)$k);
    if ($key !== '' && isset($allowed[$key])) {
        $filtered[$key] = (string)$v;
    }
}
ksort($filtered);
save_team_logo_cache($filtered);
echo json_encode([
  'before' => count($cache),
  'after' => count($filtered),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
