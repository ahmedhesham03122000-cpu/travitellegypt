-- Travitell Egypt — Feature 2: fake-trip detection migration
-- Run once in phpMyAdmin on the live database before/with deploying the new
-- api.php + index.html. Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.
-- No generated columns (MariaDB error 1901 with FK columns).
--
-- Rules (flag-only, never blocking a movement):
--   price_below_minimum : closed EGP price below the owner-set minimum
--                         (trip_flag_min_price_egp; 0 = rule off, no tariff
--                         field exists in the system to compare against).
--   impossible_duration : km > 0 with zero/negative duration, or average
--                         speed above trip_flag_max_speed_kmh (default 140;
--                         0 = speed part off, zero/negative still flagged).
--   duplicate_receipt   : same receipt_no on another non-cancelled movement,
--                         scoped globally (receipt numbers are company-wide,
--                         as the old unique key was). The old unique key is
--                         dropped below so a duplicate is flagged for owner
--                         review instead of blocking the movement.

SET NAMES utf8mb4;

-- 1) Suspicious-trip flags: at most one row per (movement, flag_type), so
--    re-evaluation on create/close never duplicates a flag.
CREATE TABLE IF NOT EXISTS trip_flags (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    movement_id INT UNSIGNED NOT NULL,
    related_movement_id INT UNSIGNED NULL DEFAULT NULL,
    car_id INT UNSIGNED NOT NULL,
    driver_id INT UNSIGNED NOT NULL,
    shift_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    supervisor_id INT UNSIGNED NOT NULL,
    created_by INT UNSIGNED NOT NULL,
    flag_type ENUM('price_below_minimum', 'impossible_duration', 'duplicate_receipt') NOT NULL,
    details VARCHAR(500) NOT NULL,
    metric_value DECIMAL(12,2) NULL DEFAULT NULL,
    threshold_value DECIMAL(12,2) NULL DEFAULT NULL,
    status ENUM('open', 'reviewed', 'dismissed') NOT NULL DEFAULT 'open',
    reviewed_by INT UNSIGNED NULL DEFAULT NULL,
    reviewed_at DATETIME NULL DEFAULT NULL,
    review_note VARCHAR(500) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trip_flags_movement_type (movement_id, flag_type),
    KEY idx_trip_flags_status_created (status, created_at),
    KEY idx_trip_flags_car (car_id),
    KEY idx_trip_flags_driver (driver_id),
    KEY idx_trip_flags_shift (shift_id),
    KEY idx_trip_flags_branch (branch_id),
    KEY idx_trip_flags_supervisor (supervisor_id),
    KEY idx_trip_flags_related_movement (related_movement_id),
    KEY idx_trip_flags_created_by (created_by),
    KEY idx_trip_flags_reviewed_by (reviewed_by),
    CONSTRAINT fk_trip_flags_movement
        FOREIGN KEY (movement_id) REFERENCES movements (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_trip_flags_related_movement
        FOREIGN KEY (related_movement_id) REFERENCES movements (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_trip_flags_car
        FOREIGN KEY (car_id) REFERENCES cars (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_trip_flags_driver
        FOREIGN KEY (driver_id) REFERENCES drivers (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_trip_flags_shift
        FOREIGN KEY (shift_id) REFERENCES shifts (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_trip_flags_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_trip_flags_supervisor
        FOREIGN KEY (supervisor_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_trip_flags_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_trip_flags_reviewed_by
        FOREIGN KEY (reviewed_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Duplicate receipt numbers must be recordable so they can be flagged:
--    replace the unique key with a plain index (idempotent on MariaDB).
ALTER TABLE movements ADD INDEX IF NOT EXISTS idx_movements_receipt_no (receipt_no);
ALTER TABLE movements DROP INDEX IF EXISTS uq_movements_receipt_no;

-- 3) Permissions (owner-visible by default; the manager may open them for a
--    specific user from the permissions screen — no supervisor role default)
INSERT IGNORE INTO permissions (code, name_ar) VALUES
    ('trip_flags.view', 'عرض تنبيهات الرحلات المشبوهة'),
    ('trip_flags.manage', 'مراجعة واستبعاد تنبيهات الرحلات المشبوهة');

-- Owner: every permission (including the new trip-flag ones)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.code = 'owner';

-- 4) Detection thresholds (INSERT IGNORE keeps owner-set values on re-run).
--    Minimum price starts at 0 = price rule off until the owner sets a real
--    minimum; max average speed starts at 140 km/h.
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('trip_flag_min_price_egp', '0'),
    ('trip_flag_max_speed_kmh', '140');
