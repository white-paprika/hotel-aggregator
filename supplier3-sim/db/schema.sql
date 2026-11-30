-- supplier3 hotel catalog. Room types with prices (like Supplier 2), but the
-- catalog is served through a scroll API, not a dump. No meta table needed:
-- there is no generated_at / price-salt regeneration for Supplier 3.
CREATE TABLE IF NOT EXISTS supplier3_hotels (
    supplier_hotel_id  TEXT        PRIMARY KEY,
    name               TEXT        NOT NULL,
    city               TEXT        NOT NULL,
    address            TEXT        NOT NULL DEFAULT '',
    stars              SMALLINT    NOT NULL CHECK (stars BETWEEN 1 AND 5),
    rooms              JSONB       NOT NULL,   -- array of room TYPE objects WITH price_per_night
    updated_at         TIMESTAMPTZ NOT NULL
);

-- Durable runtime state: bookings (type-level, async confirmation/cancellation).
CREATE TABLE IF NOT EXISTS supplier3_bookings (
    booking_ref          TEXT    PRIMARY KEY,
    hotel_id             TEXT    NOT NULL,
    room_type            TEXT    NOT NULL,
    check_in             TEXT    NOT NULL,
    check_out            TEXT    NOT NULL,
    nights               INT     NOT NULL,
    guests               JSONB   NOT NULL,
    total_price          TEXT    NOT NULL,
    price_per_night      TEXT    NOT NULL,
    currency             TEXT    NOT NULL,
    status               TEXT    NOT NULL,
    cancellation_policy  JSONB   NOT NULL,
    free_until_ts        BIGINT  NOT NULL,
    created_at           BIGINT  NOT NULL,
    cancelled_at         BIGINT,
    penalty              TEXT,
    cancel_result_status TEXT,
    cancel_requested_at  BIGINT
);

-- Availability: one row per (hotel, room type, night) reserved by a booking.
CREATE TABLE IF NOT EXISTS supplier3_reservations (
    hotel_id     TEXT NOT NULL,
    room_type    TEXT NOT NULL,
    date         TEXT NOT NULL,
    booking_ref  TEXT NOT NULL,
    PRIMARY KEY (hotel_id, room_type, date, booking_ref)
);

CREATE INDEX IF NOT EXISTS idx_s3_reservations_ref
    ON supplier3_reservations (booking_ref);
