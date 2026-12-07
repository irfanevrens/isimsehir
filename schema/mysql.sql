CREATE TABLE IF NOT EXISTS rooms (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(8) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'lobby',
    round_number INT UNSIGNED NOT NULL DEFAULT 0,
    letter VARCHAR(4) NULL,
    round_ends_at BIGINT NULL,
    stopped_by_player_id BIGINT UNSIGNED NULL,
    used_letters VARCHAR(128) NOT NULL DEFAULT '',
    created_at BIGINT NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY rooms_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS players (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    room_id BIGINT UNSIGNED NOT NULL,
    display_name VARCHAR(24) NOT NULL,
    token CHAR(32) NOT NULL,
    is_host TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    joined_at BIGINT NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY players_token_unique (token),
    KEY players_room_idx (room_id),
    CONSTRAINT players_room_fk FOREIGN KEY (room_id) REFERENCES rooms (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS rounds (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    room_id BIGINT UNSIGNED NOT NULL,
    round_number INT UNSIGNED NOT NULL,
    letter VARCHAR(4) NOT NULL,
    ends_at BIGINT NULL,
    stopped_by_player_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY rounds_room_round_unique (room_id, round_number),
    CONSTRAINT rounds_room_fk FOREIGN KEY (room_id) REFERENCES rooms (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS answers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    room_id BIGINT UNSIGNED NOT NULL,
    player_id BIGINT UNSIGNED NOT NULL,
    round_number INT UNSIGNED NOT NULL,
    category VARCHAR(16) NOT NULL,
    value VARCHAR(40) NOT NULL DEFAULT '',
    is_invalid TINYINT(1) NOT NULL DEFAULT 0,
    updated_at BIGINT NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY answers_player_round_category_unique (player_id, round_number, category),
    KEY answers_room_round_idx (room_id, round_number),
    CONSTRAINT answers_room_fk FOREIGN KEY (room_id) REFERENCES rooms (id),
    CONSTRAINT answers_player_fk FOREIGN KEY (player_id) REFERENCES players (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS round_ready (
    room_id BIGINT UNSIGNED NOT NULL,
    round_number INT UNSIGNED NOT NULL,
    player_id BIGINT UNSIGNED NOT NULL,
    finished_at BIGINT NOT NULL,
    PRIMARY KEY (room_id, round_number, player_id),
    CONSTRAINT round_ready_room_fk FOREIGN KEY (room_id) REFERENCES rooms (id),
    CONSTRAINT round_ready_player_fk FOREIGN KEY (player_id) REFERENCES players (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
