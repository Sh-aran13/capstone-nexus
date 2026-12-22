-- Capstone Nexus - Security Hardening Migration
-- Adds session_version for global session revocation, centralized rate_limits table,
-- and MFA columns for privileged accounts.

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS session_version INTEGER NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS mfa_enabled BOOLEAN NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS mfa_secret_enc TEXT NULL;

CREATE TABLE IF NOT EXISTS rate_limits (
    id SERIAL PRIMARY KEY,
    scope VARCHAR(64) NOT NULL,
    identifier_hash CHAR(64) NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 1,
    window_start TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_until TIMESTAMP NULL,
    UNIQUE (scope, identifier_hash)
);

CREATE INDEX IF NOT EXISTS idx_rate_limits_lookup
    ON rate_limits (scope, identifier_hash, locked_until);
