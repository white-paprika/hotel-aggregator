-- supplier1 hotel catalog. Prices are not stored; they are computed at /api/offers time.
CREATE TABLE IF NOT EXISTS supplier1_hotels (
    supplier_hotel_id  TEXT        PRIMARY KEY,
    name               TEXT        NOT NULL,
    city               TEXT        NOT NULL,
    address            TEXT        NOT NULL DEFAULT '',
    stars              SMALLINT    NOT NULL CHECK (stars BETWEEN 1 AND 5),
    amenities          JSONB       NOT NULL DEFAULT '[]'::jsonb,
    rooms              JSONB       NOT NULL,
    updated_at         TIMESTAMPTZ NOT NULL
);

-- Dump pagination: WHERE updated_at > :since ORDER BY updated_at, supplier_hotel_id
CREATE INDEX IF NOT EXISTS idx_s1_hotels_updated_at
    ON supplier1_hotels (updated_at, supplier_hotel_id);

-- Durable runtime state: bookings.
CREATE TABLE IF NOT EXISTS supplier1_bookings (
    booking_ref         TEXT    PRIMARY KEY,
    offer_id            TEXT    NOT NULL,
    hotel_id            TEXT    NOT NULL,
    room_id             TEXT    NOT NULL,
    guests              JSONB   NOT NULL,
    total_price         TEXT    NOT NULL,
    currency            TEXT    NOT NULL,
    status              TEXT    NOT NULL,
    cancellation_policy JSONB   NOT NULL,
    free_until_ts       BIGINT  NOT NULL,
    created_at          BIGINT  NOT NULL,
    cancelled_at        BIGINT,
    penalty             TEXT
);

-- Availability: one row per (room, night) locked by a booking.
CREATE TABLE IF NOT EXISTS supplier1_reservations (
    room_id      TEXT NOT NULL,
    date         TEXT NOT NULL,
    booking_ref  TEXT NOT NULL,
    PRIMARY KEY (room_id, date)
);

CREATE INDEX IF NOT EXISTS idx_s1_reservations_ref
    ON supplier1_reservations (booking_ref);
