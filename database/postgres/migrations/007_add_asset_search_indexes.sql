CREATE INDEX assets_text_embedding_hnsw ON assets USING hnsw (text_embedding vector_cosine_ops)
    WHERE status = 'completed' AND text_embedding IS NOT NULL;
CREATE INDEX assets_multimodal_embedding_hnsw ON assets USING hnsw (multimodal_embedding vector_cosine_ops)
    WHERE status = 'completed' AND multimodal_embedding IS NOT NULL;
