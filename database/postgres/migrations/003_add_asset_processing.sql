ALTER TABLE assets
    ADD COLUMN processing_attempts INTEGER NOT NULL DEFAULT 0,
    ADD COLUMN processing_token VARCHAR(64),
    ADD COLUMN processing_started_at TIMESTAMP WITH TIME ZONE,
    ADD COLUMN processed_at TIMESTAMP WITH TIME ZONE,
    ADD COLUMN next_attempt_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ADD COLUMN processing_result JSONB,
    ADD COLUMN processing_error VARCHAR(300),
    ADD CONSTRAINT assets_attempts_nonnegative CHECK (processing_attempts >= 0),
    ADD CONSTRAINT assets_processing_token_format CHECK (processing_token IS NULL OR processing_token ~ '^[a-f0-9]{64}$'),
    ADD CONSTRAINT assets_processing_result_object CHECK (processing_result IS NULL OR jsonb_typeof(processing_result) = 'object');

CREATE INDEX assets_ready_queue_idx ON assets (next_attempt_at, id) WHERE status = 'queued';
CREATE INDEX assets_processing_lease_idx ON assets (processing_started_at, id) WHERE status = 'processing';
