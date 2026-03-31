<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

function esc(string $v): string {
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function redirect_to(string $url): void {
    header("Location: $url");
    exit;
}

function is_logged_in(): bool {
    return !empty($_SESSION['user']);
}

function require_login(): void {
    if (!is_logged_in()) redirect_to('login.php');
}

function ensure_schema_upgrades(): void {
    $conn = db();
    $conn->query("
        CREATE TABLE IF NOT EXISTS winner_history (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tournament_label VARCHAR(255) NOT NULL,
            winner_name VARCHAR(255) NOT NULL,
            finalist_name VARCHAR(255) NOT NULL,
            source_tournament_id INT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uniq_source_tournament (source_tournament_id),
            CONSTRAINT fk_winner_history_tournament
              FOREIGN KEY (source_tournament_id) REFERENCES tournaments(id) ON DELETE SET NULL
        )
    ");
    $conn->query("
        CREATE TABLE IF NOT EXISTS global_pot_overrides (
            id INT AUTO_INCREMENT PRIMARY KEY,
            club_key VARCHAR(255) NOT NULL UNIQUE,
            team_name VARCHAR(255) NOT NULL,
            country VARCHAR(120) NULL,
            pot TINYINT NOT NULL,
            updated_at DATETIME NOT NULL
        )
    ");

    $cols = [];
    $res = $conn->query("SHOW COLUMNS FROM tournaments");
    if ($res) {
        while ($row = $res->fetch_assoc()) $cols[] = $row['Field'];
    }
    $winnerCols = [];
    $winnerRes = $conn->query("SHOW COLUMNS FROM winner_history");
    if ($winnerRes) {
        while ($row = $winnerRes->fetch_assoc()) $winnerCols[] = $row['Field'];
    }
    $teamCols = [];
    $teamRes = $conn->query("SHOW COLUMNS FROM teams");
    if ($teamRes) {
        while ($row = $teamRes->fetch_assoc()) $teamCols[] = $row['Field'];
    }
    $matchCols = [];
    $matchRes = $conn->query("SHOW COLUMNS FROM matches");
    if ($matchRes) {
        while ($row = $matchRes->fetch_assoc()) $matchCols[] = $row['Field'];
    }

    $alter = [];
    if (!in_array('group_rounds', $cols, true)) $alter[] = "ADD COLUMN group_rounds INT NOT NULL DEFAULT 1";
    if (!in_array('points_win', $cols, true)) $alter[] = "ADD COLUMN points_win INT NOT NULL DEFAULT 3";
    if (!in_array('points_draw', $cols, true)) $alter[] = "ADD COLUMN points_draw INT NOT NULL DEFAULT 1";
    if (!in_array('points_loss', $cols, true)) $alter[] = "ADD COLUMN points_loss INT NOT NULL DEFAULT 0";
    if (!in_array('knockout_seeding', $cols, true)) $alter[] = "ADD COLUMN knockout_seeding VARCHAR(30) NOT NULL DEFAULT 'seeded'";
    if (!in_array('knockout_legs', $cols, true)) $alter[] = "ADD COLUMN knockout_legs INT NOT NULL DEFAULT 1";
    if (!in_array('placement_mode', $cols, true)) $alter[] = "ADD COLUMN placement_mode VARCHAR(30) NOT NULL DEFAULT 'top16'";
    if (!in_array('extra_qualifier_rank', $cols, true)) $alter[] = "ADD COLUMN extra_qualifier_rank INT NOT NULL DEFAULT 0";
    if (!in_array('extra_qualifier_count', $cols, true)) $alter[] = "ADD COLUMN extra_qualifier_count INT NOT NULL DEFAULT 0";
    if (!in_array('edition_number', $cols, true)) $alter[] = "ADD COLUMN edition_number INT NOT NULL DEFAULT 1";
    if (!in_array('finalist_name', $winnerCols, true)) $conn->query("ALTER TABLE winner_history ADD COLUMN finalist_name VARCHAR(255) NOT NULL DEFAULT '' AFTER winner_name");
    if (!in_array('edition_number', $winnerCols, true)) $conn->query("ALTER TABLE winner_history ADD COLUMN edition_number INT NOT NULL DEFAULT 1 AFTER tournament_label");
    if (in_array('notes', $winnerCols, true)) $conn->query("ALTER TABLE winner_history DROP COLUMN notes");
    if (!in_array('country', $teamCols, true)) $conn->query("ALTER TABLE teams ADD COLUMN country VARCHAR(120) NULL AFTER name");
    if (!in_array('et_home_score', $matchCols, true)) $conn->query("ALTER TABLE matches ADD COLUMN et_home_score INT NULL AFTER away_score");
    if (!in_array('et_away_score', $matchCols, true)) $conn->query("ALTER TABLE matches ADD COLUMN et_away_score INT NULL AFTER et_home_score");
    if (!in_array('pen_home_score', $matchCols, true)) $conn->query("ALTER TABLE matches ADD COLUMN pen_home_score INT NULL AFTER et_away_score");
    if (!in_array('pen_away_score', $matchCols, true)) $conn->query("ALTER TABLE matches ADD COLUMN pen_away_score INT NULL AFTER pen_home_score");
    if ($alter) {
        $conn->query("ALTER TABLE tournaments " . implode(', ', $alter));
    }
}

function slugify(string $text): string {
    $text = strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9]+/i', '-', $text) ?? '';
    $text = trim($text, '-');
    return $text ?: 'torneio';
}

function upload_image(string $field): ?string {
    if (empty($_FILES[$field]['name']) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return null;
    $tmp = $_FILES[$field]['tmp_name'];
    $name = basename($_FILES[$field]['name']);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, ['png','jpg','jpeg','webp','gif'], true)) return null;
    $safe = uniqid($field . '_', true) . '.' . $ext;
    $dest = UPLOAD_DIR . '/' . $safe;
    if (move_uploaded_file($tmp, $dest)) return PUBLIC_UPLOADS . '/' . $safe;
    return null;
}

function sanitize_logo_url(string $url): ?string {
    $url = trim($url);
    if ($url === '') {
        return null;
    }

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return null;
    }

    $parts = parse_url($url);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return null;
    }

    $path = strtolower((string)($parts['path'] ?? ''));
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if ($ext !== '' && !in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif', 'svg'], true)) {
        return null;
    }

    return $url;
}

function team_logo_cache_file(): string {
    return UPLOAD_DIR . '/team-logo-cache.json';
}

function load_team_logo_cache(): array {
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }

    $path = team_logo_cache_file();
    if (!is_file($path)) {
        $cache = [];
        return $cache;
    }

    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        $cache = [];
        return $cache;
    }

    $decoded = json_decode($raw, true);
    $cache = is_array($decoded) ? $decoded : [];
    return $cache;
}

function save_team_logo_cache(array $cache): void {
    $dir = dirname(team_logo_cache_file());
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    @file_put_contents(
        team_logo_cache_file(),
        json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
    );
}

function remote_team_logo_lookup(string $name): ?string {
    $lookup = normalize_team_lookup($name);
    if ($lookup === '' || $lookup === 'tbd') {
        return null;
    }

    $cache = load_team_logo_cache();
    if (array_key_exists($lookup, $cache)) {
        $cached = (string)$cache[$lookup];
        return $cached !== '' ? $cached : null;
    }

    $apiUrl = 'https://www.thesportsdb.com/api/v1/json/3/searchteams.php?t=' . rawurlencode($name);
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 2.8,
            'header' => "User-Agent: Score7-Manager/1.0\r\nAccept: application/json\r\n",
        ],
    ]);

    $json = @file_get_contents($apiUrl, false, $context);
    $logoUrl = null;
    if ($json !== false && $json !== '') {
        $payload = json_decode($json, true);
        $teams = $payload['teams'] ?? null;
        if (is_array($teams)) {
            foreach ($teams as $team) {
                if (!is_array($team)) continue;
                $candidate = sanitize_logo_url((string)($team['strBadge'] ?? ''));
                if ($candidate === null) continue;

                $resultName = normalize_team_lookup((string)($team['strTeam'] ?? ''));
                $resultAlt = normalize_team_lookup((string)($team['strAlternate'] ?? ''));
                if ($resultName !== '' && $resultName !== $lookup && $resultAlt !== $lookup) {
                    continue;
                }

                $logoUrl = $candidate;
                break;
            }

            // Relaxed fallback: if exact name did not match, use first valid badge.
            if ($logoUrl === null) {
                foreach ($teams as $team) {
                    if (!is_array($team)) continue;
                    $candidate = sanitize_logo_url((string)($team['strBadge'] ?? ''));
                    if ($candidate !== null) {
                        $logoUrl = $candidate;
                        break;
                    }
                }
            }
        }
    }

    $cache[$lookup] = $logoUrl ?? '';
    save_team_logo_cache($cache);
    return $logoUrl;
}

function normalize_team_lookup(string $name): string {
    $name = strtolower(trim($name));
    $name = str_replace(['.', ',', '-', '_', "'", '"'], ' ', $name);
    $name = preg_replace('/\s+/', ' ', $name) ?? '';
    return trim($name);
}

function normalize_country_value(?string $country): string {
    $country = strtolower(trim((string)$country));
    $country = preg_replace('/\s+/', ' ', $country) ?? '';
    return trim($country);
}

function competition_country_cap(?string $country, int $defaultCap = 6): int {
    $countryKey = normalize_country_value($country);
    if ($countryKey === '') {
        return $defaultCap;
    }

    static $specialCaps = [
        'portugal' => 4,
        'netherlands' => 3,
        'holland' => 3,
        'paises baixos' => 3,
        'países baixos' => 3,
    ];

    return (int)($specialCaps[$countryKey] ?? $defaultCap);
}

function global_club_key(string $teamName, ?string $country = null): string {
    $nameNorm = normalize_team_lookup($teamName);
    $countryNorm = normalize_country_value($country);
    if ($nameNorm === '') {
        return '';
    }
    return $nameNorm . '|' . $countryNorm;
}

function generated_team_badge_slug(string $name): string {
    $lookup = normalize_team_lookup($name);
    if ($lookup === '') {
        $lookup = 'team';
    }
    $slug = preg_replace('/[^a-z0-9]+/', '-', $lookup) ?? 'team';
    $slug = trim($slug, '-');
    if ($slug === '') {
        $slug = 'team';
    }
    $hash = substr(md5($lookup), 0, 8);
    return $slug . '-' . $hash;
}

function generated_team_badge_palette(string $seed): array {
    $palettes = [
        ['#0f172a', '#1d4ed8', '#dbeafe'],
        ['#1f2937', '#2563eb', '#bfdbfe'],
        ['#14532d', '#16a34a', '#dcfce7'],
        ['#581c87', '#7c3aed', '#ede9fe'],
        ['#7f1d1d', '#dc2626', '#fee2e2'],
        ['#78350f', '#d97706', '#fef3c7'],
        ['#164e63', '#0ea5e9', '#e0f2fe'],
        ['#1f2937', '#db2777', '#fce7f3'],
        ['#312e81', '#4f46e5', '#e0e7ff'],
        ['#3f3f46', '#0f766e', '#ccfbf1'],
    ];
    $idx = (int)sprintf('%u', crc32($seed)) % count($palettes);
    return $palettes[$idx];
}

function generated_team_badge_svg(string $name): string {
    $lookup = normalize_team_lookup($name);
    if ($lookup === '') {
        $lookup = 'team';
    }
    [$bg1, $bg2, $ring] = generated_team_badge_palette($lookup);
    $initials = strtoupper(preg_replace('/[^A-Z0-9]/', '', team_initials($name)) ?? '');
    if ($initials === '') {
        $initials = 'T';
    }
    if (strlen($initials) > 3) {
        $initials = substr($initials, 0, 3);
    }

    return sprintf(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0%%" stop-color="%s"/><stop offset="100%%" stop-color="%s"/></linearGradient></defs><rect x="4" y="4" width="88" height="88" rx="24" fill="url(#g)"/><circle cx="48" cy="48" r="35" fill="none" stroke="%s" stroke-width="5"/><text x="48" y="56" text-anchor="middle" font-family="Segoe UI, Arial, sans-serif" font-size="30" font-weight="800" fill="#ffffff">%s</text></svg>',
        $bg1,
        $bg2,
        $ring,
        $initials
    );
}

function generated_team_badge_logo(string $name): ?string {
    $lookup = normalize_team_lookup($name);
    if ($lookup === '' || $lookup === 'tbd') {
        return null;
    }

    $dir = UPLOAD_DIR . '/team-badges';
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        return null;
    }

    $file = generated_team_badge_slug($name) . '.svg';
    $fullPath = $dir . '/' . $file;
    $publicPath = PUBLIC_UPLOADS . '/team-badges/' . $file;

    if (!is_file($fullPath)) {
        $svg = generated_team_badge_svg($name);
        if (file_put_contents($fullPath, $svg) === false) {
            return null;
        }
    }

    return $publicPath;
}

function auto_team_logo(string $name): ?string {
    $lookup = normalize_team_lookup($name);
    if ($lookup === '' || $lookup === 'tbd') {
        return null;
    }

    $clubBadges = [
        'chelsea' => 'https://a.espncdn.com/i/teamlogos/soccer/500/363.png',
        'psg' => 'https://a.espncdn.com/i/teamlogos/soccer/500/160.png',
        'inter' => 'https://a.espncdn.com/i/teamlogos/soccer/500/110.png',
        'real madrid' => 'https://a.espncdn.com/i/teamlogos/soccer/500/86.png',
        'roma' => 'https://a.espncdn.com/i/teamlogos/soccer/500/104.png',
        'manchester city' => 'https://a.espncdn.com/i/teamlogos/soccer/500/382.png',
        'city' => 'https://a.espncdn.com/i/teamlogos/soccer/500/382.png',
        'liverpool' => 'https://a.espncdn.com/i/teamlogos/soccer/500/364.png',
        'bayern munich' => 'https://a.espncdn.com/i/teamlogos/soccer/500/132.png',
        'ajax' => 'https://a.espncdn.com/i/teamlogos/soccer/500/139.png',
        'ac milan' => 'https://a.espncdn.com/i/teamlogos/soccer/500/103.png',
        'porto' => 'https://a.espncdn.com/i/teamlogos/soccer/500/437.png',
        'fc porto' => 'https://a.espncdn.com/i/teamlogos/soccer/500/437.png',
        'f c porto' => 'https://a.espncdn.com/i/teamlogos/soccer/500/437.png',
        'porto b' => 'https://a.espncdn.com/i/teamlogos/soccer/500/437.png',
        'atletico madrid' => 'https://a.espncdn.com/i/teamlogos/soccer/500/1068.png',
        'atletico de madrid' => 'https://a.espncdn.com/i/teamlogos/soccer/500/1068.png',
        'rb leipzig' => 'https://a.espncdn.com/i/teamlogos/soccer/500/11420.png',
        'barcelona' => 'https://a.espncdn.com/i/teamlogos/soccer/500/83.png',
        'fc barcelona' => 'https://a.espncdn.com/i/teamlogos/soccer/500/83.png',
        'f c barcelona' => 'https://a.espncdn.com/i/teamlogos/soccer/500/83.png',
        'newcastle united' => 'https://a.espncdn.com/i/teamlogos/soccer/500/361.png',
        'benfica' => 'https://a.espncdn.com/i/teamlogos/soccer/500/1929.png',
        'feyenoord' => 'https://a.espncdn.com/i/teamlogos/soccer/500/2029.png',
        'borussia dortmund' => 'https://a.espncdn.com/i/teamlogos/soccer/500/124.png',
        'tottenham' => 'https://a.espncdn.com/i/teamlogos/soccer/500/367.png',
        'spurs' => 'https://a.espncdn.com/i/teamlogos/soccer/500/367.png',
        'manchester united' => 'https://a.espncdn.com/i/teamlogos/soccer/500/360.png',
        'united' => 'https://a.espncdn.com/i/teamlogos/soccer/500/360.png',
        'psv' => 'https://a.espncdn.com/i/teamlogos/soccer/500/148.png',
        'bayer leverkusen' => 'https://a.espncdn.com/i/teamlogos/soccer/500/131.png',
        'juventus' => 'https://a.espncdn.com/i/teamlogos/soccer/500/111.png',
        'napoli' => 'https://a.espncdn.com/i/teamlogos/soccer/500/114.png',
        'sporting' => 'assets/club-badges/sporting-cp.svg',
        'sporting cp' => 'assets/club-badges/sporting-cp.svg',
        'braga' => 'assets/club-badges/sc-braga.svg',
    ];

    if (isset($clubBadges[$lookup])) {
        return $clubBadges[$lookup];
    }

    $sportsDbLogo = remote_team_logo_lookup($name);
    if ($sportsDbLogo) {
        return $sportsDbLogo;
    }

    $clubDomains = [
        'real madrid' => 'www.realmadrid.com',
        'barcelona' => 'www.fcbarcelona.com',
        'fc barcelona' => 'www.fcbarcelona.com',
        'manchester city' => 'www.mancity.com',
        'city' => 'www.mancity.com',
        'bayern munich' => 'fcbayern.com',
        'liverpool' => 'www.liverpoolfc.com',
        'inter' => 'www.inter.it',
        'psg' => 'en.psg.fr',
        'benfica' => 'www.slbenfica.pt',
        'arsenal' => 'www.arsenal.com',
        'aston villa' => 'www.avfc.co.uk',
        'atletico madrid' => 'www.atleticodemadrid.com',
        'juventus' => 'www.juventus.com',
        'ac milan' => 'www.acmilan.com',
        'milan' => 'www.acmilan.com',
        'borussia dortmund' => 'www.bvb.de',
        'rb leipzig' => 'rbleipzig.com',
        'napoli' => 'sscnapoli.it',
        'napoles' => 'sscnapoli.it',
        'roma' => 'www.asroma.com',
        'atalanta' => 'www.atalanta.it',
        'lazio' => 'www.sslazio.it',
        'como' => 'comofootball.com',
        'chelsea' => 'www.chelseafc.com',
        'manchester united' => 'www.manutd.com',
        'united' => 'www.manutd.com',
        'tottenham' => 'www.tottenhamhotspur.com',
        'spurs' => 'www.tottenhamhotspur.com',
        'newcastle united' => 'www.newcastleunited.com',
        'bayer leverkusen' => 'www.bayer04.de',
        'ajax' => 'www.ajax.nl',
        'psv' => 'www.psv.nl',
        'feyenoord' => 'www.feyenoord.com',
        'feyernord' => 'www.feyenoord.com',
        'sporting' => 'www.sporting.pt',
        'sporting cp' => 'www.sporting.pt',
        'braga' => 'scbraga.pt',
        'sevilla' => 'sevillafc.es',
        'valencia' => 'www.valenciacf.com',
        'villarreal' => 'www.villarrealcf.es',
        'villareal' => 'www.villarrealcf.es',
        'real sociedad' => 'www.realsociedad.eus',
        'real sociedade' => 'www.realsociedad.eus',
        'athletic bilbao' => 'www.athletic-club.eus',
        'at bilbau' => 'www.athletic-club.eus',
        'at bilbao' => 'www.athletic-club.eus',
        'ath bilbau' => 'www.athletic-club.eus',
        'real betis' => 'www.realbetisbalompie.es',
        'marseille' => 'www.om.fr',
        'monaco' => 'www.asmonaco.com',
        'lille' => 'www.losc.fr',
        'lens' => 'www.rclens.fr',
        'lyon' => 'www.ol.fr',
        'nice' => 'www.ogcnice.com',
        'galatasaray' => 'www.galatasaray.org',
        'gala' => 'www.galatasaray.org',
        'fenerbache' => 'www.fenerbahce.org',
        'fenerbahce' => 'www.fenerbahce.org',
        'besiktas' => 'bjk.com.tr',
        'eintracht frankfurt' => 'www.eintracht.de',
        'stuttgart' => 'www.vfb.de',
        'stuugard' => 'www.vfb.de',
        'stugard' => 'www.vfb.de',
        'stuttgard' => 'www.vfb.de',
        'hoffenheim' => 'www.tsg-hoffenheim.de',
        'hoffenein' => 'www.tsg-hoffenheim.de',
        'celtic' => 'www.celticfc.com',
        'rangers' => 'www.rangers.co.uk',
        'club brugge' => 'www.clubbrugge.be',
        'anderlecht' => 'www.rsca.be',
        'red bull salzburg' => 'www.redbullsalzburg.at',
        'dinamo zagreb' => 'gnkdinamo.hr',
        'crvena zvezda' => 'www.crvenazvezdafk.com',
        'shakhtar donetsk' => 'shakhtar.com',
        'dynamo kyiv' => 'fcdynamo.com',
        'flamengo' => 'www.flamengo.com.br',
        'palmeiras' => 'www.palmeiras.com.br',
        'river plate' => 'www.cariverplate.com.ar',
        'boca juniors' => 'www.bocajuniors.com.ar',
        'sao paulo' => 'www.saopaulofc.net',
        'corinthians' => 'www.corinthians.com.br',
        'santos' => 'www.santosfc.com.br',
        'gremio' => 'gremio.net',
        'lafc' => 'www.lafc.com',
        'inter miami' => 'www.intermiamicf.com',
        'monterrey' => 'www.rayados.com',
        'club america' => 'www.clubamerica.com.mx',
        'tigres uanl' => 'www.tigres.com.mx',
        'chivas guadalajara' => 'www.chivasdecorazon.com.mx',
        'al hilal' => 'alhilal.com',
        'al nassr' => 'www.alnassr.sa',
        'al ahly' => 'www.alahlyegypt.com',
        'wydad casablanca' => 'www.wac.ma',
        'esperance tunis' => 'www.est.org.tn',
        'urawa red diamonds' => 'www.urawa-reds.co.jp',
        'yokohama f marinos' => 'www.f-marinos.com',
        'kawasaki frontale' => 'www.frontale.co.jp',
        'sydney fc' => 'sydneyfc.com',
        'auckland city' => 'www.aucklandcityfc.com',
    ];

    if (isset($clubDomains[$lookup])) {
        return 'https://logo.clearbit.com/' . $clubDomains[$lookup];
    }

    return generated_team_badge_logo($name);
}

function is_auto_logo(?string $logo): bool {
    return is_string($logo) && (
        str_contains($logo, 'logo.clearbit.com/')
        || str_contains($logo, 'thesportsdb.com/')
        || str_contains($logo, 'assets/club-badges/')
        || str_contains($logo, 'uploads/team-badges/')
    );
}

function default_team_catalog(): array {
    // Curated European catalog used by selects and default seeding.
    return [
        // Portugal
        ['name' => 'Sporting', 'country' => 'Portugal'],
        ['name' => 'Braga', 'country' => 'Portugal'],
        ['name' => 'Porto', 'country' => 'Portugal'],
        ['name' => 'Benfica', 'country' => 'Portugal'],

        // England
        ['name' => 'Manchester United', 'country' => 'England'],
        ['name' => 'Manchester City', 'country' => 'England'],
        ['name' => 'Arsenal', 'country' => 'England'],
        ['name' => 'Chelsea', 'country' => 'England'],
        ['name' => 'Tottenham', 'country' => 'England'],
        ['name' => 'Aston Villa', 'country' => 'England'],
        ['name' => 'Liverpool', 'country' => 'England'],

        // Turkey
        ['name' => 'Galatasaray', 'country' => 'Turkey'],
        ['name' => 'Fenerbahce', 'country' => 'Turkey'],
        ['name' => 'Besiktas', 'country' => 'Turkey'],

        // Netherlands
        ['name' => 'PSV', 'country' => 'Netherlands'],
        ['name' => 'Ajax', 'country' => 'Netherlands'],
        ['name' => 'Feyenoord', 'country' => 'Netherlands'],

        // Italy
        ['name' => 'Napoli', 'country' => 'Italy'],
        ['name' => 'Inter', 'country' => 'Italy'],
        ['name' => 'AC Milan', 'country' => 'Italy'],
        ['name' => 'Como', 'country' => 'Italy'],
        ['name' => 'Roma', 'country' => 'Italy'],
        ['name' => 'Juventus', 'country' => 'Italy'],
        ['name' => 'Atalanta', 'country' => 'Italy'],
        ['name' => 'Lazio', 'country' => 'Italy'],

        // France
        ['name' => 'PSG', 'country' => 'France'],
        ['name' => 'Monaco', 'country' => 'France'],
        ['name' => 'Lyon', 'country' => 'France'],
        ['name' => 'Nice', 'country' => 'France'],
        ['name' => 'Lille', 'country' => 'France'],
        ['name' => 'Lens', 'country' => 'France'],
        ['name' => 'Marseille', 'country' => 'France'],

        // Spain
        ['name' => 'Real Madrid', 'country' => 'Spain'],
        ['name' => 'Barcelona', 'country' => 'Spain'],
        ['name' => 'Atletico Madrid', 'country' => 'Spain'],
        ['name' => 'Villarreal', 'country' => 'Spain'],
        ['name' => 'Athletic Bilbao', 'country' => 'Spain'],
        ['name' => 'Real Betis', 'country' => 'Spain'],
        ['name' => 'Real Sociedad', 'country' => 'Spain'],

        // Germany
        ['name' => 'Bayern Munich', 'country' => 'Germany'],
        ['name' => 'Bayer Leverkusen', 'country' => 'Germany'],
        ['name' => 'Borussia Dortmund', 'country' => 'Germany'],
        ['name' => 'RB Leipzig', 'country' => 'Germany'],
        ['name' => 'Stuttgart', 'country' => 'Germany'],
        ['name' => 'Eintracht Frankfurt', 'country' => 'Germany'],
        ['name' => 'Hoffenheim', 'country' => 'Germany'],
    ];
}

function default_team_country(string $name): ?string {
    $lookup = normalize_team_lookup($name);
    if ($lookup === '') return null;

    static $countryByName = null;
    if ($countryByName === null) {
        $countryByName = [];
        foreach (default_team_catalog() as $club) {
            $countryByName[normalize_team_lookup($club['name'])] = $club['country'];
        }

        // Common aliases used manually by users.
        $countryByName['fc porto'] = 'Portugal';
        $countryByName['sporting cp'] = 'Portugal';
        $countryByName['f c barcelona'] = 'Spain';
        $countryByName['fc barcelona'] = 'Spain';
        $countryByName['man city'] = 'England';
        $countryByName['city'] = 'England';
        $countryByName['man united'] = 'England';
        $countryByName['united'] = 'England';
        $countryByName['spurs'] = 'England';
        $countryByName['gala'] = 'Turkey';
        $countryByName['fenerbache'] = 'Turkey';
        $countryByName['feyernord'] = 'Netherlands';
        $countryByName['napoles'] = 'Italy';
        $countryByName['milan'] = 'Italy';
        $countryByName['at bilbau'] = 'Spain';
        $countryByName['at bilbao'] = 'Spain';
        $countryByName['ath bilbau'] = 'Spain';
        $countryByName['real sociedade'] = 'Spain';
        $countryByName['villareal'] = 'Spain';
        $countryByName['stuugard'] = 'Germany';
        $countryByName['stugard'] = 'Germany';
        $countryByName['hoffenein'] = 'Germany';
    }

    return $countryByName[$lookup] ?? null;
}

function default_team_names(int $count): array {
    $count = max(0, $count);
    $base = array_map(fn($club) => $club['name'], default_team_catalog());
    if ($count <= count($base)) {
        return array_slice($base, 0, $count);
    }

    $names = $base;
    for ($i = count($base) + 1; $i <= $count; $i++) {
        $names[] = 'Equipa ' . $i;
    }
    return $names;
}

function get_global_pot_override_entries(): array {
    ensure_schema_upgrades();
    $res = db()->query("
        SELECT club_key, team_name, country, pot
        FROM global_pot_overrides
        WHERE pot BETWEEN 0 AND 3
        ORDER BY id ASC
    ");
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

function global_ranked_club_rows(): array {
    $rowsBase = overall_rankings_all_tournaments();
    $seenClubKeys = [];

    foreach ($rowsBase as $idx => $row) {
        $clubKey = (string)($row['club_key'] ?? global_club_key((string)($row['team_name'] ?? ''), (string)($row['country'] ?? '')));
        if ($clubKey === '') {
            continue;
        }
        $rowsBase[$idx]['club_key'] = $clubKey;
        $rowsBase[$idx]['team_name'] = (string)($row['team_name'] ?? '');
        $rowsBase[$idx]['country'] = (string)($row['country'] ?? '');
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

    return $rowsBase;
}

function baseline_competition_pool(array $rowsBase, int $competitionCapacity, int $maxCountryInCompetition): array {
    $competitionPool = [];
    $countrySlotsUsed = [];

    foreach ($rowsBase as $row) {
        if (count($competitionPool) >= $competitionCapacity) break;

        $countryRaw = trim((string)($row['country'] ?? ''));
        $countryKey = $countryRaw !== '' ? normalize_country_value($countryRaw) : '__unknown__';
        $countryCap = competition_country_cap($countryRaw, $maxCountryInCompetition);
        if ((int)($countrySlotsUsed[$countryKey] ?? 0) >= $countryCap) {
            continue;
        }

        $competitionPool[] = $row;
        $countrySlotsUsed[$countryKey] = (int)($countrySlotsUsed[$countryKey] ?? 0) + 1;
    }

    return $competitionPool;
}

function manual_competition_pool_from_overrides(
    array $rowsBase,
    int $competitionCapacity,
    int $potCapacity,
    int $maxCountryInCompetition
): array {
    $potOverrides = get_global_pot_overrides();
    if (!$potOverrides) {
        return [];
    }

    $manualSelectedPotByClubKey = [];
    foreach ($potOverrides as $clubKey => $potValue) {
        $pot = (int)$potValue;
        if ($pot >= 1 && $pot <= 3) {
            $manualSelectedPotByClubKey[(string)$clubKey] = $pot;
        }
    }
    if (!$manualSelectedPotByClubKey) {
        return [];
    }

    $competitionPool = [];
    $selectedCompetitionKeys = [];
    $countrySlotsUsed = [];
    $potSlotsLeft = [1 => $potCapacity, 2 => $potCapacity, 3 => $potCapacity];

    foreach ($rowsBase as $row) {
        if (count($competitionPool) >= $competitionCapacity) break;
        $clubKey = (string)($row['club_key'] ?? '');
        if ($clubKey === '') continue;

        $wantedPot = (int)($manualSelectedPotByClubKey[$clubKey] ?? 0);
        if ($wantedPot < 1 || $wantedPot > 3) continue;
        if (($potSlotsLeft[$wantedPot] ?? 0) <= 0) continue;

        $countryRaw = trim((string)($row['country'] ?? ''));
        $countryKey = $countryRaw !== '' ? normalize_country_value($countryRaw) : '__unknown__';
        $countryCap = competition_country_cap($countryRaw, $maxCountryInCompetition);
        if ((int)($countrySlotsUsed[$countryKey] ?? 0) >= $countryCap) continue;

        $row['team_pot'] = $wantedPot;
        $competitionPool[] = $row;
        $selectedCompetitionKeys[$clubKey] = true;
        $potSlotsLeft[$wantedPot] = (int)($potSlotsLeft[$wantedPot] ?? 0) - 1;
        $countrySlotsUsed[$countryKey] = (int)($countrySlotsUsed[$countryKey] ?? 0) + 1;
    }

    if (count($competitionPool) >= $competitionCapacity) {
        return $competitionPool;
    }

    foreach ($rowsBase as $row) {
        if (count($competitionPool) >= $competitionCapacity) break;
        $clubKey = (string)($row['club_key'] ?? '');
        if ($clubKey === '' || isset($selectedCompetitionKeys[$clubKey])) continue;

        $countryRaw = trim((string)($row['country'] ?? ''));
        $countryKey = $countryRaw !== '' ? normalize_country_value($countryRaw) : '__unknown__';
        $countryCap = competition_country_cap($countryRaw, $maxCountryInCompetition);
        if ((int)($countrySlotsUsed[$countryKey] ?? 0) >= $countryCap) continue;

        $competitionPool[] = $row;
        $selectedCompetitionKeys[$clubKey] = true;
        $countrySlotsUsed[$countryKey] = (int)($countrySlotsUsed[$countryKey] ?? 0) + 1;
    }

    return $competitionPool;
}

function has_completed_tournaments(): bool {
    $history = get_winner_history();
    return !empty($history);
}

function latest_completed_tournament_id(): int {
    ensure_schema_upgrades();
    $res = db()->query("
        SELECT source_tournament_id
        FROM winner_history
        WHERE source_tournament_id IS NOT NULL
        ORDER BY created_at DESC, id DESC
        LIMIT 1
    ");
    if (!$res) {
        return 0;
    }
    $row = $res->fetch_assoc();
    return (int)($row['source_tournament_id'] ?? 0);
}

function tournament_competition_rows_from_standings(int $tournamentId): array {
    $tournamentId = max(0, $tournamentId);
    if ($tournamentId <= 0) {
        return [];
    }

    $tournament = get_tournament($tournamentId);
    if (!$tournament) {
        return [];
    }

    $overallRows = overall_group_stage_rankings($tournamentId);
    if (!$overallRows) {
        return [];
    }

    $teamMap = team_map($tournamentId);
    $rows = [];
    $seenKeys = [];

    foreach ($overallRows as $index => $row) {
        $teamId = (int)($row['team_id'] ?? 0);
        $teamName = trim((string)($row['team_name'] ?? ''));
        if ($teamId <= 0 || $teamName === '') {
            continue;
        }

        $country = trim((string)($teamMap[$teamId]['country'] ?? ''));
        if ($country === '') {
            $country = (string)(default_team_country($teamName) ?? '');
        }

        $clubKey = global_club_key($teamName, $country);
        if ($clubKey === '') {
            $nameNorm = normalize_team_lookup($teamName);
            $clubKey = ($nameNorm !== '' ? $nameNorm : ('team-' . $teamId)) . '|' . normalize_country_value($country);
        }
        if (isset($seenKeys[$clubKey])) {
            continue;
        }
        $seenKeys[$clubKey] = true;

        $logo = $row['logo'] ?? null;
        if (!is_string($logo) || $logo === '') {
            $logo = $teamMap[$teamId]['logo'] ?? null;
        }

        $rows[] = [
            'club_key' => $clubKey,
            'team_name' => $teamName,
            'country' => $country,
            'logo' => is_string($logo) ? $logo : null,
            'p' => (int)($row['p'] ?? 0),
            'w' => (int)($row['w'] ?? 0),
            'd' => (int)($row['d'] ?? 0),
            'l' => (int)($row['l'] ?? 0),
            'gf' => (int)($row['gf'] ?? 0),
            'ga' => (int)($row['ga'] ?? 0),
            'gd' => (int)($row['gd'] ?? 0),
            'pts' => (int)($row['pts'] ?? 0),
            'tournaments_count' => 1,
            'overall_position' => $index + 1,
        ];
    }

    return $rows;
}

function apply_federation_rotation_to_global_pots(
    int $competitionCapacity = 24,
    int $relegationCount = 3,
    int $maxCountryInCompetition = 6,
    int $potCapacity = 8,
    ?int $sourceTournamentId = null
): array {
    ensure_schema_upgrades();
    $competitionCapacity = max(1, $competitionCapacity);
    $relegationCount = max(0, min($relegationCount, $competitionCapacity));
    $potCapacity = max(1, $potCapacity);

    $rowsBase = global_ranked_club_rows();
    if (!$rowsBase) {
        return [
            'ok' => false,
            'reason' => 'no_rows',
            'competition' => [],
            'relegated' => [],
            'entrants' => [],
        ];
    }

    $sourceTournamentId = $sourceTournamentId !== null ? max(0, $sourceTournamentId) : latest_completed_tournament_id();
    $competitionPool = [];
    $usingSourceTournamentOrder = false;

    if ($sourceTournamentId > 0) {
        $competitionPool = tournament_competition_rows_from_standings($sourceTournamentId);
        if ($competitionPool) {
            $competitionPool = array_slice($competitionPool, 0, $competitionCapacity);
            $usingSourceTournamentOrder = true;
        }
    }

    if (!$competitionPool) {
        $competitionPool = manual_competition_pool_from_overrides($rowsBase, $competitionCapacity, $potCapacity, $maxCountryInCompetition);
    }
    if (!$competitionPool) {
        $competitionPool = baseline_competition_pool($rowsBase, $competitionCapacity, $maxCountryInCompetition);
    }

    $basePosByKey = [];
    foreach ($rowsBase as $i => $row) {
        $basePosByKey[(string)($row['club_key'] ?? '')] = $i;
    }
    $sourceOrderByKey = [];
    foreach ($competitionPool as $i => $row) {
        $key = (string)($row['club_key'] ?? '');
        if ($key !== '' && !isset($sourceOrderByKey[$key])) {
            $sourceOrderByKey[$key] = $i;
        }
    }
    if (!$usingSourceTournamentOrder) {
        usort($competitionPool, function (array $a, array $b) use ($basePosByKey): int {
            $aPos = (int)($basePosByKey[(string)($a['club_key'] ?? '')] ?? PHP_INT_MAX);
            $bPos = (int)($basePosByKey[(string)($b['club_key'] ?? '')] ?? PHP_INT_MAX);
            return $aPos <=> $bPos;
        });
    }

    $relegationSlots = min($relegationCount, count($competitionPool));
    $keepersCount = max(0, count($competitionPool) - $relegationSlots);
    $keepers = array_slice($competitionPool, 0, $keepersCount);
    $relegated = array_slice($competitionPool, -$relegationSlots);
    $keeperKeys = [];
    foreach ($keepers as $row) {
        $keepKey = (string)($row['club_key'] ?? '');
        if ($keepKey !== '') {
            $keeperKeys[$keepKey] = true;
        }
    }

    // Country floor rule:
    // every federation that had at least one club in this edition
    // should keep at least one club in the next edition when possible.
    $countryFloorByKey = [];
    foreach ($competitionPool as $row) {
        $country = trim((string)($row['country'] ?? ''));
        if ($country === '') continue;
        $countryKey = normalize_country_value($country);
        if ($countryKey === '') continue;
        if (!isset($countryFloorByKey[$countryKey])) {
            $countryFloorByKey[$countryKey] = $country;
        }
    }

    $competitionKeys = [];
    foreach ($competitionPool as $row) {
        $competitionKeys[(string)($row['club_key'] ?? '')] = true;
    }
    $entrantPool = [];
    foreach ($rowsBase as $row) {
        $clubKey = (string)($row['club_key'] ?? '');
        if ($clubKey === '' || isset($competitionKeys[$clubKey])) continue;
        $entrantPool[] = $row;
    }

    $federationRanking = [];
    foreach ($competitionPool as $row) {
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
        $promotionQuotaQueue[] = (string)$federationRanking[0]['country_key'];
        $promotionQuotaQueue[] = (string)$federationRanking[0]['country_key'];
    }
    if (isset($federationRanking[1])) {
        $promotionQuotaQueue[] = (string)$federationRanking[1]['country_key'];
    }

    $unresolvedQuotaSlots = 0;
    foreach ($promotionQuotaQueue as $countryTarget) {
        if (count($selectedEntrants) >= $relegationSlots) break;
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
            // If there is no external entrant from this federation,
            // allow one relegated club from the same federation to return.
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
        if (count($selectedEntrants) >= $relegationSlots) break;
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

    while (count($selectedEntrants) < $relegationSlots) {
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

    if (count($selectedEntrants) < $relegationSlots) {
        foreach ($relegated as $fallbackClub) {
            if (count($selectedEntrants) >= $relegationSlots) break;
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

    $nextCompetition = array_merge($keepers, array_slice($selectedEntrants, 0, $relegationSlots));
    $nextCompetitionKeys = [];
    foreach ($nextCompetition as $row) {
        $nextCompetitionKeys[(string)($row['club_key'] ?? '')] = true;
    }

    if (count($nextCompetition) < $competitionCapacity) {
        foreach ($rowsBase as $row) {
            if (count($nextCompetition) >= $competitionCapacity) break;
            $clubKey = (string)($row['club_key'] ?? '');
            if ($clubKey === '' || isset($nextCompetitionKeys[$clubKey])) continue;
            $country = trim((string)($row['country'] ?? ''));
            $countryKey = $country !== '' ? normalize_country_value($country) : '__unknown__';
            $countryCap = competition_country_cap($country, $maxCountryInCompetition);
            if ((int)($countrySlotsUsed[$countryKey] ?? 0) >= $countryCap) continue;
            $nextCompetition[] = $row;
            $nextCompetitionKeys[$clubKey] = true;
            $countrySlotsUsed[$countryKey] = (int)($countrySlotsUsed[$countryKey] ?? 0) + 1;
        }
    }

    $countryFloorAdjustments = [];
    $countryFloorUnresolved = [];
    $nextCountryCounts = [];
    foreach ($nextCompetition as $row) {
        $countryRaw = trim((string)($row['country'] ?? ''));
        $countryKey = $countryRaw !== '' ? normalize_country_value($countryRaw) : '__unknown__';
        $nextCountryCounts[$countryKey] = (int)($nextCountryCounts[$countryKey] ?? 0) + 1;
    }

    foreach ($countryFloorByKey as $requiredCountryKey => $requiredCountryName) {
        if ((int)($nextCountryCounts[$requiredCountryKey] ?? 0) >= 1) {
            continue;
        }

        $candidateToAdd = null;
        foreach ($rowsBase as $candidate) {
            $candidateKey = (string)($candidate['club_key'] ?? '');
            if ($candidateKey === '' || isset($nextCompetitionKeys[$candidateKey])) continue;

            $candidateCountryRaw = trim((string)($candidate['country'] ?? ''));
            $candidateCountryKey = $candidateCountryRaw !== '' ? normalize_country_value($candidateCountryRaw) : '__unknown__';
            if ($candidateCountryKey !== $requiredCountryKey) continue;

            $candidateCountryCap = competition_country_cap($candidateCountryRaw, $maxCountryInCompetition);
            if ((int)($nextCountryCounts[$candidateCountryKey] ?? 0) >= $candidateCountryCap) continue;

            $candidateToAdd = $candidate;
            break;
        }

        if ($candidateToAdd === null) {
            $countryFloorUnresolved[] = $requiredCountryName;
            continue;
        }

        if (count($nextCompetition) >= $competitionCapacity) {
            $removalIndex = null;
            $removalRank = -1;

            foreach ($nextCompetition as $idx => $existing) {
                $existingKey = (string)($existing['club_key'] ?? '');
                if ($existingKey === '' || isset($keeperKeys[$existingKey])) continue;

                $existingCountryRaw = trim((string)($existing['country'] ?? ''));
                $existingCountryKey = $existingCountryRaw !== '' ? normalize_country_value($existingCountryRaw) : '__unknown__';
                if ($existingCountryKey === $requiredCountryKey) continue;

                if (
                    isset($countryFloorByKey[$existingCountryKey]) &&
                    (int)($nextCountryCounts[$existingCountryKey] ?? 0) <= 1
                ) {
                    continue;
                }

                $existingRank = (int)($basePosByKey[$existingKey] ?? PHP_INT_MAX);
                if ($removalIndex === null || $existingRank > $removalRank) {
                    $removalIndex = (int)$idx;
                    $removalRank = $existingRank;
                }
            }

            if ($removalIndex === null) {
                $countryFloorUnresolved[] = $requiredCountryName;
                continue;
            }

            $removed = $nextCompetition[$removalIndex];
            $removedKey = (string)($removed['club_key'] ?? '');
            $removedCountryRaw = trim((string)($removed['country'] ?? ''));
            $removedCountryKey = $removedCountryRaw !== '' ? normalize_country_value($removedCountryRaw) : '__unknown__';

            unset($nextCompetition[$removalIndex]);
            $nextCompetition = array_values($nextCompetition);
            if ($removedKey !== '') {
                unset($nextCompetitionKeys[$removedKey]);
            }
            if (isset($nextCountryCounts[$removedCountryKey])) {
                $nextCountryCounts[$removedCountryKey] = max(0, (int)$nextCountryCounts[$removedCountryKey] - 1);
            }
        }

        $candidateKey = (string)($candidateToAdd['club_key'] ?? '');
        if ($candidateKey === '') {
            $countryFloorUnresolved[] = $requiredCountryName;
            continue;
        }

        $nextCompetition[] = $candidateToAdd;
        $nextCompetitionKeys[$candidateKey] = true;
        $nextCountryCounts[$requiredCountryKey] = (int)($nextCountryCounts[$requiredCountryKey] ?? 0) + 1;
        $countryFloorAdjustments[] = [
            'country' => $requiredCountryName,
            'club_name' => (string)($candidateToAdd['team_name'] ?? ''),
        ];
    }

    $sourceSize = count($sourceOrderByKey);
    usort($nextCompetition, function (array $a, array $b) use ($basePosByKey, $sourceOrderByKey, $sourceSize): int {
        $keyA = (string)($a['club_key'] ?? '');
        $keyB = (string)($b['club_key'] ?? '');
        $rankA = isset($sourceOrderByKey[$keyA])
            ? (int)$sourceOrderByKey[$keyA]
            : ($sourceSize + (int)($basePosByKey[$keyA] ?? 100000));
        $rankB = isset($sourceOrderByKey[$keyB])
            ? (int)$sourceOrderByKey[$keyB]
            : ($sourceSize + (int)($basePosByKey[$keyB] ?? 100000));
        return $rankA <=> $rankB;
    });
    $nextCompetition = array_slice($nextCompetition, 0, $competitionCapacity);

    $finalEntrants = [];
    foreach ($nextCompetition as $row) {
        $clubKey = (string)($row['club_key'] ?? '');
        if ($clubKey === '' || isset($keeperKeys[$clubKey])) continue;
        $finalEntrants[] = $row;
    }

    $now = date('Y-m-d H:i:s');
    $conn = db();
    $conn->query("DELETE FROM global_pot_overrides");
    $stmt = $conn->prepare("
        INSERT INTO global_pot_overrides (club_key, team_name, country, pot, updated_at)
        VALUES (?, ?, ?, ?, ?)
    ");
    foreach ($nextCompetition as $index => $row) {
        $clubKey = (string)($row['club_key'] ?? '');
        $teamName = trim((string)($row['team_name'] ?? ''));
        if ($clubKey === '' || $teamName === '') continue;
        $countryRaw = trim((string)($row['country'] ?? ''));
        $countryForDb = $countryRaw !== '' ? $countryRaw : null;
        $pot = min(3, intdiv($index, $potCapacity) + 1);
        $stmt->bind_param("sssis", $clubKey, $teamName, $countryForDb, $pot, $now);
        $stmt->execute();
    }

    return [
        'ok' => true,
        'reason' => 'applied',
        'source_tournament_id' => $sourceTournamentId > 0 ? $sourceTournamentId : null,
        'competition' => $nextCompetition,
        'relegated' => $relegated,
        'entrants' => $finalEntrants,
        'federations' => $federationRanking,
        'country_floor_adjustments' => $countryFloorAdjustments,
        'country_floor_unresolved' => $countryFloorUnresolved,
    ];
}

function manual_pot_seed_teams(int $count, int $potCapacity = 8, int $maxCountry = 6): array {
    $count = max(0, $count);
    if ($count === 0) {
        return [];
    }

    $entries = get_global_pot_override_entries();
    if (!$entries) {
        return [];
    }

    $rankByKey = [];
    $rank = 1;
    foreach (overall_rankings_all_tournaments() as $row) {
        $key = (string)($row['club_key'] ?? global_club_key((string)($row['team_name'] ?? ''), (string)($row['country'] ?? '')));
        if ($key !== '' && !isset($rankByKey[$key])) {
            $rankByKey[$key] = $rank++;
        }
    }
    foreach (default_team_catalog() as $club) {
        $key = global_club_key((string)$club['name'], (string)($club['country'] ?? ''));
        if ($key !== '' && !isset($rankByKey[$key])) {
            $rankByKey[$key] = $rank++;
        }
    }

    $potEntries = array_values(array_filter(
        $entries,
        fn(array $row): bool => (int)($row['pot'] ?? 0) >= 1 && (int)($row['pot'] ?? 0) <= 3
    ));
    if (!$potEntries) {
        return [];
    }

    usort($potEntries, function (array $a, array $b) use ($rankByKey): int {
        $potA = (int)($a['pot'] ?? 0);
        $potB = (int)($b['pot'] ?? 0);
        if ($potA !== $potB) return $potA <=> $potB;
        $keyA = (string)($a['club_key'] ?? '');
        $keyB = (string)($b['club_key'] ?? '');
        $rankA = (int)($rankByKey[$keyA] ?? PHP_INT_MAX);
        $rankB = (int)($rankByKey[$keyB] ?? PHP_INT_MAX);
        if ($rankA !== $rankB) return $rankA <=> $rankB;
        return strcmp((string)($a['team_name'] ?? ''), (string)($b['team_name'] ?? ''));
    });

    $selected = [];
    $selectedKeys = [];
    $potUsed = [1 => 0, 2 => 0, 3 => 0];
    $countryUsed = [];

    foreach ($potEntries as $row) {
        if (count($selected) >= $count) break;

        $pot = (int)($row['pot'] ?? 0);
        if ($pot < 1 || $pot > 3) continue;
        if ((int)($potUsed[$pot] ?? 0) >= $potCapacity) continue;

        $teamName = trim((string)($row['team_name'] ?? ''));
        if ($teamName === '') continue;

        $country = trim((string)($row['country'] ?? ''));
        if ($country === '') {
            $country = (string)(default_team_country($teamName) ?? '');
        }
        $countryKey = $country !== '' ? normalize_country_value($country) : '__unknown__';
        $countryCap = competition_country_cap($country, $maxCountry);
        if ($countryKey !== '__unknown__' && (int)($countryUsed[$countryKey] ?? 0) >= $countryCap) continue;

        $clubKey = (string)($row['club_key'] ?? global_club_key($teamName, $country));
        if ($clubKey !== '' && isset($selectedKeys[$clubKey])) continue;

        $selected[] = [
            'name' => $teamName,
            'country' => $country !== '' ? $country : null,
            'pot' => $pot,
        ];

        if ($clubKey !== '') $selectedKeys[$clubKey] = true;
        $potUsed[$pot] = (int)($potUsed[$pot] ?? 0) + 1;
        if ($countryKey !== '__unknown__') {
            $countryUsed[$countryKey] = (int)($countryUsed[$countryKey] ?? 0) + 1;
        }
    }

    return $selected;
}

function preferred_seed_teams(int $count): array {
    $count = max(0, $count);
    if ($count === 0) {
        return [];
    }

    $seedTeams = manual_pot_seed_teams($count, 8, 6);
    $selected = [];
    $selectedKeys = [];

    foreach ($seedTeams as $team) {
        $name = trim((string)($team['name'] ?? ''));
        if ($name === '') continue;
        $country = trim((string)($team['country'] ?? ''));
        $key = global_club_key($name, $country);
        if ($key !== '' && isset($selectedKeys[$key])) continue;
        $selected[] = ['name' => $name, 'country' => $country !== '' ? $country : null];
        if ($key !== '') $selectedKeys[$key] = true;
        if (count($selected) >= $count) return $selected;
    }

    foreach (default_team_catalog() as $club) {
        if (count($selected) >= $count) break;
        $name = trim((string)($club['name'] ?? ''));
        if ($name === '') continue;
        $country = trim((string)($club['country'] ?? ''));
        $key = global_club_key($name, $country);
        if ($key !== '' && isset($selectedKeys[$key])) continue;
        $selected[] = ['name' => $name, 'country' => $country !== '' ? $country : null];
        if ($key !== '') $selectedKeys[$key] = true;
    }

    while (count($selected) < $count) {
        $selected[] = [
            'name' => 'Equipa ' . (count($selected) + 1),
            'country' => null,
        ];
    }

    return $selected;
}

function apply_default_team_names(int $tournamentId): void {
    $teams = get_teams($tournamentId);
    if (!$teams) return;

    $seedTeams = preferred_seed_teams(count($teams));
    $conn = db();
    foreach ($teams as $index => $team) {
        $teamId = (int)$team['id'];
        $name = (string)($seedTeams[$index]['name'] ?? ('Equipa ' . ($index + 1)));
        $country = (string)($seedTeams[$index]['country'] ?? '');
        if ($country === '') {
            $country = (string)(default_team_country($name) ?? ($team['country'] ?? ''));
        }
        $country = $country !== '' ? $country : null;
        $logo = $team['logo'] ?? null;
        $autoLogo = auto_team_logo($name);
        if ($autoLogo && ($logo === null || $logo === '' || is_auto_logo($logo))) {
            $logo = $autoLogo;
        }

        $stmt = $conn->prepare("UPDATE teams SET name = ?, country = ?, logo = ? WHERE id = ? AND tournament_id = ?");
        $stmt->bind_param("sssii", $name, $country, $logo, $teamId, $tournamentId);
        $stmt->execute();
    }

    $now = date('Y-m-d H:i:s');
    $stmt = $conn->prepare("UPDATE tournaments SET updated_at = ? WHERE id = ?");
    $stmt->bind_param("si", $now, $tournamentId);
    $stmt->execute();
}

function group_letter(int $index): string {
    return chr(65 + $index);
}

function fixed_tournament_format(): array {
    return [
        'teams_count' => 24,
        'groups_count' => 8,
        'group_rounds' => 1,
        'points_win' => 3,
        'points_draw' => 1,
        'points_loss' => 0,
        'knockout_seeding' => 'seeded',
        'knockout_legs' => 1,
        'placement_mode' => 'top16',
    ];
}

function tournament_series_name(): string {
    return 'Torneio de Equipas';
}

function tournament_label_from_edition(int $edition): string {
    $edition = max(1, $edition);
    return tournament_series_name() . ' - Edicao ' . $edition;
}

function next_tournament_edition(): int {
    ensure_schema_upgrades();
    $maxTournament = 0;
    $res = db()->query("SELECT MAX(edition_number) AS max_edition FROM tournaments");
    if ($res) {
        $row = $res->fetch_assoc();
        $maxTournament = (int)($row['max_edition'] ?? 0);
    }

    $maxHistory = 0;
    $res2 = db()->query("SELECT MAX(edition_number) AS max_edition FROM winner_history");
    if ($res2) {
        $row2 = $res2->fetch_assoc();
        $maxHistory = (int)($row2['max_edition'] ?? 0);
    }

    return max($maxTournament, $maxHistory) + 1;
}

function combinations(array $items): array {
    $out = [];
    $n = count($items);
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            $out[] = [$items[$i], $items[$j]];
        }
    }
    return $out;
}

function knockout_round_name(int $count): string {
    return match($count) {
        16 => 'Oitavos de final',
        8 => 'Quartos de final',
        4 => 'Meias-finais',
        2 => 'Final',
        default => "Ronda de $count",
    };
}

function default_groups_for_teams(int $teams): int {
    return match($teams) {
        8 => 2,
        16 => 4,
        24 => 6,
        32 => 8,
        default => max(2, intdiv($teams, 4))
    };
}

function allowed_group_options(int $teamsCount): array {
    return match($teamsCount) {
        8 => [2, 4],
        16 => [2, 4, 8],
        24 => [4, 6, 8],
        32 => [4, 8],
        default => [2, 4]
    };
}

function sanitize_groups_count(int $teamsCount, int $groupsCount): int {
    $allowed = allowed_group_options($teamsCount);
    if (!in_array($groupsCount, $allowed, true)) {
        return default_groups_for_teams($teamsCount);
    }
    if ($teamsCount % $groupsCount !== 0) {
        return default_groups_for_teams($teamsCount);
    }
    return $groupsCount;
}

function allowed_knockout_sizes(int $teams, int $groups): array {
    $groupSize = intdiv($teams, $groups);
    $max = $groups * $groupSize;
    $sizes = [];
    foreach ([2, 4, 8, 16, 32] as $size) {
        if ($size > $max) continue;
        if ($size < $groups) continue;
        $base = intdiv($size, $groups);
        if ($base < 1) continue;
        if ($base > $groupSize) continue;
        $sizes[] = $size;
    }
    return $sizes ?: [2];
}

function sanitize_placement_mode(int $teams, int $groups, string $placementMode): string {
    $allowed = array_map(fn($size) => 'top' . $size, allowed_knockout_sizes($teams, $groups));
    return in_array($placementMode, $allowed, true) ? $placementMode : end($allowed);
}

function knockout_size_from_mode(string $placementMode): int {
    return max(2, (int)preg_replace('/\D+/', '', $placementMode));
}

function qualifier_breakdown(int $teams, int $groups, string $placementMode): array {
    $placementMode = sanitize_placement_mode($teams, $groups, $placementMode);
    $knockoutSize = knockout_size_from_mode($placementMode);
    $perGroup = intdiv($knockoutSize, $groups);
    $extraCount = $knockoutSize % $groups;
    $extraRank = $extraCount > 0 ? $perGroup + 1 : 0;

    return [
        'placement_mode' => $placementMode,
        'knockout_size' => $knockoutSize,
        'qualifiers_per_group' => $perGroup,
        'extra_qualifier_rank' => $extraRank,
        'extra_qualifier_count' => $extraCount,
        'best_thirds' => $extraRank === 3 ? $extraCount : 0,
    ];
}

function placement_mode_label(string $mode): string {
    return match ($mode) {
        'top2' => 'Apenas final para 1º/2º lugar',
        'top4' => 'Top 4',
        'top8' => 'Top 8',
        'top16' => 'Top 16',
        'top32' => 'Top 32',
        default => strtoupper($mode),
    };
}

function fetch_all_assoc(mysqli_stmt $stmt): array {
    $result = $stmt->get_result();
    return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}

function fetch_one_assoc(mysqli_stmt $stmt): ?array {
    $result = $stmt->get_result();
    return $result ? ($result->fetch_assoc() ?: null) : null;
}

function get_tournaments(): array {
    ensure_schema_upgrades();
    $sql = "SELECT * FROM tournaments ORDER BY updated_at DESC";
    $res = db()->query($sql);
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

function get_tournament(int $id): ?array {
    ensure_schema_upgrades();
    $stmt = db()->prepare("SELECT * FROM tournaments WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    return fetch_one_assoc($stmt);
}

function delete_tournament(int $id): void {
    ensure_schema_upgrades();
    if ($id <= 0) {
        return;
    }

    $stmt = db()->prepare("DELETE FROM tournaments WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
}

function get_teams(int $tournamentId): array {
    $stmt = db()->prepare("SELECT * FROM teams WHERE tournament_id = ? ORDER BY id ASC");
    $stmt->bind_param("i", $tournamentId);
    $stmt->execute();
    return fetch_all_assoc($stmt);
}

function get_winner_history(): array {
    ensure_schema_upgrades();
    $res = db()->query("SELECT * FROM winner_history ORDER BY created_at DESC, id DESC");
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

function add_winner_history_entry(array $payload): void {
    ensure_schema_upgrades();
    $edition = max(1, (int)($payload['edition_number'] ?? next_tournament_edition()));
    $label = tournament_label_from_edition($edition);
    $winner = trim((string)($payload['winner_name'] ?? ''));
    $finalist = trim((string)($payload['finalist_name'] ?? ''));
    if ($winner === '' || $finalist === '') {
        return;
    }

    $now = date('Y-m-d H:i:s');
    $stmt = db()->prepare("INSERT INTO winner_history (tournament_label, edition_number, winner_name, finalist_name, source_tournament_id, created_at) VALUES (?, ?, ?, ?, NULL, ?)");
    $stmt->bind_param("sisss", $label, $edition, $winner, $finalist, $now);
    $stmt->execute();
}

function delete_winner_history_entry(int $id): void {
    ensure_schema_upgrades();
    $stmt = db()->prepare("DELETE FROM winner_history WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
}

function clear_manual_winner_history(): void {
    ensure_schema_upgrades();
    db()->query("DELETE FROM winner_history");
}

function get_groups(int $tournamentId): array {
    $stmt = db()->prepare("SELECT * FROM tournament_groups WHERE tournament_id = ? ORDER BY sort_order ASC");
    $stmt->bind_param("i", $tournamentId);
    $stmt->execute();
    $groups = fetch_all_assoc($stmt);

    foreach ($groups as &$g) {
        $stmt2 = db()->prepare("SELECT t.* FROM group_teams gt JOIN teams t ON t.id = gt.team_id WHERE gt.group_id = ? ORDER BY t.id ASC");
        $stmt2->bind_param("i", $g['id']);
        $stmt2->execute();
        $g['teams'] = fetch_all_assoc($stmt2);

        $stmt3 = db()->prepare("SELECT * FROM matches WHERE tournament_id = ? AND stage_type = 'group' AND group_letter = ? ORDER BY round_order ASC, match_order ASC");
        $stmt3->bind_param("is", $tournamentId, $g['letter']);
        $stmt3->execute();
        $g['matches'] = fetch_all_assoc($stmt3);
    }
    unset($g);

    return $groups;
}

function get_knockout_rounds(int $tournamentId): array {
    $stmt = db()->prepare("SELECT DISTINCT round_order, round_name FROM matches WHERE tournament_id = ? AND stage_type = 'knockout' ORDER BY round_order ASC");
    $stmt->bind_param("i", $tournamentId);
    $stmt->execute();
    $roundsMeta = fetch_all_assoc($stmt);
    $rounds = [];
    foreach ($roundsMeta as $r) {
        $stmt2 = db()->prepare("SELECT * FROM matches WHERE tournament_id = ? AND stage_type = 'knockout' AND round_order = ? ORDER BY match_order ASC");
        $stmt2->bind_param("ii", $tournamentId, $r['round_order']);
        $stmt2->execute();
        $rounds[] = [
            'round_order' => (int)$r['round_order'],
            'round_name' => $r['round_name'],
            'matches' => fetch_all_assoc($stmt2),
        ];
    }
    return $rounds;
}

function team_map(int $tournamentId): array {
    $map = [];
    foreach (get_teams($tournamentId) as $t) $map[(int)$t['id']] = $t;
    return $map;
}

function team_name(array $teamMap, $id): string {
    if (!$id) return 'TBD';
    return $teamMap[(int)$id]['name'] ?? 'TBD';
}

function team_logo(array $teamMap, $id): ?string {
    if (!$id) return null;
    $team = $teamMap[(int)$id] ?? null;
    $logo = $team['logo'] ?? null;
    $name = (string)($team['name'] ?? '');
    if (is_string($logo) && $logo !== '' && !is_auto_logo($logo)) {
        return $logo;
    }
    return auto_team_logo($name) ?: (is_string($logo) ? $logo : null);
}

function team_initials(string $name): string {
    $name = trim($name);
    if ($name === '' || $name === 'TBD') {
        return 'T';
    }
    $parts = preg_split('/\s+/', $name) ?: [];
    $letters = '';
    foreach (array_slice($parts, 0, 2) as $part) {
        $letters .= strtoupper(substr($part, 0, 1));
    }
    return $letters !== '' ? $letters : strtoupper(substr($name, 0, 1));
}

function render_team_identity(string $name, ?string $logo = null, string $size = 'md'): string {
    $safeName = esc($name);
    $safeLogo = $logo ? esc($logo) : null;
    $fallbackLogo = generated_team_badge_logo($name);
    $safeFallbackLogo = $fallbackLogo ? esc($fallbackLogo) : null;
    $initials = esc(team_initials($name));
    $html = '<span class="team-ident team-ident-' . esc($size) . '">';
    $html .= '<span class="team-ident-logo">';
    if ($safeLogo) {
        $html .= '<img src="' . $safeLogo . '" alt="' . $safeName . '" loading="lazy" decoding="async"';
        if ($safeFallbackLogo && $safeFallbackLogo !== $safeLogo) {
            $html .= ' data-logo-fallback="' . $safeFallbackLogo . '"';
        }
        $html .= '>';
        $html .= '<span class="team-ident-fallback">' . $initials . '</span>';
    } else {
        $html .= '<span class="team-ident-fallback is-visible">' . $initials . '</span>';
    }
    $html .= '</span>';
    $html .= '<span class="team-ident-name">' . $safeName . '</span>';
    $html .= '</span>';
    return $html;
}

function build_seed_list(array $tournament): array {
    $teamsCount = (int)$tournament['teams_count'];
    $groupsCount = sanitize_groups_count($teamsCount, (int)$tournament['groups_count']);
    $placementMode = $tournament['placement_mode'] ?? 'top16';
    $qualifiers = (int)$tournament['qualifiers_per_group'];
    $extraRank = (int)($tournament['extra_qualifier_rank'] ?? 0);
    $extraCount = (int)($tournament['extra_qualifier_count'] ?? 0);

    $seeds = [];
    foreach (range(0, $groupsCount - 1) as $i) {
        $letter = group_letter($i);
        for ($q = 1; $q <= $qualifiers; $q++) {
            $seeds[] = $q . $letter;
        }
    }

    if ($extraCount > 0 && $extraRank > 0) {
        for ($i = 0; $i < $extraCount; $i++) {
            $seeds[] = $extraRank . group_letter($i) . '*';
        }
    }

    $knockoutSize = knockout_size_from_mode($placementMode);
    $seeds = array_slice($seeds, 0, $knockoutSize);

    if (($tournament['knockout_seeding'] ?? 'seeded') === 'random') {
        shuffle($seeds);
    }

    return $seeds;
}

function create_knockout_from_seeds(int $tournamentId, array $tournament): void {
    $conn = db();
    $seeds = build_seed_list($tournament);
    $knockoutSize = count($seeds);
    if ($knockoutSize < 2) return;

    $roundOrder = 1;
    $pairs = [];
    for ($i = 0; $i < count($seeds); $i += 2) {
        $pairs[] = [$seeds[$i], $seeds[$i + 1] ?? 'TBD'];
    }

    $roundName = knockout_round_name($knockoutSize);
    $matchOrder = 1;
    foreach ($pairs as $pair) {
        $stmt = $conn->prepare("INSERT INTO matches (tournament_id, stage_type, round_name, round_order, match_order, seed_home, seed_away, played) VALUES (?, 'knockout', ?, ?, ?, ?, ?, 0)");
        $stmt->bind_param("isiiss", $tournamentId, $roundName, $roundOrder, $matchOrder, $pair[0], $pair[1]);
        $stmt->execute();
        $matchOrder++;
    }

    $current = intdiv($knockoutSize, 2);
    $roundOrder++;
    while ($current >= 2) {
        $roundName = knockout_round_name($current);
        for ($i = 1; $i <= ($current / 2); $i++) {
            $stmt = $conn->prepare("INSERT INTO matches (tournament_id, stage_type, round_name, round_order, match_order, played) VALUES (?, 'knockout', ?, ?, ?, 0)");
            $stmt->bind_param("isii", $tournamentId, $roundName, $roundOrder, $i);
            $stmt->execute();
        }
        if ($current === 2) break;
        $current = intdiv($current, 2);
        $roundOrder++;
    }
}

function group_has_country_conflict(array $groupTeamIds, string $countryKey, array $teamCountryMap): bool {
    if ($countryKey === '') {
        return false;
    }
    foreach ($groupTeamIds as $teamId) {
        $existingCountry = (string)($teamCountryMap[(int)$teamId] ?? '');
        if ($existingCountry !== '' && $existingCountry === $countryKey) {
            return true;
        }
    }
    return false;
}

function assign_pot_recursive_country(array $potTeams, int $teamIndex, array $groupAssignments, array $teamCountryMap, array $usedGroups, bool $avoidSameCountry, bool $randomize): ?array {
    if ($teamIndex >= count($potTeams)) {
        return $groupAssignments;
    }

    $teamId = (int)$potTeams[$teamIndex];
    $countryKey = (string)($teamCountryMap[$teamId] ?? '');
    $groupIndexes = array_keys($groupAssignments);
    if ($randomize) {
        shuffle($groupIndexes);
    } else {
        sort($groupIndexes);
    }

    foreach ($groupIndexes as $groupIndex) {
        if (!empty($usedGroups[$groupIndex])) {
            continue;
        }
        if ($avoidSameCountry && group_has_country_conflict($groupAssignments[$groupIndex] ?? [], $countryKey, $teamCountryMap)) {
            continue;
        }

        $nextAssignments = $groupAssignments;
        $nextAssignments[$groupIndex][] = $teamId;
        $nextUsed = $usedGroups;
        $nextUsed[$groupIndex] = true;

        $next = assign_pot_recursive_country($potTeams, $teamIndex + 1, $nextAssignments, $teamCountryMap, $nextUsed, $avoidSameCountry, $randomize);
        if ($next !== null) {
            return $next;
        }
    }

    return null;
}

function assign_pot_to_groups_with_rules(array $potTeams, array $groupAssignments, array $teamCountryMap, bool $avoidSameCountry, bool $randomize = true): ?array {
    $usedGroups = [];
    foreach (array_keys($groupAssignments) as $groupIndex) {
        $usedGroups[$groupIndex] = false;
    }
    return assign_pot_recursive_country(array_values($potTeams), 0, $groupAssignments, $teamCountryMap, $usedGroups, $avoidSameCountry, $randomize);
}

function seed_group_letter(string $seed): string {
    if (preg_match('/^\d+([A-Z])/', strtoupper(trim($seed)), $m)) {
        return $m[1];
    }
    return '';
}

function attempt_uefa_pairing_recursive(array $winners, array $runners, array $seedCountryMap, bool $avoidSameGroup, bool $avoidSameCountry): ?array {
    if (!$winners) {
        return [];
    }

    $winner = $winners[0];
    $restWinners = array_slice($winners, 1);
    $candidateIndexes = array_keys($runners);
    shuffle($candidateIndexes);

    foreach ($candidateIndexes as $runnerIndex) {
        $runner = $runners[$runnerIndex];
        if ($avoidSameGroup) {
            $winnerGroup = seed_group_letter($winner);
            $runnerGroup = seed_group_letter($runner);
            if ($winnerGroup !== '' && $winnerGroup === $runnerGroup) {
                continue;
            }
        }
        if ($avoidSameCountry) {
            $winnerCountry = (string)($seedCountryMap[$winner] ?? '');
            $runnerCountry = (string)($seedCountryMap[$runner] ?? '');
            if ($winnerCountry !== '' && $winnerCountry === $runnerCountry) {
                continue;
            }
        }

        $remainingRunners = $runners;
        unset($remainingRunners[$runnerIndex]);
        $remainingRunners = array_values($remainingRunners);

        $next = attempt_uefa_pairing_recursive($restWinners, $remainingRunners, $seedCountryMap, $avoidSameGroup, $avoidSameCountry);
        if ($next !== null) {
            array_unshift($next, [$winner, $runner]);
            return $next;
        }
    }

    return null;
}

function build_uefa_round_of_16_pairs(array $winners, array $runners, array $seedCountryMap = []): array {
    $winners = array_values($winners);
    $runners = array_values($runners);
    shuffle($winners);

    $pairs = attempt_uefa_pairing_recursive($winners, $runners, $seedCountryMap, true, true);
    if ($pairs === null) {
        $pairs = attempt_uefa_pairing_recursive($winners, $runners, $seedCountryMap, true, false);
    }
    if ($pairs === null) {
        $pairs = attempt_uefa_pairing_recursive($winners, $runners, $seedCountryMap, false, false);
    }

    return $pairs ?? [];
}

function draw_round_of_16_uefa(int $tournamentId): array {
    $tournament = get_tournament($tournamentId);
    if (!$tournament) {
        return ['ok' => false, 'error' => 'tournament_not_found'];
    }

    $knockoutSize = knockout_size_from_mode((string)($tournament['placement_mode'] ?? 'top16'));
    if ($knockoutSize !== 16) {
        return ['ok' => false, 'error' => 'round16_unavailable'];
    }

    $conn = db();
    $stmtPlayed = $conn->prepare("SELECT COUNT(*) AS total FROM matches WHERE tournament_id = ? AND stage_type = 'knockout' AND played = 1");
    $stmtPlayed->bind_param("i", $tournamentId);
    $stmtPlayed->execute();
    $playedRow = fetch_one_assoc($stmtPlayed);
    if ((int)($playedRow['total'] ?? 0) > 0) {
        return ['ok' => false, 'error' => 'knockout_already_started'];
    }

    $stmt = $conn->prepare("SELECT id, match_order FROM matches WHERE tournament_id = ? AND stage_type = 'knockout' AND round_order = 1 ORDER BY match_order ASC");
    $stmt->bind_param("i", $tournamentId);
    $stmt->execute();
    $firstRoundMatches = fetch_all_assoc($stmt);
    $pairCount = count($firstRoundMatches);
    if ($pairCount !== 8) {
        return ['ok' => false, 'error' => 'round16_unavailable'];
    }

    $groupsCount = sanitize_groups_count((int)$tournament['teams_count'], (int)$tournament['groups_count']);
    $qualifiersPerGroup = (int)($tournament['qualifiers_per_group'] ?? 0);
    if ($qualifiersPerGroup < 2) {
        return ['ok' => false, 'error' => 'invalid_qualifier_mode'];
    }

    $rankings = group_rankings($tournamentId);
    $teamsById = team_map($tournamentId);
    $seedCountryMap = [];
    for ($i = 0; $i < $groupsCount; $i++) {
        $letter = group_letter($i);
        $table = $rankings[$letter] ?? [];
        if (!empty($table[0]['team_id'])) {
            $winnerId = (int)$table[0]['team_id'];
            $seedCountryMap['1' . $letter] = normalize_country_value((string)($teamsById[$winnerId]['country'] ?? ''));
        }
        if (!empty($table[1]['team_id'])) {
            $runnerId = (int)$table[1]['team_id'];
            $seedCountryMap['2' . $letter] = normalize_country_value((string)($teamsById[$runnerId]['country'] ?? ''));
        }
    }

    $winners = [];
    $runners = [];
    for ($i = 0; $i < $groupsCount; $i++) {
        $letter = group_letter($i);
        $winners[] = '1' . $letter;
        $runners[] = '2' . $letter;
    }
    $winners = array_slice($winners, 0, $pairCount);
    $runners = array_slice($runners, 0, $pairCount);
    if (count($winners) !== $pairCount || count($runners) !== $pairCount) {
        return ['ok' => false, 'error' => 'seed_pool_mismatch'];
    }

    $pairs = build_uefa_round_of_16_pairs($winners, $runners, $seedCountryMap);
    if (count($pairs) !== $pairCount) {
        return ['ok' => false, 'error' => 'draw_failed'];
    }
    shuffle($pairs);

    foreach ($firstRoundMatches as $index => $match) {
        $homeSeed = (string)($pairs[$index][0] ?? 'TBD');
        $awaySeed = (string)($pairs[$index][1] ?? 'TBD');
        $matchId = (int)$match['id'];
        $stmtUpdate = $conn->prepare("UPDATE matches SET seed_home = ?, seed_away = ?, home_team_id = NULL, away_team_id = NULL, home_score = NULL, away_score = NULL, et_home_score = NULL, et_away_score = NULL, pen_home_score = NULL, pen_away_score = NULL, winner_team_id = NULL, played = 0 WHERE id = ?");
        $stmtUpdate->bind_param("ssi", $homeSeed, $awaySeed, $matchId);
        $stmtUpdate->execute();
    }

    $stmtResetNext = $conn->prepare("UPDATE matches SET home_team_id = NULL, away_team_id = NULL, home_score = NULL, away_score = NULL, et_home_score = NULL, et_away_score = NULL, pen_home_score = NULL, pen_away_score = NULL, winner_team_id = NULL, played = 0 WHERE tournament_id = ? AND stage_type = 'knockout' AND round_order > 1");
    $stmtResetNext->bind_param("i", $tournamentId);
    $stmtResetNext->execute();

    assign_knockout_teams($tournamentId);
    propagate_knockout($tournamentId);

    $now = date('Y-m-d H:i:s');
    $stmtNow = $conn->prepare("UPDATE tournaments SET updated_at = ? WHERE id = ?");
    $stmtNow->bind_param("si", $now, $tournamentId);
    $stmtNow->execute();

    $stmtOut = $conn->prepare("SELECT * FROM matches WHERE tournament_id = ? AND stage_type = 'knockout' AND round_order = 1 ORDER BY match_order ASC");
    $stmtOut->bind_param("i", $tournamentId);
    $stmtOut->execute();
    $matches = fetch_all_assoc($stmtOut);

    return [
        'ok' => true,
        'matches' => $matches,
    ];
}

function create_tournament(array $payload): int {
    ensure_schema_upgrades();
    $conn = db();

    $edition = max(1, (int)($payload['edition_number'] ?? next_tournament_edition()));
    $name = tournament_label_from_edition($edition);
    $fixed = fixed_tournament_format();
    $teamsCount = $fixed['teams_count'];
    $groupsCount = $fixed['groups_count'];
    $placementMode = $fixed['placement_mode'];
    $format = qualifier_breakdown($teamsCount, $groupsCount, $placementMode);
    $qualifiers = $format['qualifiers_per_group'];
    $bestThirds = $format['best_thirds'];
    $extraRank = $format['extra_qualifier_rank'];
    $extraCount = $format['extra_qualifier_count'];
    $placementMode = $format['placement_mode'];
    $groupRounds = $fixed['group_rounds'];
    $pointsWin = $fixed['points_win'];
    $pointsDraw = $fixed['points_draw'];
    $pointsLoss = $fixed['points_loss'];
    $knockoutSeeding = $fixed['knockout_seeding'];
    $knockoutLegs = $fixed['knockout_legs'];
    $cover = upload_image('cover_image');

    // On each new edition, rotate 3 clubs by federation coefficients
    // when at least one completed edition already exists.
    if (has_completed_tournaments()) {
        $sourceTournamentId = latest_completed_tournament_id();
        apply_federation_rotation_to_global_pots(
            $teamsCount,
            3,
            6,
            8,
            $sourceTournamentId > 0 ? $sourceTournamentId : null
        );
    }

    $slugBase = slugify($name);
    $slug = $slugBase . '-' . substr((string)time(), -6);
    $now = date('Y-m-d H:i:s');

    $stmt = $conn->prepare("INSERT INTO tournaments (name, slug, status, format_type, edition_number, teams_count, groups_count, qualifiers_per_group, best_thirds, extra_qualifier_rank, extra_qualifier_count, group_rounds, points_win, points_draw, points_loss, knockout_seeding, knockout_legs, placement_mode, cover_image, created_at, updated_at) VALUES (?, ?, 'draft', 'groups_knockout', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("ssiiiiiiiiissssssss", $name, $slug, $edition, $teamsCount, $groupsCount, $qualifiers, $bestThirds, $extraRank, $extraCount, $groupRounds, $pointsWin, $pointsDraw, $pointsLoss, $knockoutSeeding, $knockoutLegs, $placementMode, $cover, $now, $now);
    $stmt->execute();
    $tournamentId = (int)$conn->insert_id;

    $teamIds = [];
    $seedTeams = preferred_seed_teams($teamsCount);
    for ($i = 0; $i < $teamsCount; $i++) {
        $teamName = (string)($seedTeams[$i]['name'] ?? ('Equipa ' . ($i + 1)));
        $teamCountry = (string)($seedTeams[$i]['country'] ?? '');
        if ($teamCountry === '') {
            $teamCountry = (string)(default_team_country($teamName) ?? '');
        }
        $teamCountry = $teamCountry !== '' ? $teamCountry : null;
        $teamLogo = auto_team_logo($teamName);
        $stmt = $conn->prepare("INSERT INTO teams (tournament_id, name, country, logo, created_at) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("issss", $tournamentId, $teamName, $teamCountry, $teamLogo, $now);
        $stmt->execute();
        $teamIds[] = (int)$conn->insert_id;
    }

    regenerate_tournament_structure($tournamentId, [
        'groups_count' => $groupsCount,
        'group_rounds' => $groupRounds,
        'placement_mode' => $placementMode,
        'points_win' => $pointsWin,
        'points_draw' => $pointsDraw,
        'points_loss' => $pointsLoss,
        'knockout_seeding' => $knockoutSeeding,
        'knockout_legs' => $knockoutLegs,
    ]);

    return $tournamentId;
}

function regenerate_tournament_structure(int $id, array $payload = []): array {
    $conn = db();
    $t = get_tournament($id);
    if (!$t) return [];

    $fixed = fixed_tournament_format();
    $teamsCount = $fixed['teams_count'];
    $groupsCount = $fixed['groups_count'];
    $placementMode = $fixed['placement_mode'];
    $groupRounds = $fixed['group_rounds'];
    $pointsWin = $fixed['points_win'];
    $pointsDraw = $fixed['points_draw'];
    $pointsLoss = $fixed['points_loss'];
    $knockoutSeeding = $fixed['knockout_seeding'];
    $knockoutLegs = $fixed['knockout_legs'];
    $format = qualifier_breakdown($teamsCount, $groupsCount, $placementMode);
    $qualifiers = $format['qualifiers_per_group'];
    $bestThirds = $format['best_thirds'];
    $extraRank = $format['extra_qualifier_rank'];
    $extraCount = $format['extra_qualifier_count'];
    $placementMode = $format['placement_mode'];

    $teams = get_teams($id);
    $teamIds = array_map(fn($t) => (int)$t['id'], $teams);
    $teamCountryMap = [];
    foreach ($teams as $teamRow) {
        $teamCountryMap[(int)$teamRow['id']] = normalize_country_value((string)($teamRow['country'] ?? ''));
    }

    $stmt = $conn->prepare("DELETE FROM group_teams WHERE group_id IN (SELECT id FROM tournament_groups WHERE tournament_id = ?)");
    $stmt->bind_param("i", $id);
    $stmt->execute();

    $stmt = $conn->prepare("DELETE FROM tournament_groups WHERE tournament_id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();

    $stmt = $conn->prepare("DELETE FROM matches WHERE tournament_id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();

    $groupSize = intdiv($teamsCount, $groupsCount);
    $groupAssignments = array_fill(0, $groupsCount, []);
    $drawPots = !empty($payload['draw_pots']);

    // Build groups by pots: one team from each pot per group.
    for ($pot = 0; $pot < $groupSize; $pot++) {
        $potSlice = array_slice($teamIds, $pot * $groupsCount, $groupsCount);
        if ($drawPots) {
            shuffle($potSlice);
        }
        $assignedWithCountryRule = assign_pot_to_groups_with_rules($potSlice, $groupAssignments, $teamCountryMap, true, $drawPots);
        if ($assignedWithCountryRule !== null) {
            $groupAssignments = $assignedWithCountryRule;
            continue;
        }

        $assignedWithoutCountryRule = assign_pot_to_groups_with_rules($potSlice, $groupAssignments, $teamCountryMap, false, $drawPots);
        if ($assignedWithoutCountryRule !== null) {
            $groupAssignments = $assignedWithoutCountryRule;
            continue;
        }

        foreach ($potSlice as $groupIndex => $teamId) {
            $groupAssignments[$groupIndex % $groupsCount][] = $teamId;
        }
    }

    // Safety fallback for any remaining teams (if counts are uneven).
    $remaining = array_slice($teamIds, $groupSize * $groupsCount);
    foreach ($remaining as $index => $teamId) {
        $groupAssignments[$index % $groupsCount][] = $teamId;
    }

    for ($g = 0; $g < $groupsCount; $g++) {
        $letter = group_letter($g);
        $groupName = "Grupo " . $letter;
        $sortOrder = $g + 1;

        $stmt = $conn->prepare("INSERT INTO tournament_groups (tournament_id, letter, name, sort_order) VALUES (?, ?, ?, ?)");
        $stmt->bind_param("issi", $id, $letter, $groupName, $sortOrder);
        $stmt->execute();
        $groupId = (int)$conn->insert_id;

        $slice = $groupAssignments[$g] ?? [];
        if (!$slice) {
            $slice = array_slice($teamIds, $g * $groupSize, $groupSize);
        }

        foreach ($slice as $teamId) {
            $stmt = $conn->prepare("INSERT INTO group_teams (group_id, team_id) VALUES (?, ?)");
            $stmt->bind_param("ii", $groupId, $teamId);
            $stmt->execute();
        }

        $pairings = combinations($slice);
        for ($leg = 1; $leg <= $groupRounds; $leg++) {
            $matchNo = 1;
            foreach ($pairings as [$homeId, $awayId]) {
                $roundName = 'Jornada ' . $leg;
                $h = $leg === 1 ? $homeId : $awayId;
                $a = $leg === 1 ? $awayId : $homeId;
                $stmt = $conn->prepare("INSERT INTO matches (tournament_id, stage_type, round_name, group_letter, round_order, match_order, home_team_id, away_team_id, played) VALUES (?, 'group', ?, ?, ?, ?, ?, ?, 0)");
                $stmt->bind_param("issiiii", $id, $roundName, $letter, $leg, $matchNo, $h, $a);
                $stmt->execute();
                $matchNo++;
            }
        }
    }

    $stmt = $conn->prepare("UPDATE tournaments SET teams_count=?, groups_count=?, qualifiers_per_group=?, best_thirds=?, extra_qualifier_rank=?, extra_qualifier_count=?, group_rounds=?, points_win=?, points_draw=?, points_loss=?, knockout_seeding=?, knockout_legs=?, placement_mode=?, updated_at=? WHERE id=?");
    $now = date('Y-m-d H:i:s');
    $stmt->bind_param("iiiiiiiiiissssi", $teamsCount, $groupsCount, $qualifiers, $bestThirds, $extraRank, $extraCount, $groupRounds, $pointsWin, $pointsDraw, $pointsLoss, $knockoutSeeding, $knockoutLegs, $placementMode, $now, $id);
    $stmt->execute();

    $updated = get_tournament($id);
    create_knockout_from_seeds($id, $updated);
    assign_knockout_teams($id);
    propagate_knockout($id);
    return $groupAssignments;
}

function calculate_group_table(int $tournamentId, string $letter): array {
    $tournament = get_tournament($tournamentId);
    $pointsWin = (int)($tournament['points_win'] ?? 3);
    $pointsDraw = (int)($tournament['points_draw'] ?? 1);
    $pointsLoss = (int)($tournament['points_loss'] ?? 0);

    $stmt = db()->prepare("SELECT t.id, t.name, t.logo FROM tournament_groups g JOIN group_teams gt ON gt.group_id = g.id JOIN teams t ON t.id = gt.team_id WHERE g.tournament_id = ? AND g.letter = ? ORDER BY t.id ASC");
    $stmt->bind_param("is", $tournamentId, $letter);
    $stmt->execute();
    $teams = fetch_all_assoc($stmt);

    $table = [];
    foreach ($teams as $t) {
        $rawLogo = (is_string($t['logo'] ?? null) && (string)$t['logo'] !== '') ? (string)$t['logo'] : null;
        $teamName = (string)($t['name'] ?? '');
        $resolvedLogo = ($rawLogo !== null && !is_auto_logo($rawLogo))
            ? $rawLogo
            : (auto_team_logo($teamName) ?: $rawLogo);
        $table[(int)$t['id']] = [
            'team_id' => (int)$t['id'],
            'team_name' => $t['name'],
            'logo' => $resolvedLogo,
            'pts' => 0, 'p' => 0, 'w' => 0, 'd' => 0, 'l' => 0, 'gf' => 0, 'ga' => 0, 'gd' => 0
        ];
    }

    $stmt = db()->prepare("SELECT * FROM matches WHERE tournament_id = ? AND stage_type = 'group' AND group_letter = ?");
    $stmt->bind_param("is", $tournamentId, $letter);
    $stmt->execute();
    $matches = fetch_all_assoc($stmt);

    foreach ($matches as $m) {
        if (!(int)$m['played']) continue;
        $home = (int)$m['home_team_id'];
        $away = (int)$m['away_team_id'];
        $hs = (int)$m['home_score'];
        $as = (int)$m['away_score'];

        $table[$home]['p']++; $table[$away]['p']++;
        $table[$home]['gf'] += $hs; $table[$home]['ga'] += $as;
        $table[$away]['gf'] += $as; $table[$away]['ga'] += $hs;

        if ($hs > $as) {
            $table[$home]['w']++; $table[$away]['l']++;
            $table[$home]['pts'] += $pointsWin;
            $table[$away]['pts'] += $pointsLoss;
        } elseif ($hs < $as) {
            $table[$away]['w']++; $table[$home]['l']++;
            $table[$away]['pts'] += $pointsWin;
            $table[$home]['pts'] += $pointsLoss;
        } else {
            $table[$home]['d']++; $table[$away]['d']++;
            $table[$home]['pts'] += $pointsDraw;
            $table[$away]['pts'] += $pointsDraw;
        }
    }

    foreach ($table as &$r) $r['gd'] = $r['gf'] - $r['ga'];
    unset($r);

    $rows = array_values($table);
    usort($rows, function($a, $b) {
        return [$b['pts'], $b['gd'], $b['gf'], strcmp($a['team_name'], $b['team_name'])] <=> [$a['pts'], $a['gd'], $a['gf'], strcmp($b['team_name'], $a['team_name'])];
    });
    return $rows;
}

function group_rankings(int $tournamentId): array {
    $groups = get_groups($tournamentId);
    $rankings = [];
    foreach ($groups as $g) $rankings[$g['letter']] = calculate_group_table($tournamentId, $g['letter']);
    return $rankings;
}

function overall_group_stage_rankings(int $tournamentId): array {
    $tournament = get_tournament($tournamentId);
    $pointsWin = (int)($tournament['points_win'] ?? 3);
    $pointsDraw = (int)($tournament['points_draw'] ?? 1);
    $pointsLoss = (int)($tournament['points_loss'] ?? 0);

    $rankings = group_rankings($tournamentId);
    $rows = [];
    $rowsByTeamId = [];

    foreach ($rankings as $letter => $table) {
        foreach ($table as $index => $row) {
            $row['group_letter'] = $letter;
            $row['group_position'] = $index + 1;
            $rows[] = $row;
            $rowsByTeamId[(int)$row['team_id']] = count($rows) - 1;
        }
    }

    // Keep counting overall statistics during knockout stage.
    $stmt = db()->prepare("SELECT * FROM matches WHERE tournament_id = ? AND stage_type = 'knockout' ORDER BY round_order ASC, match_order ASC");
    $stmt->bind_param("i", $tournamentId);
    $stmt->execute();
    $knockoutMatches = fetch_all_assoc($stmt);

    foreach ($knockoutMatches as $match) {
        if (!(int)($match['played'] ?? 0)) continue;

        $homeId = (int)($match['home_team_id'] ?? 0);
        $awayId = (int)($match['away_team_id'] ?? 0);
        if ($homeId <= 0 || $awayId <= 0) continue;
        if (!isset($rowsByTeamId[$homeId], $rowsByTeamId[$awayId])) continue;
        $homeIndex = (int)$rowsByTeamId[$homeId];
        $awayIndex = (int)$rowsByTeamId[$awayId];

        $homeGoals = (int)($match['home_score'] ?? 0);
        $awayGoals = (int)($match['away_score'] ?? 0);
        $etHome = $match['et_home_score'] !== null ? (int)$match['et_home_score'] : null;
        $etAway = $match['et_away_score'] !== null ? (int)$match['et_away_score'] : null;
        if ($etHome !== null && $etAway !== null) {
            $homeGoals += $etHome;
            $awayGoals += $etAway;
        }

        $rows[$homeIndex]['p']++;
        $rows[$awayIndex]['p']++;
        $rows[$homeIndex]['gf'] += $homeGoals;
        $rows[$homeIndex]['ga'] += $awayGoals;
        $rows[$awayIndex]['gf'] += $awayGoals;
        $rows[$awayIndex]['ga'] += $homeGoals;

        $winnerId = knockout_winner_from_scores($match);
        if ($winnerId === $homeId) {
            $rows[$homeIndex]['w']++;
            $rows[$awayIndex]['l']++;
            $rows[$homeIndex]['pts'] += $pointsWin;
            $rows[$awayIndex]['pts'] += $pointsLoss;
        } elseif ($winnerId === $awayId) {
            $rows[$awayIndex]['w']++;
            $rows[$homeIndex]['l']++;
            $rows[$awayIndex]['pts'] += $pointsWin;
            $rows[$homeIndex]['pts'] += $pointsLoss;
        } else {
            $rows[$homeIndex]['d']++;
            $rows[$awayIndex]['d']++;
            $rows[$homeIndex]['pts'] += $pointsDraw;
            $rows[$awayIndex]['pts'] += $pointsDraw;
        }
    }

    foreach ($rows as &$row) {
        $row['gd'] = (int)$row['gf'] - (int)$row['ga'];
    }
    unset($row);

    usort($rows, function ($a, $b) {
        return [
            $b['pts'],
            $b['gd'],
            $b['gf'],
            strcmp((string)$a['team_name'], (string)$b['team_name']),
        ] <=> [
            $a['pts'],
            $a['gd'],
            $a['gf'],
            strcmp((string)$b['team_name'], (string)$a['team_name']),
        ];
    });

    foreach ($rows as $i => &$row) {
        $row['overall_position'] = $i + 1;
    }
    unset($row);

    return $rows;
}

function get_global_pot_overrides(): array {
    ensure_schema_upgrades();
    $res = db()->query("SELECT club_key, pot FROM global_pot_overrides");
    if (!$res) {
        return [];
    }

    $map = [];
    while ($row = $res->fetch_assoc()) {
        $key = (string)($row['club_key'] ?? '');
        $pot = (int)($row['pot'] ?? 0);
        if ($key !== '' && $pot >= 0 && $pot <= 3) {
            $map[$key] = $pot;
        }
    }

    return $map;
}

function save_global_pot_override(string $teamName, ?string $country, int $pot): void {
    ensure_schema_upgrades();
    $clubKey = global_club_key($teamName, $country);
    if ($clubKey === '') {
        return;
    }

    if ($pot < 0 || $pot > 3) {
        $stmtDelete = db()->prepare("DELETE FROM global_pot_overrides WHERE club_key = ?");
        $stmtDelete->bind_param("s", $clubKey);
        $stmtDelete->execute();
        return;
    }

    $teamName = trim($teamName);
    $country = trim((string)$country);
    $countryForDb = $country !== '' ? $country : null;
    $now = date('Y-m-d H:i:s');

    $stmt = db()->prepare("
        INSERT INTO global_pot_overrides (club_key, team_name, country, pot, updated_at)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            team_name = VALUES(team_name),
            country = VALUES(country),
            pot = VALUES(pot),
            updated_at = VALUES(updated_at)
    ");
    $stmt->bind_param("sssis", $clubKey, $teamName, $countryForDb, $pot, $now);
    $stmt->execute();
}

function overall_rankings_all_tournaments(): array {
    ensure_schema_upgrades();
    $tournaments = get_tournaments();
    if (!$tournaments) {
        return [];
    }

    $global = [];

    foreach ($tournaments as $tournament) {
        $tournamentId = (int)($tournament['id'] ?? 0);
        if ($tournamentId <= 0) {
            continue;
        }

        $teamMap = team_map($tournamentId);
        $rows = overall_group_stage_rankings($tournamentId);

        foreach ($rows as $row) {
            $teamId = (int)($row['team_id'] ?? 0);
            $teamName = trim((string)($row['team_name'] ?? ''));
            if ($teamName === '') {
                continue;
            }

            $countryRaw = trim((string)($teamMap[$teamId]['country'] ?? ''));
            $key = global_club_key($teamName, $countryRaw);
            if ($key === '') {
                $nameNorm = normalize_team_lookup($teamName);
                $key = ($nameNorm !== '' ? $nameNorm : ('team-' . $teamId)) . '|';
            }

            if (!isset($global[$key])) {
                $global[$key] = [
                    'club_key' => $key,
                    'team_name' => $teamName,
                    'country' => $countryRaw,
                    'logo' => $row['logo'] ?? null,
                    'p' => 0,
                    'w' => 0,
                    'd' => 0,
                    'l' => 0,
                    'gf' => 0,
                    'ga' => 0,
                    'gd' => 0,
                    'pts' => 0,
                    'tournament_ids' => [],
                ];
            }

            if (($global[$key]['country'] ?? '') === '' && $countryRaw !== '') {
                $global[$key]['country'] = $countryRaw;
            }
            if ((empty($global[$key]['logo']) || $global[$key]['logo'] === null) && !empty($row['logo'])) {
                $global[$key]['logo'] = $row['logo'];
            }

            $global[$key]['p'] += (int)($row['p'] ?? 0);
            $global[$key]['w'] += (int)($row['w'] ?? 0);
            $global[$key]['d'] += (int)($row['d'] ?? 0);
            $global[$key]['l'] += (int)($row['l'] ?? 0);
            $global[$key]['gf'] += (int)($row['gf'] ?? 0);
            $global[$key]['ga'] += (int)($row['ga'] ?? 0);
            $global[$key]['pts'] += (int)($row['pts'] ?? 0);
            $global[$key]['tournament_ids'][$tournamentId] = true;
        }
    }

    $rows = [];
    foreach ($global as $entry) {
        $entry['gd'] = (int)$entry['gf'] - (int)$entry['ga'];
        $entry['tournaments_count'] = count($entry['tournament_ids']);
        unset($entry['tournament_ids']);
        $rows[] = $entry;
    }

    usort($rows, function (array $a, array $b): int {
        if ((int)$a['pts'] !== (int)$b['pts']) return (int)$b['pts'] <=> (int)$a['pts'];
        if ((int)$a['gd'] !== (int)$b['gd']) return (int)$b['gd'] <=> (int)$a['gd'];
        if ((int)$a['gf'] !== (int)$b['gf']) return (int)$b['gf'] <=> (int)$a['gf'];
        if ((int)$a['w'] !== (int)$b['w']) return (int)$b['w'] <=> (int)$a['w'];
        return strcmp((string)$a['team_name'], (string)$b['team_name']);
    });

    foreach ($rows as $index => &$entry) {
        $entry['overall_position'] = $index + 1;
    }
    unset($entry);

    return $rows;
}

function assign_knockout_teams(int $tournamentId): void {
    $tournament = get_tournament($tournamentId);
    if (!$tournament) return;

    $rankings = group_rankings($tournamentId);
    $seedMap = [];

    foreach ($rankings as $letter => $table) {
        foreach ($table as $idx => $row) {
            $seedMap[($idx + 1) . $letter] = (int)$row['team_id'];
        }
    }

    $extraRank = (int)($tournament['extra_qualifier_rank'] ?? 0);
    $extraCount = (int)($tournament['extra_qualifier_count'] ?? 0);
    if ($extraRank > 0 && $extraCount > 0) {
        $extras = [];
        foreach ($rankings as $letter => $table) {
            $index = $extraRank - 1;
            if (isset($table[$index])) $extras[] = $table[$index] + ['seed' => $extraRank . $letter];
        }
        usort($extras, fn($a, $b) => [$b['pts'], $b['gd'], $b['gf']] <=> [$a['pts'], $a['gd'], $a['gf']]);
        $extras = array_slice($extras, 0, $extraCount);
        foreach ($extras as $i => $row) {
            $seedMap[$extraRank . chr(65 + $i) . '*'] = (int)$row['team_id'];
        }
    }

    $stmt = db()->prepare("SELECT id, seed_home, seed_away FROM matches WHERE tournament_id = ? AND stage_type = 'knockout' AND round_order = 1 ORDER BY match_order ASC");
    $stmt->bind_param("i", $tournamentId);
    $stmt->execute();
    $matches = fetch_all_assoc($stmt);

    foreach ($matches as $m) {
        $homeId = $seedMap[$m['seed_home']] ?? null;
        $awayId = $seedMap[$m['seed_away']] ?? null;
        $stmt2 = db()->prepare("UPDATE matches SET home_team_id = ?, away_team_id = ? WHERE id = ?");
        $stmt2->bind_param("iii", $homeId, $awayId, $m['id']);
        $stmt2->execute();
    }
}

function knockout_winner_from_scores(array $match): ?int {
    if (!(int)($match['played'] ?? 0)) {
        return null;
    }

    $homeId = (int)($match['home_team_id'] ?? 0);
    $awayId = (int)($match['away_team_id'] ?? 0);
    if ($homeId <= 0 || $awayId <= 0) {
        return null;
    }

    $homeScore = $match['home_score'] !== null ? (int)$match['home_score'] : null;
    $awayScore = $match['away_score'] !== null ? (int)$match['away_score'] : null;
    if ($homeScore === null || $awayScore === null) {
        return null;
    }

    if ($homeScore > $awayScore) return $homeId;
    if ($awayScore > $homeScore) return $awayId;

    $etHome = $match['et_home_score'] !== null ? (int)$match['et_home_score'] : null;
    $etAway = $match['et_away_score'] !== null ? (int)$match['et_away_score'] : null;
    if ($etHome !== null && $etAway !== null) {
        if ($etHome > $etAway) return $homeId;
        if ($etAway > $etHome) return $awayId;
    }

    $penHome = $match['pen_home_score'] !== null ? (int)$match['pen_home_score'] : null;
    $penAway = $match['pen_away_score'] !== null ? (int)$match['pen_away_score'] : null;
    if ($penHome !== null && $penAway !== null) {
        if ($penHome > $penAway) return $homeId;
        if ($penAway > $penHome) return $awayId;
    }

    return null;
}

function propagate_knockout(int $tournamentId): void {
    $rounds = get_knockout_rounds($tournamentId);

    foreach ($rounds as $i => $round) {
        foreach ($round['matches'] as $m) {
            $winnerId = knockout_winner_from_scores($m);
            $stmt = db()->prepare("UPDATE matches SET winner_team_id = ? WHERE id = ?");
            $stmt->bind_param("ii", $winnerId, $m['id']);
            $stmt->execute();
        }

        if ($i < count($rounds) - 1) {
            $winners = [];
            $stmt = db()->prepare("SELECT winner_team_id FROM matches WHERE tournament_id = ? AND stage_type = 'knockout' AND round_order = ? ORDER BY match_order ASC");
            $roundOrder = (int)$round['round_order'];
            $stmt->bind_param("ii", $tournamentId, $roundOrder);
            $stmt->execute();
            foreach (fetch_all_assoc($stmt) as $r) $winners[] = $r['winner_team_id'] ? (int)$r['winner_team_id'] : null;

            $stmt2 = db()->prepare("SELECT id FROM matches WHERE tournament_id = ? AND stage_type = 'knockout' AND round_order = ? ORDER BY match_order ASC");
            $nextOrder = (int)$rounds[$i + 1]['round_order'];
            $stmt2->bind_param("ii", $tournamentId, $nextOrder);
            $stmt2->execute();
            $nextMatches = fetch_all_assoc($stmt2);

            $idx = 0;
            foreach ($nextMatches as $nm) {
                $homeId = $winners[$idx] ?? null; $idx++;
                $awayId = $winners[$idx] ?? null; $idx++;
                $stmt3 = db()->prepare("UPDATE matches SET home_team_id = ?, away_team_id = ? WHERE id = ?");
                $stmt3->bind_param("iii", $homeId, $awayId, $nm['id']);
                $stmt3->execute();
            }
        }
    }
}

function champion_name(int $tournamentId): ?string {
    $stmt = db()->prepare("SELECT winner_team_id FROM matches WHERE tournament_id = ? AND stage_type = 'knockout' ORDER BY round_order DESC, match_order ASC LIMIT 1");
    $stmt->bind_param("i", $tournamentId);
    $stmt->execute();
    $row = fetch_one_assoc($stmt);
    if (!$row || empty($row['winner_team_id'])) return null;

    $stmt2 = db()->prepare("SELECT name FROM teams WHERE id = ?");
    $stmt2->bind_param("i", $row['winner_team_id']);
    $stmt2->execute();
    $team = fetch_one_assoc($stmt2);
    return $team['name'] ?? null;
}

function final_pair_names(int $tournamentId): ?array {
    $stmt = db()->prepare("
        SELECT home_team_id, away_team_id, winner_team_id, played
        FROM matches
        WHERE tournament_id = ? AND stage_type = 'knockout'
        ORDER BY round_order DESC, match_order ASC
        LIMIT 1
    ");
    $stmt->bind_param("i", $tournamentId);
    $stmt->execute();
    $final = fetch_one_assoc($stmt);
    if (!$final || !(int)$final['played']) {
        return null;
    }

    $homeId = (int)($final['home_team_id'] ?? 0);
    $awayId = (int)($final['away_team_id'] ?? 0);
    $winnerId = (int)($final['winner_team_id'] ?? 0);
    if (!$homeId || !$awayId || !$winnerId) {
        return null;
    }

    $teamMap = team_map($tournamentId);
    $finalistId = $winnerId === $homeId ? $awayId : $homeId;

    return [
        'winner_name' => $teamMap[$winnerId]['name'] ?? null,
        'finalist_name' => $teamMap[$finalistId]['name'] ?? null,
    ];
}

function sync_tournament_champion_history(int $tournamentId): void {
    ensure_schema_upgrades();
    $tournament = get_tournament($tournamentId);
    if (!$tournament) {
        return;
    }

    $finalPair = final_pair_names($tournamentId);
    if ($finalPair === null || empty($finalPair['winner_name']) || empty($finalPair['finalist_name'])) {
        return;
    }

    $now = date('Y-m-d H:i:s');
    $stmt = db()->prepare("
        INSERT INTO winner_history (tournament_label, edition_number, winner_name, finalist_name, source_tournament_id, created_at)
        VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            tournament_label = VALUES(tournament_label),
            edition_number = VALUES(edition_number),
            winner_name = VALUES(winner_name),
            finalist_name = VALUES(finalist_name),
            created_at = VALUES(created_at)
    ");
    $label = $tournament['name'];
    $edition = (int)($tournament['edition_number'] ?? 1);
    $winner = $finalPair['winner_name'];
    $finalist = $finalPair['finalist_name'];
    $stmt->bind_param("sissis", $label, $edition, $winner, $finalist, $tournamentId, $now);
    $stmt->execute();
}

function update_match_score(
    int $matchId,
    ?int $home,
    ?int $away,
    ?int $etHome = null,
    ?int $etAway = null,
    ?int $penHome = null,
    ?int $penAway = null
): void {
    $stmt2 = db()->prepare("SELECT tournament_id, stage_type FROM matches WHERE id = ?");
    $stmt2->bind_param("i", $matchId);
    $stmt2->execute();
    $row = fetch_one_assoc($stmt2);
    if (!$row) {
        return;
    }

    $isKnockout = (string)($row['stage_type'] ?? '') === 'knockout';
    $played = ($home !== null && $away !== null) ? 1 : 0;
    if (!$isKnockout || !$played) {
        $etHome = null;
        $etAway = null;
        $penHome = null;
        $penAway = null;
    } else {
        if ($home !== $away) {
            $etHome = null;
            $etAway = null;
            $penHome = null;
            $penAway = null;
        }
        if (($etHome === null) xor ($etAway === null)) {
            $etHome = null;
            $etAway = null;
        }
        if (($penHome === null) xor ($penAway === null)) {
            $penHome = null;
            $penAway = null;
        }
        if ($etHome !== null && $etAway !== null && $etHome !== $etAway) {
            $penHome = null;
            $penAway = null;
        }
    }

    $stmt = db()->prepare("UPDATE matches SET home_score = ?, away_score = ?, et_home_score = ?, et_away_score = ?, pen_home_score = ?, pen_away_score = ?, played = ? WHERE id = ?");
    $stmt->bind_param("iiiiiiii", $home, $away, $etHome, $etAway, $penHome, $penAway, $played, $matchId);
    $stmt->execute();

    if ($row) {
        assign_knockout_teams((int)$row['tournament_id']);
        propagate_knockout((int)$row['tournament_id']);
        sync_tournament_champion_history((int)$row['tournament_id']);
        $now = date('Y-m-d H:i:s');
        $stmt3 = db()->prepare("UPDATE tournaments SET updated_at = ? WHERE id = ?");
        $stmt3->bind_param("si", $now, $row['tournament_id']);
        $stmt3->execute();
    }
}

function update_tournament_settings(int $id, array $payload): void {
    regenerate_tournament_structure($id, $payload);
}

function nav_active(string $tab, string $current): string {
    return $tab === $current ? 'active' : '';
}
