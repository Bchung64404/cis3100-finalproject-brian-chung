CREATE TABLE assets (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    owner_id INTEGER NOT NULL REFERENCES users(userID) ON DELETE RESTRICT,
    original_name VARCHAR(255) NOT NULL,
    storage_key CHAR(64) NOT NULL UNIQUE,
    mime_type VARCHAR(100) NOT NULL,
    size_bytes BIGINT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'queued',
    created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT assets_storage_key_format CHECK (storage_key ~ '^[a-f0-9]{64}$'),
    CONSTRAINT assets_size_limit CHECK (size_bytes > 0 AND size_bytes <= 10485760),
    CONSTRAINT assets_status_values CHECK (status IN ('queued', 'processing', 'completed', 'failed'))
);

CREATE INDEX assets_owner_id_idx ON assets (owner_id, id DESC);
