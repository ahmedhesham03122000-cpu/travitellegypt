-- Travitell Egypt — Feature 7: smart tariff migration
-- Run once in phpMyAdmin on the live database before/with deploying the new
-- api.php + index.html. Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.
-- No generated columns (MariaDB error 1901 with FK columns).
--
-- Owner-set suggested price. Rates live in settings and ALL default to 0 =
-- suggestion honestly off until the owner sets real rates in the dashboard
-- settings card (no invented prices):
--   tariff_base_egp        base fare
--   tariff_per_km_egp      per kilometre
--   tariff_per_minute_egp  per minute
--   tariff_minimum_egp     minimum fare
-- Multiplier choice: PER-BRANCH (branches.tariff_multiplier, default
-- 1.000 = neutral) rather than per car model — branches are the pricing
-- unit here and cars carry only a free-text model, so a model table
-- would be fragile.
-- Formula (computed authoritatively in api.php; the client preview
-- mirrors it and never auto-changes an entered price):
--   suggested = max( (base + perKm*km + perMinute*minutes)
--                    * branchMultiplier, minimumFare )
-- km/minutes are the estimate at movement create / booking
-- (estimated_km + estimated_duration_minutes / duration_minutes) and
-- the actual km_in - km_out + out->in duration at movement close. If a
-- rate is set but its input is unknown, no suggestion is stored.
-- An entered EGP price differing from the suggestion by more than 0.01
-- requires override_reason (stored on movements and bookings, and in
-- the audit log); non-EGP prices are exempt (no exchange rate).
-- Settings are edited owner-only (settings.update requires owner +
-- settings.manage); no new permission is needed.

SET NAMES utf8mb4;

-- 1) Per-branch multiplier (1.000 = neutral).
ALTER TABLE branches
    ADD COLUMN IF NOT EXISTS tariff_multiplier DECIMAL(6,3) NOT NULL DEFAULT 1.000
    AFTER daily_target;

-- 2) Booking estimate + suggestion + override reason.
ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS estimated_km DECIMAL(12,1) NULL DEFAULT NULL
    AFTER expected_price;
ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS suggested_price DECIMAL(12,2) NULL DEFAULT NULL
    AFTER estimated_km;
ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS override_reason VARCHAR(500) NULL DEFAULT NULL
    AFTER suggested_price;

-- 3) Movement estimate + suggestion + override reason.
ALTER TABLE movements
    ADD COLUMN IF NOT EXISTS estimated_km DECIMAL(12,1) NULL DEFAULT NULL
    AFTER price;
ALTER TABLE movements
    ADD COLUMN IF NOT EXISTS estimated_duration_minutes INT UNSIGNED NULL DEFAULT NULL
    AFTER estimated_km;
ALTER TABLE movements
    ADD COLUMN IF NOT EXISTS suggested_price DECIMAL(12,2) NULL DEFAULT NULL
    AFTER estimated_duration_minutes;
ALTER TABLE movements
    ADD COLUMN IF NOT EXISTS override_reason VARCHAR(500) NULL DEFAULT NULL
    AFTER suggested_price;

-- 4) Tariff rates (INSERT IGNORE keeps owner-set values on re-run).
--    All zero = suggestion off until the owner sets real rates.
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('tariff_base_egp', '0'),
    ('tariff_per_km_egp', '0'),
    ('tariff_per_minute_egp', '0'),
    ('tariff_minimum_egp', '0');
