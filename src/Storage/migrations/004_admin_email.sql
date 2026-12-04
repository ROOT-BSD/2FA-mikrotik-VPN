-- 1.0.1: e-mail of a panel administrator (idempotent). Filled automatically when the login
-- itself is an e-mail address, or from the optional «E-mail» field when creating one.

CREATE TABLE IF NOT EXISTS admin_emails (
    username    TEXT PRIMARY KEY,
    email       TEXT NOT NULL,
    updated_at  TEXT NOT NULL
);
