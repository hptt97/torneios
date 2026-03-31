CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(100) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL
);

CREATE TABLE IF NOT EXISTS tournaments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(255) NOT NULL,
  slug VARCHAR(255) NOT NULL UNIQUE,
  status VARCHAR(30) NOT NULL DEFAULT 'draft',
  format_type VARCHAR(50) NOT NULL DEFAULT 'groups_knockout',
  edition_number INT NOT NULL DEFAULT 1,
  teams_count INT NOT NULL,
  groups_count INT NOT NULL,
  qualifiers_per_group INT NOT NULL DEFAULT 2,
  best_thirds INT NOT NULL DEFAULT 0,
  extra_qualifier_rank INT NOT NULL DEFAULT 0,
  extra_qualifier_count INT NOT NULL DEFAULT 0,
  group_rounds INT NOT NULL DEFAULT 1,
  points_win INT NOT NULL DEFAULT 3,
  points_draw INT NOT NULL DEFAULT 1,
  points_loss INT NOT NULL DEFAULT 0,
  knockout_seeding VARCHAR(30) NOT NULL DEFAULT 'seeded',
  knockout_legs INT NOT NULL DEFAULT 1,
  placement_mode VARCHAR(30) NOT NULL DEFAULT 'top2',
  cover_image VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL
);

CREATE TABLE IF NOT EXISTS teams (
  id INT AUTO_INCREMENT PRIMARY KEY,
  tournament_id INT NOT NULL,
  name VARCHAR(255) NOT NULL,
  country VARCHAR(120) NULL,
  logo VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (tournament_id) REFERENCES tournaments(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS tournament_groups (
  id INT AUTO_INCREMENT PRIMARY KEY,
  tournament_id INT NOT NULL,
  letter CHAR(1) NOT NULL,
  name VARCHAR(50) NOT NULL,
  sort_order INT NOT NULL,
  FOREIGN KEY (tournament_id) REFERENCES tournaments(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS group_teams (
  id INT AUTO_INCREMENT PRIMARY KEY,
  group_id INT NOT NULL,
  team_id INT NOT NULL,
  FOREIGN KEY (group_id) REFERENCES tournament_groups(id) ON DELETE CASCADE,
  FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS matches (
  id INT AUTO_INCREMENT PRIMARY KEY,
  tournament_id INT NOT NULL,
  stage_type VARCHAR(30) NOT NULL,
  round_name VARCHAR(100) NOT NULL,
  group_letter CHAR(1) NULL,
  round_order INT NOT NULL DEFAULT 1,
  match_order INT NOT NULL DEFAULT 1,
  home_team_id INT NULL,
  away_team_id INT NULL,
  home_score INT NULL,
  away_score INT NULL,
  et_home_score INT NULL,
  et_away_score INT NULL,
  pen_home_score INT NULL,
  pen_away_score INT NULL,
  played TINYINT(1) NOT NULL DEFAULT 0,
  winner_team_id INT NULL,
  seed_home VARCHAR(30) NULL,
  seed_away VARCHAR(30) NULL,
  FOREIGN KEY (tournament_id) REFERENCES tournaments(id) ON DELETE CASCADE,
  FOREIGN KEY (home_team_id) REFERENCES teams(id) ON DELETE SET NULL,
  FOREIGN KEY (away_team_id) REFERENCES teams(id) ON DELETE SET NULL,
  FOREIGN KEY (winner_team_id) REFERENCES teams(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS winner_history (
  id INT AUTO_INCREMENT PRIMARY KEY,
  tournament_label VARCHAR(255) NOT NULL,
  edition_number INT NOT NULL DEFAULT 1,
  winner_name VARCHAR(255) NOT NULL,
  finalist_name VARCHAR(255) NOT NULL,
  source_tournament_id INT NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uniq_source_tournament (source_tournament_id),
  FOREIGN KEY (source_tournament_id) REFERENCES tournaments(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS global_pot_overrides (
  id INT AUTO_INCREMENT PRIMARY KEY,
  club_key VARCHAR(255) NOT NULL UNIQUE,
  team_name VARCHAR(255) NOT NULL,
  country VARCHAR(120) NULL,
  pot TINYINT NOT NULL,
  updated_at DATETIME NOT NULL
);

INSERT IGNORE INTO users (id, username, password) VALUES (1, 'admin', 'admin123');
