-- Travitell Egypt — Feature 1: odometer-gap smart alert migration
-- Run once in phpMyAdmin on the live database before/with deploying the new
-- api.php + index.html. Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.
-- No generated columns (MariaDB error 1901 with FK columns).

SET NAMES utf8mb4;

-- 1) Odometer-gap alerts: one row per movement whose km_out differs from the
--    car's previous closed movement km_in (reason required to proceed).
CREATE TABLE IF NOT EXISTS odometer_alerts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    movement_id INT UNSIGNED NOT NULL,
    previous_movement_id INT UNSIGNED NULL DEFAULT NULL,
    car_id INT UNSIGNED NOT NULL,
    shift_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    supervisor_id INT UNSIGNED NOT NULL,
    created_by INT UNSIGNED NOT NULL,
    expected_km DECIMAL(12,1) NOT NULL,
    actual_km DECIMAL(12,1) NOT NULL,
    diff_km DECIMAL(12,1) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    status ENUM('open', 'acknowledged', 'resolved') NOT NULL DEFAULT 'open',
    acknowledged_by INT UNSIGNED NULL DEFAULT NULL,
    acknowledged_at DATETIME NULL DEFAULT NULL,
    resolved_by INT UNSIGNED NULL DEFAULT NULL,
    resolved_at DATETIME NULL DEFAULT NULL,
    resolution_note VARCHAR(500) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_odometer_alerts_movement (movement_id),
    KEY idx_odometer_alerts_status_created (status, created_at),
    KEY idx_odometer_alerts_car (car_id),
    KEY idx_odometer_alerts_shift (shift_id),
    KEY idx_odometer_alerts_branch (branch_id),
    KEY idx_odometer_alerts_supervisor (supervisor_id),
    KEY idx_odometer_alerts_previous_movement (previous_movement_id),
    KEY idx_odometer_alerts_created_by (created_by),
    KEY idx_odometer_alerts_acknowledged_by (acknowledged_by),
    KEY idx_odometer_alerts_resolved_by (resolved_by),
    CONSTRAINT fk_odometer_alerts_movement
        FOREIGN KEY (movement_id) REFERENCES movements (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_odometer_alerts_previous_movement
        FOREIGN KEY (previous_movement_id) REFERENCES movements (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_odometer_alerts_car
        FOREIGN KEY (car_id) REFERENCES cars (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_odometer_alerts_shift
        FOREIGN KEY (shift_id) REFERENCES shifts (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_odometer_alerts_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_odometer_alerts_supervisor
        FOREIGN KEY (supervisor_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_odometer_alerts_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_odometer_alerts_acknowledged_by
        FOREIGN KEY (acknowledged_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_odometer_alerts_resolved_by
        FOREIGN KEY (resolved_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Permissions (owner-visible by default; the manager may open them for a
--    specific user from the permissions screen — no supervisor role default)
INSERT IGNORE INTO permissions (code, name_ar) VALUES
    ('alerts.view', 'عرض تنبيهات فرق العداد'),
    ('alerts.manage', 'اعتماد وحل تنبيهات فرق العداد');

-- Owner: every permission (including the new odometer-alert ones)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.code = 'owner';
