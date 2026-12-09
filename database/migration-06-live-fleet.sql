-- Travitell Egypt — Feature 6: live fleet board migration
-- Run once in phpMyAdmin on the live database before/with deploying the new
-- api.php + index.html. Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.
-- No generated columns (MariaDB error 1901 with FK columns).
--
-- Flow: page «الأسطول الآن» lists cars currently out (open movements) with
-- driver, branch, destination/statement, out time, a live elapsed timer,
-- expected return and an overdue highlight, plus available cars per
-- branch. Expected return is movements.expected_return_at — an optional
-- input when the movement is created; movements converted from a booking
-- get out time + the booking's expected duration (older converted
-- movements fall back to that computation in api.php). No expected return
-- recorded = shown as unknown, never overdue.
-- Location ping is OPTIONAL and manual only: the person in the car
-- presses «مشاركة موقعي» and grants the browser geolocation prompt; there
-- is no background tracking and no invented location. Only the LAST ping
-- per movement is kept (unique movement_id, upserted by api.php), with
-- lat/lng/accuracy/time and who shared it; the board links it to Google
-- Maps and marks pings older than 30 minutes as stale.
-- Permissions: fleet.view (board, branch-scoped for supervisors) and
-- fleet.ping (send a ping) — owner + supervisor by default, grantable /
-- closable per user; maintenance gets neither.

SET NAMES utf8mb4;

-- 1) Expected return on movements (NULL = not recorded).
ALTER TABLE movements
    ADD COLUMN IF NOT EXISTS expected_return_at DATETIME NULL DEFAULT NULL AFTER out_at;
ALTER TABLE movements
    ADD INDEX IF NOT EXISTS idx_movements_status_expected (status, expected_return_at);

-- 2) Last location ping per movement.
CREATE TABLE IF NOT EXISTS fleet_location_pings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    movement_id INT UNSIGNED NOT NULL,
    car_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    latitude DECIMAL(10,7) NOT NULL,
    longitude DECIMAL(10,7) NOT NULL,
    accuracy_m DECIMAL(10,2) NULL DEFAULT NULL,
    pinged_by INT UNSIGNED NOT NULL,
    pinged_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fleet_location_pings_movement (movement_id),
    KEY idx_fleet_location_pings_car (car_id),
    KEY idx_fleet_location_pings_branch_pinged (branch_id, pinged_at),
    KEY idx_fleet_location_pings_pinged_by (pinged_by),
    CONSTRAINT fk_fleet_location_pings_movement
        FOREIGN KEY (movement_id) REFERENCES movements (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_location_pings_car
        FOREIGN KEY (car_id) REFERENCES cars (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_location_pings_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_fleet_location_pings_pinged_by
        FOREIGN KEY (pinged_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Permissions (owner + supervisor by default; the supervisor is scoped
--    to his linked branches server-side, maintenance gets neither)
INSERT IGNORE INTO permissions (code, name_ar) VALUES
    ('fleet.view', 'عرض الأسطول الآن'),
    ('fleet.ping', 'مشاركة موقع رحلة جارية');

-- Owner: every permission (including the new fleet ones)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.code = 'owner';

-- Supervisor: fleet board + location ping (branch-scoped in api.php)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.code IN ('fleet.view', 'fleet.ping')
WHERE r.code = 'supervisor';
