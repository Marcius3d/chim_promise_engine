-- CHIM - Promise Engine 0.5 for CHIM: promises, initiatives, deaths and the diagnostics log.
-- Runs in the plugin's own schema (plugin_chim_promise_engine), so plain names land there.
-- Tables do not follow saves: every row carries its playthrough and game time, and save.loaded forgets
-- what a loaded save made untrue.

-- status: offered (waiting for the player's answer), open, kept, declined, expired, cancelled, impossible, lapsed
-- kind: place (kept on arrival), kill (kept when the target dies by the group's hand), free (closed by hand)
CREATE TABLE promises (
    id BIGSERIAL PRIMARY KEY,
    playthrough_id TEXT NOT NULL,
    npc TEXT NOT NULL,
    npc_id INTEGER NOT NULL DEFAULT 0,
    initiative_id BIGINT NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'offered',
    lens TEXT NOT NULL DEFAULT '',
    kind TEXT NOT NULL DEFAULT 'free',
    title TEXT NOT NULL DEFAULT '',
    place TEXT NOT NULL DEFAULT '',
    target TEXT NOT NULL DEFAULT '',
    is_unique BOOLEAN NOT NULL DEFAULT FALSE,
    subject TEXT NOT NULL DEFAULT '',
    close_reason TEXT NOT NULL DEFAULT '',
    offer_text TEXT NOT NULL DEFAULT '',
    player_answer TEXT NOT NULL DEFAULT '',
    reaction_text TEXT NOT NULL DEFAULT '',
    reaction_turn_id TEXT NOT NULL DEFAULT '',
    tries INTEGER NOT NULL DEFAULT 0,
    answer_event_id BIGINT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_ts BIGINT NOT NULL DEFAULT 0,
    created_gamets BIGINT NOT NULL DEFAULT 0,
    agreed_at TIMESTAMP NULL,
    agreed_gamets BIGINT NOT NULL DEFAULT 0,
    resolved_at TIMESTAMP NULL,
    resolved_gamets BIGINT NOT NULL DEFAULT 0
);

CREATE INDEX promises_pt ON promises (playthrough_id, status, npc_id);
CREATE INDEX promises_subject ON promises (playthrough_id, subject);
CREATE INDEX promises_reaction_turn ON promises (reaction_turn_id);

-- One row per initiative. After a save load they are hidden (rolled_back), not deleted, so turn-taking stays fair.
CREATE TABLE initiatives (
    id BIGSERIAL PRIMARY KEY,
    playthrough_id TEXT NOT NULL,
    npc TEXT NOT NULL,
    npc_id INTEGER NOT NULL DEFAULT 0,
    lens TEXT NOT NULL DEFAULT '',
    turn_id TEXT NOT NULL DEFAULT '',
    spoken TEXT NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_ts BIGINT NOT NULL DEFAULT 0,
    created_gamets BIGINT NOT NULL DEFAULT 0,
    rolled_back BOOLEAN NOT NULL DEFAULT FALSE
);

CREATE INDEX initiatives_npc ON initiatives (playthrough_id, npc_id, id);
CREATE INDEX initiatives_turn ON initiatives (turn_id);

-- Deaths CHIM recorded (npc.action / player.action "killed" or "died"), for kill promises and the "already dead" hint.
CREATE TABLE deaths (
    id BIGSERIAL PRIMARY KEY,
    event_id BIGINT NOT NULL UNIQUE,
    playthrough_id TEXT NOT NULL,
    gamets BIGINT NOT NULL DEFAULT 0,
    victim TEXT NOT NULL DEFAULT '',
    killer TEXT NOT NULL DEFAULT '',
    by_player BOOLEAN NOT NULL DEFAULT FALSE,
    line TEXT NOT NULL DEFAULT ''
);

CREATE INDEX deaths_pt ON deaths (playthrough_id, gamets DESC);

CREATE TABLE log (
    id BIGSERIAL PRIMARY KEY,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    level TEXT NOT NULL DEFAULT 'info',
    message TEXT NOT NULL DEFAULT ''
);
