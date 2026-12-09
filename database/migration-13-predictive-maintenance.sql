-- Travitell Egypt — Feature 13: predictive maintenance by km
-- Run once in phpMyAdmin on the live database before/with deploying the new
-- api.php + index.html. Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.
-- No generated columns (MariaDB error 1901 with FK columns).
--
-- Per-car service schedule:
--   * Oil / periodic service keeps using the existing cars.service_every
--     (every X km) + cars.last_service_km fields — no new columns for it.
--   * Custom items (brakes, tires, battery, ...) live in the new
--     maintenance_schedules table: car, item name, interval_km and/or
--     interval_days, last_done_km / last_done_date. An interval without a
--     last-done baseline is honestly "unknown" — never guessed.
--   * cars.insurance_exp joins the existing cars.license_exp; both stay
--     NULL until staff enter the real dates (no fake dates).
--   * maintenance_records.schedule_id links a recorded maintenance to the
--     schedule it resets (last_done_km/date move to the record's km/date).
-- Alerts are computed server-side from the car odometer (cars.odometer,
-- advanced by the last movement km_in on close) and today's date:
-- overdue = red, due within the warning window = amber. The window is
-- settings maintenance_warn_km (default 500) / maintenance_warn_days
-- (default 30); 0 disables the early warning for that dimension, overdue
-- still alerts. Default schedule items are seeded ONLY when the owner
-- explicitly adds them for a car — this migration seeds no items and no
-- last-done dates for existing cars.
-- Permissions: maintenance.view / maintenance.manage already exist.
-- Owner + maintenance role manage by default; the supervisor default is
-- reduced to maintenance.view (branch-scoped) by step 5 below. A
-- per-person maintenance.manage grant the owner opened for a specific
-- supervisor (user_permissions) is left untouched.

SET NAMES utf8mb4;

-- 1) Insurance expiry next to the existing license expiry.
ALTER TABLE cars
    ADD COLUMN IF NOT EXISTS insurance_exp DATE NULL DEFAULT NULL
    AFTER license_exp;

-- 2) Custom predictive-maintenance items per car.
CREATE TABLE IF NOT EXISTS maintenance_schedules (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    car_id INT UNSIGNED NOT NULL,
    item_name VARCHAR(100) NOT NULL,
    interval_km DECIMAL(12,1) NULL DEFAULT NULL,
    interval_days INT UNSIGNED NULL DEFAULT NULL,
    last_done_km DECIMAL(12,1) NULL DEFAULT NULL,
    last_done_date DATE NULL DEFAULT NULL,
    notes VARCHAR(500) NULL DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NOT NULL,
    updated_by INT UNSIGNED NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_maintenance_schedules_car_active (car_id, is_active),
    KEY idx_maintenance_schedules_created_by (created_by),
    KEY idx_maintenance_schedules_updated_by (updated_by),
    CONSTRAINT fk_maintenance_schedules_car
        FOREIGN KEY (car_id) REFERENCES cars (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_maintenance_schedules_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_maintenance_schedules_updated_by
        FOREIGN KEY (updated_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Link a maintenance record to the schedule it resets.
ALTER TABLE maintenance_records
    ADD COLUMN IF NOT EXISTS schedule_id INT UNSIGNED NULL DEFAULT NULL
    AFTER car_id;
ALTER TABLE maintenance_records
    ADD INDEX IF NOT EXISTS idx_maintenance_records_schedule (schedule_id);
-- ADD CONSTRAINT has no IF NOT EXISTS form that is safe on every MariaDB
-- version, so guard it through information_schema (idempotent re-run).
SET @fk_exists = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'maintenance_records'
      AND CONSTRAINT_NAME = 'fk_maintenance_records_schedule'
      AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @fk_sql = IF(@fk_exists = 0,
    'ALTER TABLE maintenance_records ADD CONSTRAINT fk_maintenance_records_schedule FOREIGN KEY (schedule_id) REFERENCES maintenance_schedules (id) ON UPDATE CASCADE ON DELETE SET NULL',
    'SELECT 1');
PREPARE fk_stmt FROM @fk_sql;
EXECUTE fk_stmt;
DEALLOCATE PREPARE fk_stmt;

-- 4) Warning window (INSERT IGNORE keeps owner-set values on re-run).
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('maintenance_warn_km', '500'),
    ('maintenance_warn_days', '30');

-- 5) Supervisor default: maintenance.view only (branch-scoped view).
--    Owner keeps everything; maintenance role keeps view+manage.
--    Per-person grants in user_permissions are not touched.
DELETE rp FROM role_permissions rp
JOIN roles r ON r.id = rp.role_id
JOIN permissions p ON p.id = rp.permission_id
WHERE r.code = 'supervisor' AND p.code = 'maintenance.manage';
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r
JOIN permissions p ON p.code IN ('maintenance.view', 'maintenance.manage')
WHERE r.code = 'maintenance';
