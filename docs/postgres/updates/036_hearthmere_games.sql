CREATE TABLE hearthmere_games (
    id bigserial PRIMARY KEY,
    public_id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    status text NOT NULL DEFAULT 'waiting'
        CHECK (status IN ('waiting', 'active', 'finished', 'abandoned')),
    max_players integer NOT NULL CHECK (max_players BETWEEN 2 AND 4),
    state jsonb,
    state_version integer NOT NULL DEFAULT 0 CHECK (state_version >= 0),
    host_player_id bigint,
    started_at timestamptz,
    finished_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE hearthmere_game_players (
    id bigserial PRIMARY KEY,
    game_id bigint NOT NULL REFERENCES hearthmere_games(id) ON DELETE CASCADE,
    seat_number integer NOT NULL CHECK (seat_number BETWEEN 0 AND 3),
    user_id uuid REFERENCES users(id) ON DELETE SET NULL,
    guest_profile_id uuid REFERENCES chess_guest_profiles(id) ON DELETE SET NULL,
    display_name text NOT NULL
        CHECK (char_length(btrim(display_name)) BETWEEN 1 AND 40),
    rejoin_token_hash char(64) UNIQUE,
    joined_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK (num_nonnulls(user_id, guest_profile_id) <= 1),
    UNIQUE (game_id, seat_number),
    UNIQUE (game_id, id),
    UNIQUE (game_id, user_id),
    UNIQUE (game_id, guest_profile_id)
);

ALTER TABLE hearthmere_games
    ADD CONSTRAINT hearthmere_games_host_player_fk
    FOREIGN KEY (id, host_player_id)
    REFERENCES hearthmere_game_players(game_id, id)
    DEFERRABLE INITIALLY DEFERRED;

CREATE TABLE hearthmere_game_links (
    id bigserial PRIMARY KEY,
    game_id bigint NOT NULL REFERENCES hearthmere_games(id) ON DELETE CASCADE,
    token_hash char(64) NOT NULL UNIQUE,
    expires_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX hearthmere_game_players_user_idx
    ON hearthmere_game_players (user_id);
CREATE INDEX hearthmere_game_players_guest_idx
    ON hearthmere_game_players (guest_profile_id);
CREATE INDEX hearthmere_game_links_game_idx
    ON hearthmere_game_links (game_id);
CREATE INDEX hearthmere_games_status_updated_idx
    ON hearthmere_games (status, updated_at);
