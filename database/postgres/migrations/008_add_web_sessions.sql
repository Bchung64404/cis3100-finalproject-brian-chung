CREATE TABLE web_sessions (
    session_id VARCHAR(128) PRIMARY KEY,
    payload TEXT NOT NULL CHECK (octet_length(payload) <= 262144),
    expires_at TIMESTAMPTZ NOT NULL
);
CREATE INDEX web_sessions_expiry_idx ON web_sessions (expires_at);
