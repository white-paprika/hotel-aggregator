-- The shared Postgres instance hosts one database per supplier. The default
-- POSTGRES_DB (suppliers) exists only as a healthcheck/maintenance database.
-- This init script runs only on a fresh volume.
CREATE DATABASE supplier1 OWNER suppliers;
CREATE DATABASE supplier2 OWNER suppliers;
CREATE DATABASE supplier3 OWNER suppliers;
CREATE DATABASE supplier4 OWNER suppliers;
