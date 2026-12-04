-- Account schema adapted from Argora Foundry (MIT).
CREATE TABLE IF NOT EXISTS users (
    id SERIAL PRIMARY KEY CHECK (id >= 0),
    email VARCHAR(249) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    username VARCHAR(100) DEFAULT NULL,
    status SMALLINT NOT NULL DEFAULT '0' CHECK (status >= 0),
    verified SMALLINT NOT NULL DEFAULT '0' CHECK (verified >= 0),
    resettable SMALLINT NOT NULL DEFAULT '1' CHECK (resettable >= 0),
    roles_mask INTEGER NOT NULL DEFAULT '4' CHECK (roles_mask >= 0),
    registered INTEGER NOT NULL CHECK (registered >= 0),
    last_login INTEGER DEFAULT NULL CHECK (last_login >= 0),
    force_logout INTEGER NOT NULL DEFAULT '0' CHECK (force_logout >= 0),
    tfa_secret VARCHAR(32),
    tfa_enabled SMALLINT DEFAULT 0,
    auth_method VARCHAR(255) DEFAULT 'password',
    tfa_last_step BIGINT NOT NULL DEFAULT 0,
    panel_access SMALLINT NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS users_audit (
    user_id INT NOT NULL,
    user_event VARCHAR(255) NOT NULL,
    user_resource VARCHAR(255) DEFAULT NULL,
    user_agent VARCHAR(255) NOT NULL,
    user_ip VARCHAR(45) NOT NULL,
    user_location VARCHAR(45) DEFAULT NULL,
    event_time TIMESTAMP(3) NOT NULL,
    user_data JSONB DEFAULT NULL
);
CREATE INDEX idx_user_event ON users_audit (user_event);
CREATE INDEX idx_user_ip ON users_audit (user_ip);

CREATE TABLE IF NOT EXISTS users_confirmations (
    id SERIAL PRIMARY KEY CHECK (id >= 0),
    user_id INTEGER NOT NULL CHECK (user_id >= 0),
    email VARCHAR(249) NOT NULL,
    selector VARCHAR(16) UNIQUE NOT NULL,
    token VARCHAR(255) NOT NULL,
    expires INTEGER NOT NULL CHECK (expires >= 0)
);
CREATE INDEX IF NOT EXISTS email_expires ON users_confirmations (email, expires);
CREATE INDEX IF NOT EXISTS idx_confirmations_user_id ON users_confirmations (user_id);

CREATE TABLE IF NOT EXISTS users_remembered (
    id BIGSERIAL PRIMARY KEY CHECK (id >= 0),
    user_id INTEGER NOT NULL CHECK (user_id >= 0),
    selector VARCHAR(24) UNIQUE NOT NULL,
    token VARCHAR(255) NOT NULL,
    expires INTEGER NOT NULL CHECK (expires >= 0)
);
CREATE INDEX IF NOT EXISTS idx_remembered_user_id ON users_remembered (user_id);

CREATE TABLE IF NOT EXISTS users_resets (
    id BIGSERIAL PRIMARY KEY CHECK (id >= 0),
    user_id INTEGER NOT NULL CHECK (user_id >= 0),
    selector VARCHAR(20) UNIQUE NOT NULL,
    token VARCHAR(255) NOT NULL,
    expires INTEGER NOT NULL CHECK (expires >= 0)
);
CREATE INDEX IF NOT EXISTS user_expires ON users_resets (user_id, expires);

CREATE TABLE IF NOT EXISTS users_throttling (
    bucket VARCHAR(44) PRIMARY KEY,
    tokens REAL NOT NULL CHECK (tokens >= 0),
    replenished_at INTEGER NOT NULL CHECK (replenished_at >= 0),
    expires_at INTEGER NOT NULL CHECK (expires_at >= 0)
);
CREATE INDEX IF NOT EXISTS expires_at ON users_throttling (expires_at);

CREATE TABLE IF NOT EXISTS users_webauthn (
    id SERIAL PRIMARY KEY,
    user_id INTEGER NOT NULL,
    credential_id VARCHAR(1364) NOT NULL UNIQUE,
    public_key TEXT NOT NULL,
    attestation_object TEXT,
    sign_count BIGINT NOT NULL,
    user_agent TEXT,
    created_at TIMESTAMP(3) WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    last_used_at TIMESTAMP(3) WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);
ALTER TABLE users_webauthn ADD FOREIGN KEY (user_id) REFERENCES users(id);
