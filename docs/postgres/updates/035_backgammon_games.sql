CREATE TABLE backgammon_games (
    id bigserial PRIMARY KEY,
    public_id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    status text NOT NULL DEFAULT 'waiting'
        CHECK (status IN ('waiting', 'active', 'finished')),
    state jsonb,
    state_version integer NOT NULL DEFAULT 0 CHECK (state_version >= 0),
    winner_color text CHECK (winner_color IN ('white', 'black')),
    termination text CHECK (termination IN ('borne_off', 'resigned')),
    win_type text CHECK (win_type IN ('single', 'gammon', 'backgammon')),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    finished_at timestamptz
);

CREATE TABLE backgammon_game_players (
    id bigserial PRIMARY KEY,
    game_id bigint NOT NULL REFERENCES backgammon_games(id) ON DELETE CASCADE,
    color text NOT NULL CHECK (color IN ('white', 'black')),
    user_id uuid REFERENCES users(id) ON DELETE SET NULL,
    guest_profile_id uuid REFERENCES chess_guest_profiles(id) ON DELETE SET NULL,
    display_name text NOT NULL DEFAULT '',
    recovery_token_hash char(64) UNIQUE,
    joined_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (game_id, color)
);

CREATE TABLE backgammon_game_links (
    id bigserial PRIMARY KEY,
    game_id bigint NOT NULL REFERENCES backgammon_games(id) ON DELETE CASCADE,
    token_hash char(64) NOT NULL UNIQUE,
    seat_color text CHECK (seat_color IN ('white', 'black')),
    created_by_player_id bigint REFERENCES backgammon_game_players(id) ON DELETE SET NULL,
    claimed_by_player_id bigint REFERENCES backgammon_game_players(id) ON DELETE SET NULL,
    claimed_at timestamptz,
    expires_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE backgammon_game_turns (
    id bigserial PRIMARY KEY,
    game_id bigint NOT NULL REFERENCES backgammon_games(id) ON DELETE CASCADE,
    turn_number integer NOT NULL CHECK (turn_number > 0),
    color text NOT NULL CHECK (color IN ('white', 'black')),
    turn jsonb NOT NULL,
    played_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (game_id, turn_number)
);

CREATE INDEX backgammon_game_players_user_idx
    ON backgammon_game_players (user_id);
CREATE INDEX backgammon_game_players_guest_idx
    ON backgammon_game_players (guest_profile_id);
CREATE INDEX backgammon_game_links_game_idx
    ON backgammon_game_links (game_id);
CREATE INDEX backgammon_games_status_updated_idx
    ON backgammon_games (status, updated_at);
