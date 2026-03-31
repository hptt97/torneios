
CREATE TABLE IF NOT EXISTS admins (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(80) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL
);

CREATE TABLE IF NOT EXISTS tournaments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    slug VARCHAR(180) NOT NULL UNIQUE,
    sport VARCHAR(60) NOT NULL DEFAULT 'Futebol',
    team_count INT NOT NULL,
    group_count INT NOT NULL,
    teams_per_group INT NOT NULL,
    knockout_size INT NOT NULL,
    public_token VARCHAR(64) NOT NULL UNIQUE,
    cover_image VARCHAR(255) NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'draft',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS teams (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tournament_id INT NOT NULL,
    name VARCHAR(120) NOT NULL,
    logo_path VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tournament_id) REFERENCES tournaments(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS groups (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tournament_id INT NOT NULL,
    name VARCHAR(10) NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    FOREIGN KEY (tournament_id) REFERENCES tournaments(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS group_teams (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tournament_id INT NOT NULL,
    group_id INT NOT NULL,
    team_id INT NOT NULL,
    seed_no INT NOT NULL DEFAULT 0,
    FOREIGN KEY (tournament_id) REFERENCES tournaments(id) ON DELETE CASCADE,
    FOREIGN KEY (group_id) REFERENCES groups(id) ON DELETE CASCADE,
    FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS matches (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tournament_id INT NOT NULL,
    phase_type VARCHAR(20) NOT NULL,
    phase_name VARCHAR(40) NOT NULL,
    round_name VARCHAR(40) NULL,
    group_id INT NULL,
    bracket_slot INT NULL,
    home_team_id INT NULL,
    away_team_id INT NULL,
    home_score INT NULL,
    away_score INT NULL,
    winner_team_id INT NULL,
    played_at DATETIME NULL,
    leg_no INT NOT NULL DEFAULT 1,
    position_order INT NOT NULL DEFAULT 0,
    notes VARCHAR(255) NULL,
    FOREIGN KEY (tournament_id) REFERENCES tournaments(id) ON DELETE CASCADE,
    FOREIGN KEY (group_id) REFERENCES groups(id) ON DELETE SET NULL
);
