-- Travitell Egypt — Feature 5: advance bookings + scheduling migration
-- Run once in phpMyAdmin on the live database before/with deploying the new
-- api.php + index.html. Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.
-- No generated columns (MariaDB error 1901 with FK columns).
--
-- Flow: a booking is created ahead of the trip (new -> confirmed ->
-- assigned car+driver, with overlap conflict detection against other
-- bookings and open movements), dispatched to the driver over WhatsApp
-- (wa.me link with a prefilled Arabic message; dispatched_at/by record
-- when the dispatch was prepared/opened — sending itself happens in the
-- dispatcher's WhatsApp until a WhatsApp Business API account exists),
-- then converted into a real movement linked by movements.booking_id
-- (unique: one movement per booking) inside an open shift at the branch.
-- Converting moves the booking to in_progress; closing the movement
-- completes it, cancelling the movement returns it to assigned.
-- duration_minutes is the expected trip length used for overlap checks.
-- requested_car_type is free text (cars carry a model, no type column).
-- expected_pay_method/expected_price are expectations only — the real
-- price/payment are finalised when the movement closes (room-only
-- branches force expected_pay_method='room' server-side).

SET NAMES utf8mb4;

-- 1) Bookings.
CREATE TABLE IF NOT EXISTS bookings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    branch_id INT UNSIGNED NOT NULL,
    client_name VARCHAR(150) NOT NULL,
    client_phone VARCHAR(50) NOT NULL DEFAULT '',
    room_no VARCHAR(50) NOT NULL DEFAULT '',
    pickup_at DATETIME NOT NULL,
    duration_minutes INT UNSIGNED NOT NULL DEFAULT 60,
    from_place VARCHAR(255) NOT NULL DEFAULT '',
    to_place VARCHAR(255) NOT NULL DEFAULT '',
    passengers INT UNSIGNED NULL DEFAULT NULL,
    notes TEXT NULL,
    requested_car_type VARCHAR(100) NOT NULL DEFAULT '',
    expected_pay_method ENUM('cash', 'visa', 'hotel', 'casino', 'room') NULL DEFAULT NULL,
    expected_price DECIMAL(12,2) NULL DEFAULT NULL,
    status ENUM('new', 'confirmed', 'assigned', 'in_progress', 'completed', 'cancelled', 'no_show')
        NOT NULL DEFAULT 'new',
    car_id INT UNSIGNED NULL DEFAULT NULL,
    driver_id INT UNSIGNED NULL DEFAULT NULL,
    dispatched_at DATETIME NULL DEFAULT NULL,
    dispatched_by INT UNSIGNED NULL DEFAULT NULL,
    cancel_reason VARCHAR(255) NULL DEFAULT NULL,
    created_by INT UNSIGNED NOT NULL,
    updated_by INT UNSIGNED NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_bookings_branch_pickup (branch_id, pickup_at),
    KEY idx_bookings_status_pickup (status, pickup_at),
    KEY idx_bookings_car_pickup (car_id, pickup_at),
    KEY idx_bookings_driver_pickup (driver_id, pickup_at),
    KEY idx_bookings_created_by (created_by),
    KEY idx_bookings_dispatched_by (dispatched_by),
    CONSTRAINT fk_bookings_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_bookings_car
        FOREIGN KEY (car_id) REFERENCES cars (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_bookings_driver
        FOREIGN KEY (driver_id) REFERENCES drivers (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_bookings_dispatched_by
        FOREIGN KEY (dispatched_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_bookings_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_bookings_updated_by
        FOREIGN KEY (updated_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Movements link back to the booking they were converted from
--    (NULL on ordinary movements; unique so a booking converts once).
ALTER TABLE movements
    ADD COLUMN IF NOT EXISTS booking_id INT UNSIGNED NULL DEFAULT NULL AFTER shift_id;
ALTER TABLE movements
    ADD UNIQUE INDEX IF NOT EXISTS uq_movements_booking (booking_id);

-- Foreign key, added only when missing (MariaDB has no
-- ADD CONSTRAINT IF NOT EXISTS in every version phpMyAdmin may meet).
SET @fk_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
                  WHERE CONSTRAINT_SCHEMA = DATABASE()
                    AND TABLE_NAME = 'movements'
                    AND CONSTRAINT_NAME = 'fk_movements_booking'
                    AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @fk_sql = IF(@fk_exists = 0,
    'ALTER TABLE movements ADD CONSTRAINT fk_movements_booking FOREIGN KEY (booking_id) REFERENCES bookings (id) ON UPDATE CASCADE ON DELETE SET NULL',
    'SELECT 1');
PREPARE fk_stmt FROM @fk_sql;
EXECUTE fk_stmt;
DEALLOCATE PREPARE fk_stmt;

-- 3) Permissions (owner + supervisor by default; the supervisor is scoped
--    to his linked branches server-side, maintenance gets neither)
INSERT IGNORE INTO permissions (code, name_ar) VALUES
    ('bookings.view', 'عرض الحجوزات'),
    ('bookings.manage', 'إدارة الحجوزات');

-- Owner: every permission (including the new booking ones)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.code = 'owner';

-- Supervisor: bookings view + manage (branch-scoped in api.php)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.code IN ('bookings.view', 'bookings.manage')
WHERE r.code = 'supervisor';
