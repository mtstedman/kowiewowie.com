CREATE TABLE checkers_games (
    id bigserial PRIMARY KEY,
    public_id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    status text NOT NULL DEFAULT 'waiting'
        CHECK (status IN ('waiting', 'active', 'finished')),
    state jsonb NOT NULL,
    state_version integer NOT NULL DEFAULT 0 CHECK (state_version >= 0),
    winner_color text CHECK (winner_color IN ('black', 'red')),
    termination text
        CHECK (termination IN ('no_pieces', 'no_moves', 'resignation', 'no_progress')),
    black_clock_ms bigint NOT NULL DEFAULT 0 CHECK (black_clock_ms >= 0),
    red_clock_ms bigint NOT NULL DEFAULT 0 CHECK (red_clock_ms >= 0),
    clock_turn_started_at timestamptz,
    takeback_color text CHECK (takeback_color IN ('black', 'red')),
    takeback_requested_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    finished_at timestamptz
);

CREATE TABLE checkers_game_players (
    id bigserial PRIMARY KEY,
    game_id bigint NOT NULL REFERENCES checkers_games(id) ON DELETE CASCADE,
    color text NOT NULL CHECK (color IN ('black', 'red')),
    user_id uuid REFERENCES users(id) ON DELETE SET NULL,
    guest_profile_id uuid REFERENCES chess_guest_profiles(id) ON DELETE SET NULL,
    display_name text NOT NULL DEFAULT '',
    recovery_token_hash char(64) UNIQUE,
    joined_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (game_id, color)
);

CREATE TABLE checkers_game_links (
    id bigserial PRIMARY KEY,
    game_id bigint NOT NULL REFERENCES checkers_games(id) ON DELETE CASCADE,
    token_hash char(64) NOT NULL UNIQUE,
    link_type text NOT NULL DEFAULT 'play' CHECK (link_type IN ('play', 'spectate')),
    seat_color text CHECK (seat_color IN ('black', 'red')),
    created_by_player_id bigint REFERENCES checkers_game_players(id) ON DELETE SET NULL,
    claimed_by_player_id bigint REFERENCES checkers_game_players(id) ON DELETE SET NULL,
    claimed_at timestamptz,
    expires_at timestamptz,
    revoked_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE checkers_game_moves (
    id bigserial PRIMARY KEY,
    game_id bigint NOT NULL REFERENCES checkers_games(id) ON DELETE CASCADE,
    ply integer NOT NULL CHECK (ply > 0),
    color text NOT NULL CHECK (color IN ('black', 'red')),
    move jsonb NOT NULL,
    state_before jsonb NOT NULL,
    played_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (game_id, ply)
);

CREATE INDEX checkers_game_players_user_idx
    ON checkers_game_players (user_id);
CREATE INDEX checkers_game_players_guest_idx
    ON checkers_game_players (guest_profile_id);
CREATE INDEX checkers_game_links_game_idx
    ON checkers_game_links (game_id);
CREATE INDEX checkers_games_status_updated_idx
    ON checkers_games (status, updated_at);
