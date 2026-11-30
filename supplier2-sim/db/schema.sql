-- supplier2 hotel catalog. Prices ARE stored here: the dump is the price source.
CREATE TABLE IF NOT EXISTS supplier2_hotels (
    supplier_hotel_id  TEXT        PRIMARY KEY,
    name               TEXT        NOT NULL,
    city               TEXT        NOT NULL,
    address            TEXT        NOT NULL DEFAULT '',
    stars              SMALLINT    NOT NULL CHECK (stars BETWEEN 1 AND 5),
    rooms              JSONB       NOT NULL,   -- array of room objects WITH price_per_night
    updated_at         TIMESTAMPTZ NOT NULL
);

-- No pagination index needed: dump has no `since`, no `limit`.
-- The whole table is streamed in one pass. PK is enough.
-- Seeded with ('generated_at', '<ISO8601>'). A separate 'price_salt' row is set
-- by regenerate_dump and drives booking prices.
CREATE TABLE IF NOT EXISTS supplier2_meta (
    key   TEXT PRIMARY KEY,
    value TEXT NOT NULL
);

-- Durable runtime state: bookings (type-level, no specific rooms).
CREATE TABLE IF NOT EXISTS supplier2_bookings (
    booking_ref         TEXT    PRIMARY KEY,
    hotel_id            TEXT    NOT NULL,
    room_type           TEXT    NOT NULL,
    check_in            TEXT    NOT NULL,
    check_out           TEXT    NOT NULL,
    nights              INT     NOT NULL,
    guests              JSONB   NOT NULL,
    total_price         TEXT    NOT NULL,
    price_per_night     TEXT    NOT NULL,
    currency            TEXT    NOT NULL,
    status              TEXT    NOT NULL,
    cancellation_policy JSONB   NOT NULL,
    free_until_ts       BIGINT  NOT NULL,
    created_at          BIGINT  NOT NULL,
    cancelled_at        BIGINT,
    penalty             TEXT
);

-- Availability: one row per (hotel, room type, night) reserved by a booking.
CREATE TABLE IF NOT EXISTS supplier2_reservations (
    hotel_id     TEXT NOT NULL,
    room_type    TEXT NOT NULL,
    date         TEXT NOT NULL,
    booking_ref  TEXT NOT NULL,
    PRIMARY KEY (hotel_id, room_type, date, booking_ref)
);

CREATE INDEX IF NOT EXISTS idx_s2_reservations_ref
    ON supplier2_reservations (booking_ref);

-- Outbound webhooks (terminal booking/cancellation results).
CREATE TABLE IF NOT EXISTS supplier2_webhooks (
    booking_ref  TEXT    PRIMARY KEY,
    url          TEXT    NOT NULL,
    payload      JSONB   NOT NULL,
    due_at       BIGINT  NOT NULL,
    delivered    BOOLEAN NOT NULL DEFAULT FALSE
);
