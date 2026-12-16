ALTER TABLE assets
    ADD COLUMN storage_backend VARCHAR(20) NOT NULL DEFAULT 'local',
    ADD CONSTRAINT assets_storage_backend_supported CHECK (storage_backend = 'local');

CREATE TABLE asset_events (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    asset_id BIGINT NOT NULL UNIQUE REFERENCES assets(id) ON DELETE CASCADE,
    event_type VARCHAR(40) NOT NULL DEFAULT 'asset.uploaded',
    payload JSONB NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    acknowledged_at TIMESTAMP WITH TIME ZONE,
    CONSTRAINT asset_events_type CHECK (event_type = 'asset.uploaded'),
    CONSTRAINT asset_events_payload_object CHECK (jsonb_typeof(payload) = 'object')
);
CREATE INDEX asset_events_pending_idx ON asset_events (created_at, id) WHERE acknowledged_at IS NULL;

-- Fixed SQL with schema-qualified objects: the web login cannot insert messages directly.
CREATE FUNCTION public.enqueue_asset_uploaded() RETURNS TRIGGER
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
BEGIN
    INSERT INTO public.asset_events (asset_id, payload)
    VALUES (NEW.id, jsonb_build_object('version', 1, 'asset_id', NEW.id::text,
        'storage_backend', NEW.storage_backend, 'storage_key', NEW.storage_key));
    RETURN NEW;
END;
$$;
REVOKE ALL ON FUNCTION public.enqueue_asset_uploaded() FROM PUBLIC;

CREATE TRIGGER asset_uploaded_event AFTER INSERT ON public.assets
FOR EACH ROW EXECUTE FUNCTION public.enqueue_asset_uploaded();

-- Keep existing uploads and results. Terminal records have historical, acknowledged events.
INSERT INTO asset_events (asset_id, payload, created_at, acknowledged_at)
SELECT id, jsonb_build_object('version', 1, 'asset_id', id::text, 'storage_backend', storage_backend, 'storage_key', storage_key),
    created_at, CASE WHEN status IN ('completed', 'failed') THEN COALESCE(processed_at, CURRENT_TIMESTAMP) ELSE NULL END
FROM assets;
