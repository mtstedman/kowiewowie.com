CREATE TABLE mahjong_games (
    id bigserial PRIMARY KEY,
    public_id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    status text NOT NULL DEFAULT 'waiting'
        CHECK (status IN ('waiting', 'active', 'finished')),
    state jsonb,
    state_version integer NOT NULL DEFAULT 0 CHECK (state_version >= 0),
    winner_seat text CHECK (winner_seat IN ('east', 'south', 'west', 'north')),
    termination text,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    started_at timestamptz,
    finished_at timestamptz
);

CREATE TABLE mahjong_game_players (
    id bigserial PRIMARY KEY,
    game_id bigint NOT NULL REFERENCES mahjong_games(id) ON DELETE CASCADE,
    seat text NOT NULL CHECK (seat IN ('east', 'south', 'west', 'north')),
    user_id uuid REFERENCES users(id) ON DELETE SET NULL,
    guest_profile_id uuid REFERENCES chess_guest_profiles(id) ON DELETE SET NULL,
    display_name text NOT NULL DEFAULT '',
    recovery_token_hash char(64) UNIQUE,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (game_id, seat)
);

CREATE TABLE mahjong_game_links (
    id bigserial PRIMARY KEY,
    game_id bigint NOT NULL REFERENCES mahjong_games(id) ON DELETE CASCADE,
    token_hash char(64) NOT NULL UNIQUE,
    purpose text NOT NULL CHECK (purpose = 'play'),
    created_by_player_id bigint REFERENCES mahjong_game_players(id) ON DELETE SET NULL,
    expires_at timestamptz,
    revoked_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE mahjong_game_moves (
    id bigserial PRIMARY KEY,
    game_id bigint NOT NULL REFERENCES mahjong_games(id) ON DELETE CASCADE,
    move_number integer NOT NULL,
    seat text NOT NULL CHECK (seat IN ('east', 'south', 'west', 'north')),
    action jsonb NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (game_id, move_number)
);

CREATE INDEX mahjong_game_players_user_idx
    ON mahjong_game_players (user_id);
CREATE INDEX mahjong_game_players_guest_idx
    ON mahjong_game_players (guest_profile_id);
CREATE INDEX mahjong_game_links_game_idx
    ON mahjong_game_links (game_id);
CREATE INDEX mahjong_games_status_updated_idx
    ON mahjong_games (status, updated_at);
