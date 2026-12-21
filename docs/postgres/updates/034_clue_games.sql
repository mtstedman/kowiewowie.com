CREATE TABLE clue_games (
    id bigserial PRIMARY KEY,
    public_id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    status text NOT NULL DEFAULT 'waiting'
        CHECK (status IN ('waiting', 'active', 'finished', 'abandoned')),
    max_players integer NOT NULL CHECK (max_players BETWEEN 3 AND 6),
    state jsonb,
    state_version integer NOT NULL DEFAULT 0 CHECK (state_version >= 0),
    winner_seat integer CHECK (winner_seat BETWEEN 1 AND 6),
    termination text CHECK (termination IN ('solved', 'last_detective')),
    started_at timestamptz,
    finished_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE clue_game_players (
    id bigserial PRIMARY KEY,
    game_id bigint NOT NULL REFERENCES clue_games(id) ON DELETE CASCADE,
    seat_number integer NOT NULL CHECK (seat_number BETWEEN 1 AND 6),
    suspect text NOT NULL
        CHECK (suspect IN ('scarlett', 'mustard', 'white', 'green', 'peacock', 'plum')),
    user_id uuid REFERENCES users(id) ON DELETE SET NULL,
    guest_profile_id uuid REFERENCES chess_guest_profiles(id) ON DELETE SET NULL,
    display_name text NOT NULL
        CHECK (char_length(btrim(display_name)) BETWEEN 1 AND 40),
    recovery_token_hash char(64) UNIQUE,
    joined_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (game_id, seat_number),
    UNIQUE (game_id, suspect),
    UNIQUE (game_id, user_id),
    UNIQUE (game_id, guest_profile_id)
);

CREATE TABLE clue_game_links (
    id bigserial PRIMARY KEY,
    game_id bigint NOT NULL REFERENCES clue_games(id) ON DELETE CASCADE,
    token_hash char(64) NOT NULL UNIQUE,
    created_by_player_id bigint REFERENCES clue_game_players(id) ON DELETE SET NULL,
    expires_at timestamptz,
    revoked_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX clue_game_players_user_idx
    ON clue_game_players (user_id);
CREATE INDEX clue_game_players_guest_idx
    ON clue_game_players (guest_profile_id);
CREATE INDEX clue_game_links_game_idx
    ON clue_game_links (game_id);
CREATE INDEX clue_games_status_updated_idx
    ON clue_games (status, updated_at);
