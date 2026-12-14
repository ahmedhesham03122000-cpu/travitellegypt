-- Travitell Egypt — backend strengthening (migration 19)
-- 1) Generic owner-only alerts table: every collection edit persists
--    an alert of type 'collection_edit' (old/new snapshots in
--    details_json). Carried open movements are computed live into
--    the same bootstrap feed (type 'carried_movement', severity
--    'high' when out > 12 hours) and are not stored, so they can
--    never go stale. Supervisors never see this feed.
-- 2) Indexes backing the one-open-movement-per-car guard, the
--    monthly free/tourism summaries and the carried-movement list.
-- 3) Legacy pricing settings rows are deleted. The legacy columns
--    (branches.tariff_multiplier, movements/bookings
--    suggested_price + override_reason) are KEPT for history;
--    api.php contains no reference to them any more.
--
-- api.php also runs ensureV18Schema() once per authenticated request
-- (idempotent, guarded; it creates this table and these indexes),
-- so deploying code before this migration is safe; run this in
-- phpMyAdmin when convenient to make it explicit.
-- Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS alerts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    type VARCHAR(50) NOT NULL,
    severity VARCHAR(20) NOT NULL DEFAULT 'normal',
    title VARCHAR(255) NOT NULL DEFAULT '',
    message TEXT NULL,
    movement_id INT UNSIGNED NULL DEFAULT NULL,
    branch_id INT UNSIGNED NULL DEFAULT NULL,
    shift_id INT UNSIGNED NULL DEFAULT NULL,
    created_by INT UNSIGNED NULL DEFAULT NULL,
    details_json TEXT NULL,
    status ENUM('open', 'acknowledged', 'resolved') NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_alerts_type_status_created (type, status, created_at),
    KEY idx_alerts_movement (movement_id),
    KEY idx_alerts_branch (branch_id),
    CONSTRAINT fk_alerts_movement
        FOREIGN KEY (movement_id) REFERENCES movements (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_alerts_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_alerts_shift
        FOREIGN KEY (shift_id) REFERENCES shifts (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_alerts_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE movements
    ADD INDEX IF NOT EXISTS idx_movements_car_status (car_id, status);
ALTER TABLE movements
    ADD INDEX IF NOT EXISTS idx_movements_trip_type_date (trip_type, move_date);
ALTER TABLE movements
    ADD INDEX IF NOT EXISTS idx_movements_carried (carried_from_shift_id, status);

DELETE FROM settings WHERE setting_key IN (
    'tariff_base_egp', 'tariff_per_km_egp',
    'tariff_per_minute_egp', 'tariff_minimum_egp'
);
