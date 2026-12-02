-- supplier4 hotel catalog: jsonl dump with legitimately large records.
-- ~10% of fixtures carry a `media` blob (5-10 MiB of deterministic text) —
-- that is the whole point of S4: records too big for inline storage.
CREATE TABLE IF NOT EXISTS supplier4_hotels (
    supplier_hotel_id  TEXT        PRIMARY KEY,
    name               TEXT        NOT NULL,
    city               TEXT        NOT NULL,
    address            TEXT        NOT NULL DEFAULT '',
    stars              SMALLINT    NOT NULL CHECK (stars BETWEEN 1 AND 5),
    amenities          JSONB       NOT NULL DEFAULT '[]'::jsonb,
    rooms              JSONB       NOT NULL,
    media              TEXT,
    updated_at         TIMESTAMPTZ NOT NULL
);

-- Dump pagination: WHERE updated_at > :since ORDER BY updated_at, supplier_hotel_id
CREATE INDEX IF NOT EXISTS idx_s4_hotels_updated_at
    ON supplier4_hotels (updated_at, supplier_hotel_id);
