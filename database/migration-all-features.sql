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
-- Travitell Egypt — Feature 3: shift-close photos migration
-- Run once in phpMyAdmin on the live database before/with deploying the new
-- api.php + index.html. Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.
-- No generated columns (MariaDB error 1901 with FK columns).
--
-- When a supervisor closes a shift they photograph (a) the counted
-- cash/custody and (b) the revenue sheet. Setting
-- shift_close_photos_required defaults to '1' (required; the owner can turn
-- it off from dashboard settings). Files are stored under
-- uploads/shift-close/ with random names and served only through the RBAC
-- api action shifts.close_photo (owner, the shift supervisor, or a
-- custody.view holder linked to the shift's branch). No new permission:
-- viewing reuses custody.view, uploading reuses shifts.close.

SET NAMES utf8mb4;

-- 1) One photo row per (shift, kind).
CREATE TABLE IF NOT EXISTS shift_close_photos (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    supervisor_id INT UNSIGNED NOT NULL,
    photo_kind ENUM('cash', 'revenue_sheet') NOT NULL,
    photo_path VARCHAR(255) NOT NULL,
    uploaded_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_shift_close_photos_shift_kind (shift_id, photo_kind),
    KEY idx_shift_close_photos_branch (branch_id),
    KEY idx_shift_close_photos_supervisor (supervisor_id),
    KEY idx_shift_close_photos_uploaded_by (uploaded_by),
    CONSTRAINT fk_shift_close_photos_shift
        FOREIGN KEY (shift_id) REFERENCES shifts (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_shift_close_photos_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_shift_close_photos_supervisor
        FOREIGN KEY (supervisor_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_shift_close_photos_uploaded_by
        FOREIGN KEY (uploaded_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Required-by-default toggle (INSERT IGNORE keeps the owner-set value).
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('shift_close_photos_required', '1');
-- Travitell Egypt — Feature 4: device fingerprint per employee migration
-- Run once in phpMyAdmin on the live database before/with deploying the new
-- api.php + index.html. Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.
-- No generated columns (MariaDB error 1901 with FK columns).
--
-- Flow: the browser generates a persistent device UUID in localStorage and
-- sends it (with user agent, platform and screen) on login and attendance
-- check-in/out; the server stores only its SHA-256 hash in user_devices.
-- The FIRST device seen for a user is auto-approved (baseline, approved_by
-- stays NULL = system). Every later new device starts 'pending': login and
-- attendance are still allowed, but the owner gets an alert (devices.view)
-- and attendance records carry the pending device reference + status
-- snapshot until the owner approves or blocks it (devices.manage, owner by
-- default). A 'blocked' device cannot log in or record attendance (clear
-- Arabic error); blocking takes effect at the next login and immediately
-- for attendance. Honest limit: this is a browser fingerprint — clearing
-- site data or using another browser looks like a brand-new device (which
-- then shows up as pending for the owner).

SET NAMES utf8mb4;

-- 1) One row per (user, device UUID hash).
CREATE TABLE IF NOT EXISTS user_devices (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    device_uuid_hash CHAR(64) NOT NULL,
    user_agent VARCHAR(500) NULL DEFAULT NULL,
    platform VARCHAR(100) NULL DEFAULT NULL,
    screen VARCHAR(32) NULL DEFAULT NULL,
    status ENUM('approved', 'pending', 'blocked') NOT NULL DEFAULT 'pending',
    seen_count INT UNSIGNED NOT NULL DEFAULT 0,
    last_ip VARCHAR(45) NULL DEFAULT NULL,
    first_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    approved_by INT UNSIGNED NULL DEFAULT NULL,
    approved_at DATETIME NULL DEFAULT NULL,
    blocked_by INT UNSIGNED NULL DEFAULT NULL,
    blocked_at DATETIME NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_devices_user_hash (user_id, device_uuid_hash),
    KEY idx_user_devices_status_seen (status, last_seen_at),
    KEY idx_user_devices_approved_by (approved_by),
    KEY idx_user_devices_blocked_by (blocked_by),
    CONSTRAINT fk_user_devices_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_user_devices_approved_by
        FOREIGN KEY (approved_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_user_devices_blocked_by
        FOREIGN KEY (blocked_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Attendance records reference the device used, with the device status
--    snapshot at record time (NULL on pre-feature rows / no fingerprint).
ALTER TABLE attendance_records
    ADD COLUMN IF NOT EXISTS user_device_id INT UNSIGNED NULL DEFAULT NULL AFTER device_info;
ALTER TABLE attendance_records
    ADD COLUMN IF NOT EXISTS device_status ENUM('approved', 'pending', 'blocked') NULL DEFAULT NULL AFTER user_device_id;
ALTER TABLE attendance_records
    ADD INDEX IF NOT EXISTS idx_attendance_user_device (user_device_id);

-- Foreign key, added only when missing (MariaDB has no
-- ADD CONSTRAINT IF NOT EXISTS in every version phpMyAdmin may meet).
SET @fk_exists = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
                  WHERE CONSTRAINT_SCHEMA = DATABASE()
                    AND TABLE_NAME = 'attendance_records'
                    AND CONSTRAINT_NAME = 'fk_attendance_user_device'
                    AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @fk_sql = IF(@fk_exists = 0,
    'ALTER TABLE attendance_records ADD CONSTRAINT fk_attendance_user_device FOREIGN KEY (user_device_id) REFERENCES user_devices (id) ON UPDATE CASCADE ON DELETE SET NULL',
    'SELECT 1');
PREPARE fk_stmt FROM @fk_sql;
EXECUTE fk_stmt;
DEALLOCATE PREPARE fk_stmt;

-- 3) Permissions (owner-visible by default; the manager may open them for a
--    specific user from the permissions screen — no supervisor/maintenance
--    role default; a granted non-owner only sees/manages devices of users
--    sharing his branches, plus his own)
INSERT IGNORE INTO permissions (code, name_ar) VALUES
    ('devices.view', 'عرض أجهزة الموظفين'),
    ('devices.manage', 'اعتماد وحظر أجهزة الموظفين');

-- Owner: every permission (including the new device ones)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.code = 'owner';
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
-- Travitell Egypt — Feature 10: hotel/casino receivables reconciliation
-- Run once in phpMyAdmin on the live database before/with deploying the new
-- api.php + index.html. Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.
-- No generated columns (MariaDB error 1901 with FK columns).
--
-- Monthly statement per hotel branch / casino branch: opening balance,
-- charged movements (room / hotel credit / casino credit detail lines),
-- payments received, closing balance, plus aging buckets (current,
-- 1-30, 31-60, over 60 days unpaid) as of the period end. A casino
-- receivable is attributed to the casino branch whose code matches the
-- movement casino_code; room/hotel receivables stay on their hotel
-- branch. Statement generation is recorded in receivable_statements
-- (branch, period, generated_by/at, totals + aging snapshot columns and
-- the full detail in snapshot_text) so reprints are consistent, and a
-- statement can be marked sent manually (whatsapp / email / manual).
-- Alerts: branches.receivables_alert_threshold_egp is the owner-set
-- balance threshold per branch and settings
-- receivables_aging_alert_days is the aging limit in days — BOTH
-- default to 0 = alert off until the owner sets real values in the
-- dashboard settings card (no invented limits).
-- No new permission: receivables.view reads statements,
-- receivables.manage generates them and marks them sent; supervisors
-- are branch-scoped and maintenance never sees financials.

SET NAMES utf8mb4;

-- 1) Per-branch balance alert threshold (0 = off).
ALTER TABLE branches
    ADD COLUMN IF NOT EXISTS receivables_alert_threshold_egp DECIMAL(12,2) NOT NULL DEFAULT 0
    AFTER tariff_multiplier;

-- 2) Generated statements with totals/aging snapshot + detail text.
CREATE TABLE IF NOT EXISTS receivable_statements (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    branch_id INT UNSIGNED NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    opening_balance DECIMAL(12,2) NOT NULL DEFAULT 0,
    charges_total DECIMAL(12,2) NOT NULL DEFAULT 0,
    payments_total DECIMAL(12,2) NOT NULL DEFAULT 0,
    closing_balance DECIMAL(12,2) NOT NULL DEFAULT 0,
    charges_count INT UNSIGNED NOT NULL DEFAULT 0,
    payments_count INT UNSIGNED NOT NULL DEFAULT 0,
    aging_current DECIMAL(12,2) NOT NULL DEFAULT 0,
    aging_1_30 DECIMAL(12,2) NOT NULL DEFAULT 0,
    aging_31_60 DECIMAL(12,2) NOT NULL DEFAULT 0,
    aging_over_60 DECIMAL(12,2) NOT NULL DEFAULT 0,
    snapshot_text TEXT NULL,
    generated_by INT UNSIGNED NOT NULL,
    generated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at DATETIME NULL DEFAULT NULL,
    sent_by INT UNSIGNED NULL DEFAULT NULL,
    sent_channel ENUM('whatsapp', 'email', 'manual') NULL DEFAULT NULL,
    sent_note VARCHAR(255) NULL DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_receivable_statements_branch_period (branch_id, period_start),
    KEY idx_receivable_statements_generated_by (generated_by),
    KEY idx_receivable_statements_sent_by (sent_by),
    CONSTRAINT fk_receivable_statements_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_receivable_statements_generated_by
        FOREIGN KEY (generated_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_receivable_statements_sent_by
        FOREIGN KEY (sent_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Aging alert limit in days (INSERT IGNORE keeps an owner-set value
--    on re-run). 0 = alert off.
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('receivables_aging_alert_days', '0');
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
-- Travitell Egypt — Feature 14: full car file (dossier)
-- Run once in phpMyAdmin on the live database before/with deploying the new
-- api.php + index.html. Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.
-- No generated columns (MariaDB error 1901 with FK columns).
--
-- The dossier extends the QR car history (qr.history now also returns
-- carFile, so this migration is required before/with deploy):
--   * car_attachments: car photos (multiple, camera/file) and document
--     scans (license / insurance / other; image or PDF). Files live under
--     uploads/cars/ with random names, created by api.php on first upload
--     with the shared uploads/.htaccess script guard, and are served only
--     through GET cars.file_attachment (cars.view + car/branch scope);
--     the stored path is never exposed. License/insurance expiry dates
--     stay on cars.license_exp / cars.insurance_exp (Feature 13) and are
--     shown next to the documents with their due status.
--   * car_violations: fines log (date, amount, authority, reference,
--     description, driver if known, paid status + paid date).
--   * car_fuel_entries: manual fuel log (date, liters, cost, odometer,
--     full-tank flag, driver if known). Shift fuel expenses remain in
--     shift_expenses (cost only — no liters/odometer), are listed in the
--     dossier separately, and never enter the consumption calculation or
--     get summed with the manual log (double-counting guard).
-- Consumption (L/100km) is computed server-side: full-tank intervals
-- first (liters added after one full tank up to and including the next
-- full tank, over the odometer distance; intervals under 20 km are
-- ignored as noise), otherwise consecutive odometer intervals (liters
-- of the later entry over the distance). Below that the dossier says
-- data is insufficient instead of guessing. Outlier flag: consumption
-- more than 30% above the median of the OTHER cars, only with at least
-- 3 other cars with sufficient data and at least 2 intervals for this
-- car. No demo/seed rows are created by this migration.
-- Permissions: no new permission codes. Viewing the dossier needs
-- cars.view + car/branch scope (supervisor: linked branches only;
-- owner/maintenance: all cars). Managing uploads/violations/fuel needs
-- cars.manage OR maintenance.manage (owner + maintenance by default;
-- supervisor is view-only unless the owner grants one of them per
-- person). Maintenance sees fuel/violation/maintenance-cost totals in
-- the dossier, but movement prices/payment/client stay hidden as before.
SET NAMES utf8mb4;

-- Feature 14: full car file (dossier). Attachments are car photos and
-- document scans (license / insurance / other) stored under uploads/cars/
-- with random names and served only through the RBAC api action
-- cars.file_attachment; file_path is never exposed. Violations/fines and
-- the manual fuel log (liters + cost + odometer + full-tank flag) are
-- per-car logs; shift fuel expenses stay in shift_expenses (cost only,
-- no liters/odometer) and are shown separately, never merged into the
-- consumption calculation. Viewing needs cars.view + car/branch scope;
-- managing needs cars.manage OR maintenance.manage (owner/maintenance
-- by default, supervisor view-only unless granted one of them).
CREATE TABLE IF NOT EXISTS car_attachments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    car_id INT UNSIGNED NOT NULL,
    kind ENUM('photo', 'license', 'insurance', 'other_doc') NOT NULL DEFAULT 'photo',
    file_path VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL DEFAULT '',
    mime_type VARCHAR(100) NOT NULL DEFAULT '',
    file_size INT UNSIGNED NOT NULL DEFAULT 0,
    caption VARCHAR(255) NOT NULL DEFAULT '',
    uploaded_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_car_attachments_car_kind (car_id, kind, created_at),
    KEY idx_car_attachments_uploaded_by (uploaded_by),
    CONSTRAINT fk_car_attachments_car
        FOREIGN KEY (car_id) REFERENCES cars (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_car_attachments_uploaded_by
        FOREIGN KEY (uploaded_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS car_violations (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    car_id INT UNSIGNED NOT NULL,
    driver_id INT UNSIGNED NULL DEFAULT NULL,
    violation_date DATE NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    authority VARCHAR(150) NOT NULL DEFAULT '',
    reference_no VARCHAR(100) NOT NULL DEFAULT '',
    description VARCHAR(500) NOT NULL DEFAULT '',
    is_paid TINYINT(1) NOT NULL DEFAULT 0,
    paid_date DATE NULL DEFAULT NULL,
    notes VARCHAR(500) NOT NULL DEFAULT '',
    created_by INT UNSIGNED NOT NULL,
    updated_by INT UNSIGNED NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_car_violations_car_date (car_id, violation_date),
    KEY idx_car_violations_driver (driver_id),
    KEY idx_car_violations_created_by (created_by),
    KEY idx_car_violations_updated_by (updated_by),
    CONSTRAINT fk_car_violations_car
        FOREIGN KEY (car_id) REFERENCES cars (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_car_violations_driver
        FOREIGN KEY (driver_id) REFERENCES drivers (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_car_violations_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_car_violations_updated_by
        FOREIGN KEY (updated_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS car_fuel_entries (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    car_id INT UNSIGNED NOT NULL,
    driver_id INT UNSIGNED NULL DEFAULT NULL,
    entry_date DATE NOT NULL,
    liters DECIMAL(10,2) NOT NULL DEFAULT 0,
    cost DECIMAL(12,2) NOT NULL DEFAULT 0,
    odometer DECIMAL(12,1) NOT NULL DEFAULT 0,
    is_full_tank TINYINT(1) NOT NULL DEFAULT 0,
    notes VARCHAR(500) NOT NULL DEFAULT '',
    created_by INT UNSIGNED NOT NULL,
    updated_by INT UNSIGNED NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_car_fuel_entries_car_date (car_id, entry_date, odometer),
    KEY idx_car_fuel_entries_driver (driver_id),
    KEY idx_car_fuel_entries_created_by (created_by),
    KEY idx_car_fuel_entries_updated_by (updated_by),
    CONSTRAINT fk_car_fuel_entries_car
        FOREIGN KEY (car_id) REFERENCES cars (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_car_fuel_entries_driver
        FOREIGN KEY (driver_id) REFERENCES drivers (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_car_fuel_entries_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_car_fuel_entries_updated_by
        FOREIGN KEY (updated_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Travitell Egypt — Feature 15: client tracking link
-- Run once in phpMyAdmin on the live database before/with deploying the
-- new api.php + index.html + track.html. Idempotent: safe to re-run.
-- MariaDB / MySQL, utf8mb4. No generated columns (MariaDB error 1901
-- with FK columns), no CHECK constraints.
--
-- Staff generate a public token link for one booking (confirmed /
-- assigned / in progress) OR one open movement. The link opens the
-- lightweight public page track.html?token=... with NO login; it calls
-- api.php?action=track.view with the token only and shows just: trip
-- status, car model + plate, driver FIRST name, branch, pickup time,
-- from/to, and the last manually shared location ping (Feature 6) with
-- a map link + age when one exists. It never shows price, phone, room
-- number, other clients, or internal notes.
--
-- Security model:
--   * The token is 32 random bytes (random_bytes, hex) and ONLY its
--     SHA-256 hash is stored (token_hash). The raw token/URL is returned
--     to staff exactly once at generation; it cannot be read back, so a
--     lost link is regenerated — regeneration revokes the previous
--     active link for the same booking/movement.
--   * Exactly one of booking_id / movement_id is set (enforced in
--     api.php). branch_id is denormalized for branch-scoped RBAC:
--     generating/revoking a booking link needs bookings.manage, a
--     movement link needs movements.manage, always inside the caller's
--     branch scope (owner: all branches). Both actions are audited;
--     the token itself is never written to the audit log.
--   * Expiry: expires_at is the stored cap — booking links expire at
--     pickup + 24 hours (at least generation + 12 hours), movement links
--     at expected return + 2 hours when recorded, otherwise generation
--     + 12 hours. api.php additionally stops showing a trip 2 hours
--     after it completed/closed, even if expires_at is later. Revoked
--     or expired links answer with an honest Arabic message and no data.
--   * tracking_attempts rate-limits token guessing on the public
--     endpoint (login_attempts pattern): failed lookups are counted per
--     IP and further tries are refused with 429 after the limit inside
--     the window. Successful views only bump last_viewed_at/view_count
--     on the link row.
-- No new permission codes and no demo/seed rows are created.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS tracking_links (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id INT UNSIGNED NULL DEFAULT NULL,
    movement_id INT UNSIGNED NULL DEFAULT NULL,
    branch_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME NULL DEFAULT NULL,
    revoked_by INT UNSIGNED NULL DEFAULT NULL,
    created_by INT UNSIGNED NOT NULL,
    last_viewed_at DATETIME NULL DEFAULT NULL,
    view_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tracking_links_token_hash (token_hash),
    KEY idx_tracking_links_booking (booking_id, revoked_at, expires_at),
    KEY idx_tracking_links_movement (movement_id, revoked_at, expires_at),
    KEY idx_tracking_links_branch (branch_id),
    KEY idx_tracking_links_created_by (created_by),
    KEY idx_tracking_links_revoked_by (revoked_by),
    CONSTRAINT fk_tracking_links_booking
        FOREIGN KEY (booking_id) REFERENCES bookings (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_tracking_links_movement
        FOREIGN KEY (movement_id) REFERENCES movements (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_tracking_links_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_tracking_links_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_tracking_links_revoked_by
        FOREIGN KEY (revoked_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tracking_attempts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip_address VARCHAR(45) NOT NULL,
    success TINYINT(1) NOT NULL DEFAULT 0,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_tracking_attempts_ip_time (ip_address, attempted_at),
    KEY idx_tracking_attempts_attempted_at (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Travitell Egypt — Feature 16: post-trip rating
-- Run once in phpMyAdmin on the live database before/with deploying the
-- new api.php + index.html + rate.html. Idempotent: safe to re-run.
-- MariaDB / MySQL, utf8mb4. No generated columns (MariaDB error 1901
-- with FK columns), no CHECK constraints.
--
-- After a trip completes (movement closed / booking completed) staff
-- generate a public rating link and send it to the client on WhatsApp
-- (wa.me prefilled message built in the UI; sending happens in the
-- sender's WhatsApp). Upgrade path: when the client contracts a
-- WhatsApp Business API account, the same link can be sent
-- automatically from the server with an approved template — the token
-- and rating tables below need no change for that.
--
-- Security model (separate rating token table on purpose — a tracking
-- token can never rate and a rating token can never track):
--   * rating_links holds ONLY the SHA-256 hash of a 32-random-byte
--     token; the raw token/URL (rate.html?token=...) is returned to
--     staff exactly once at generation and is never stored or audited.
--     Regeneration revokes every previous active rating link for the
--     same trip (booking and its converted movement are one trip, so
--     both ids are stored when known).
--   * A link is generated only for a completed trip (closed movement
--     or completed booking with a driver), expires 7 days after
--     generation, and can be revoked by staff. Generating needs
--     bookings.manage (booking) or movements.manage (movement),
--     always branch-scoped; both actions are audited.
--   * The public page shows only the driver FIRST name, the trip
--     date and the branch — never price, phone, room, route or notes.
--     Submitting is token-only (no login), 1-5 stars + optional
--     comment, and trip_ratings has UNIQUE keys on movement_id and
--     booking_id (NULLs exempt) so one trip gets exactly one rating.
--   * rating_attempts rate-limits token guessing on the public
--     endpoints (tracking_attempts pattern, per IP).
--   * trip_ratings denormalizes branch_id + driver_id for
--     branch-scoped lists and driver averages. comment_hidden is the
--     moderation flag (hide/unhide a comment, audited); the stars
--     themselves are never edited or deleted by moderation.
--   * New permissions ratings.view / ratings.manage: owner +
--     supervisor by default (supervisor branch-scoped server-side,
--     maintenance neither). A low rating (<= 2 stars) alerts the
--     owner in the bell/dashboard via bootstrap.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS rating_links (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id INT UNSIGNED NULL DEFAULT NULL,
    movement_id INT UNSIGNED NULL DEFAULT NULL,
    branch_id INT UNSIGNED NOT NULL,
    driver_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME NULL DEFAULT NULL,
    revoked_by INT UNSIGNED NULL DEFAULT NULL,
    used_at DATETIME NULL DEFAULT NULL,
    created_by INT UNSIGNED NOT NULL,
    last_viewed_at DATETIME NULL DEFAULT NULL,
    view_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rating_links_token_hash (token_hash),
    KEY idx_rating_links_booking (booking_id, revoked_at, expires_at),
    KEY idx_rating_links_movement (movement_id, revoked_at, expires_at),
    KEY idx_rating_links_branch (branch_id),
    KEY idx_rating_links_driver (driver_id),
    KEY idx_rating_links_created_by (created_by),
    KEY idx_rating_links_revoked_by (revoked_by),
    CONSTRAINT fk_rating_links_booking
        FOREIGN KEY (booking_id) REFERENCES bookings (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_rating_links_movement
        FOREIGN KEY (movement_id) REFERENCES movements (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_rating_links_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_rating_links_driver
        FOREIGN KEY (driver_id) REFERENCES drivers (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_rating_links_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_rating_links_revoked_by
        FOREIGN KEY (revoked_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trip_ratings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    rating_link_id INT UNSIGNED NULL DEFAULT NULL,
    booking_id INT UNSIGNED NULL DEFAULT NULL,
    movement_id INT UNSIGNED NULL DEFAULT NULL,
    branch_id INT UNSIGNED NOT NULL,
    driver_id INT UNSIGNED NOT NULL,
    stars TINYINT UNSIGNED NOT NULL,
    comment VARCHAR(1000) NOT NULL DEFAULT '',
    comment_hidden TINYINT(1) NOT NULL DEFAULT 0,
    comment_hidden_by INT UNSIGNED NULL DEFAULT NULL,
    comment_hidden_at DATETIME NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trip_ratings_movement (movement_id),
    UNIQUE KEY uq_trip_ratings_booking (booking_id),
    UNIQUE KEY uq_trip_ratings_link (rating_link_id),
    KEY idx_trip_ratings_driver (driver_id, created_at),
    KEY idx_trip_ratings_branch (branch_id, created_at),
    KEY idx_trip_ratings_stars (stars, created_at),
    KEY idx_trip_ratings_hidden_by (comment_hidden_by),
    CONSTRAINT fk_trip_ratings_link
        FOREIGN KEY (rating_link_id) REFERENCES rating_links (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_trip_ratings_booking
        FOREIGN KEY (booking_id) REFERENCES bookings (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_trip_ratings_movement
        FOREIGN KEY (movement_id) REFERENCES movements (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_trip_ratings_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_trip_ratings_driver
        FOREIGN KEY (driver_id) REFERENCES drivers (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_trip_ratings_hidden_by
        FOREIGN KEY (comment_hidden_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rating_attempts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip_address VARCHAR(45) NOT NULL,
    success TINYINT(1) NOT NULL DEFAULT 0,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rating_attempts_ip_time (ip_address, attempted_at),
    KEY idx_rating_attempts_attempted_at (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Permissions (owner + supervisor by default; the supervisor is scoped
-- to his linked branches server-side, maintenance gets neither)
INSERT IGNORE INTO permissions (code, name_ar) VALUES
    ('ratings.view', 'عرض تقييمات العملاء'),
    ('ratings.manage', 'إشراف تعليقات التقييمات');

-- Owner: every permission (including the new rating ones)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.code = 'owner';

-- Supervisor: ratings view + comment moderation (branch-scoped)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.code IN ('ratings.view', 'ratings.manage')
WHERE r.code = 'supervisor';
