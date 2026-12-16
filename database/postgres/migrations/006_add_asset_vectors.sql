CREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA public;

-- NULL means no embedding has been generated; existing assets keep their results.
ALTER TABLE assets
    ADD COLUMN text_embedding public.vector(768),
    ADD COLUMN multimodal_embedding public.vector(1408);
