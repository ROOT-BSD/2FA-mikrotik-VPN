-- 1.1: small key/value state of the application (idempotent), e.g. the period of the last digest.

CREATE TABLE IF NOT EXISTS meta (
    key         TEXT PRIMARY KEY,
    value       TEXT NOT NULL,
    updated_at  TEXT NOT NULL
);
