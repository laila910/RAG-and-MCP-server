-- ==========================================================================
-- init.sql: creates the table and its indexes. PostgreSQL runs this file ONCE,
-- the first time rag-db starts with an empty volume.
-- (To run it again from scratch: docker compose down -v, then docker compose up -d)
-- ==========================================================================

CREATE EXTENSION IF NOT EXISTS vector;     -- turn on pgvector: adds the "vector" type and the <=> distance operator

CREATE TABLE chunks (                      -- one row = one chunk of text from one PDF page
  id        bigserial PRIMARY KEY,         -- auto-increment number, unique for every chunk
  source    text,          -- file name, e.g. hr-policy.pdf
  page      int,           -- page number inside that PDF
  text      text,          -- the chunk itself
  embedding vector(1024)   -- bge-m3 gives 1024 numbers
);                                         -- end of the table definition

-- HNSW keeps similarity search fast as the table grows
CREATE INDEX ON chunks USING hnsw (embedding vector_cosine_ops);   -- graph index for cosine distance, the same measure ask.php sorts by

-- Keyword search: the words of each chunk ('simple' = no stemming, works for English and Arabic)
ALTER TABLE chunks ADD COLUMN tsv tsvector                                  -- new column that holds the searchable words of each chunk
  GENERATED ALWAYS AS (to_tsvector('simple', coalesce(text, ''))) STORED;   -- filled automatically from "text"; coalesce turns NULL into ''
CREATE INDEX chunks_tsv_idx ON chunks USING gin (tsv);                      -- GIN index: makes "tsv @@ query" (keyword search) fast
