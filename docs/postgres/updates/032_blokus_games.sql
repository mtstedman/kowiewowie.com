CREATE TABLE blokus_games (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    public_id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    status text NOT NULL DEFAULT 'waiting'
        CHECK (status IN ('waiting', 'active', 'finished')),
    state jsonb NOT NULL,
    state_version integer NOT NULL DEFAULT 0 CHECK (state_version >= 0),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    started_at timestamptz,
    finished_at timestamptz
);

CREATE TABLE blokus_game_players (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    game_id uuid NOT NULL REFERENCES blokus_games(id) ON DELETE CASCADE,
    color text NOT NULL CHECK (color IN ('blue', 'yellow', 'red', 'green')),
    user_id uuid REFERENCES users(id) ON DELETE SET NULL,
    guest_profile_id uuid REFERENCES chess_guest_profiles(id) ON DELETE SET NULL,
    display_name text NOT NULL
        CHECK (char_length(btrim(display_name)) BETWEEN 1 AND 40),
    rejoin_token_hash text UNIQUE
        CHECK (rejoin_token_hash IS NULL OR rejoin_token_hash ~ '^[a-f0-9]{64}$'),
    joined_at timestamptz NOT NULL DEFAULT now(),
    CHECK (num_nonnulls(user_id, guest_profile_id) <= 1),
    UNIQUE (game_id, color),
    UNIQUE (game_id, user_id),
    UNIQUE (game_id, guest_profile_id)
);

CREATE TABLE blokus_game_links (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    game_id uuid NOT NULL REFERENCES blokus_games(id) ON DELETE CASCADE,
    token_hash text NOT NULL UNIQUE
        CHECK (token_hash ~ '^[a-f0-9]{64}$'),
    purpose text NOT NULL CHECK (purpose IN ('play', 'spectate')),
    created_at timestamptz NOT NULL DEFAULT now(),
    expires_at timestamptz,
    revoked_at timestamptz,
    CHECK (expires_at IS NULL OR expires_at > created_at),
    CHECK (revoked_at IS NULL OR revoked_at >= created_at)
);

CREATE TABLE blokus_game_moves (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    game_id uuid NOT NULL REFERENCES blokus_games(id) ON DELETE CASCADE,
    turn integer NOT NULL CHECK (turn >= 0),
    color text NOT NULL CHECK (color IN ('blue', 'yellow', 'red', 'green')),
    placement jsonb NOT NULL,
    state_before jsonb NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (game_id, turn)
);

CREATE INDEX blokus_games_status_updated_idx
    ON blokus_games (status, updated_at);
CREATE INDEX blokus_game_players_game_idx
    ON blokus_game_players (game_id);
CREATE INDEX blokus_game_players_user_idx
    ON blokus_game_players (user_id)
    WHERE user_id IS NOT NULL;
CREATE INDEX blokus_game_players_guest_idx
    ON blokus_game_players (guest_profile_id)
    WHERE guest_profile_id IS NOT NULL;
CREATE INDEX blokus_game_links_game_idx
    ON blokus_game_links (game_id, created_at DESC);
