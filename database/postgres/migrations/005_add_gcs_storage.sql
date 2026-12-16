ALTER TABLE assets
    ADD COLUMN storage_bucket VARCHAR(222),
    ADD COLUMN storage_object VARCHAR(71),
    ADD COLUMN storage_generation VARCHAR(20),
    DROP CONSTRAINT assets_storage_backend_supported,
    ADD CONSTRAINT assets_storage_backend_supported CHECK (storage_backend IN ('local', 'gcs')),
    ADD CONSTRAINT assets_storage_reference CHECK (
        (storage_backend = 'local' AND storage_bucket IS NULL AND storage_object IS NULL AND storage_generation IS NULL)
        OR (storage_backend = 'gcs' AND storage_bucket IS NOT NULL AND storage_object IS NOT NULL AND storage_generation IS NOT NULL
            AND storage_bucket ~ '^[a-z0-9][a-z0-9._-]{1,220}[a-z0-9]$'
            AND storage_object = 'assets/' || storage_key
            AND storage_generation ~ '^[1-9][0-9]{0,19}$')
    );
CREATE UNIQUE INDEX assets_gcs_reference_unique ON assets (storage_bucket, storage_object, storage_generation)
    WHERE storage_backend = 'gcs';

-- Keep existing local event payloads compatible; cloud references use version 2.
CREATE OR REPLACE FUNCTION public.enqueue_asset_uploaded() RETURNS TRIGGER
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
BEGIN
    INSERT INTO public.asset_events (asset_id, payload)
    VALUES (NEW.id, CASE WHEN NEW.storage_backend = 'gcs' THEN
        jsonb_build_object('version', 2, 'asset_id', NEW.id::text, 'storage_backend', NEW.storage_backend,
            'storage_key', NEW.storage_key, 'storage_bucket', NEW.storage_bucket,
            'storage_object', NEW.storage_object, 'storage_generation', NEW.storage_generation)
        ELSE jsonb_build_object('version', 1, 'asset_id', NEW.id::text,
            'storage_backend', NEW.storage_backend, 'storage_key', NEW.storage_key) END);
    RETURN NEW;
END;
$$;
REVOKE ALL ON FUNCTION public.enqueue_asset_uploaded() FROM PUBLIC;
