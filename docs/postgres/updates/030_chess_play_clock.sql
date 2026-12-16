ALTER TABLE chess_games
    ADD COLUMN white_clock_ms bigint NOT NULL DEFAULT 0 CHECK (white_clock_ms >= 0),
    ADD COLUMN black_clock_ms bigint NOT NULL DEFAULT 0 CHECK (black_clock_ms >= 0),
    ADD COLUMN clock_turn_started_at timestamptz NULL;
