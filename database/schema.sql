-- Travitell Egypt backend schema
-- Hostinger shared hosting, PHP 8 and MySQL or MariaDB
-- InnoDB with utf8mb4_unicode_ci throughout

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS roles (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(50) NOT NULL,
    name_ar VARCHAR(100) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_roles_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS permissions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(100) NOT NULL,
    name_ar VARCHAR(150) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_permissions_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS role_permissions (
    role_id INT UNSIGNED NOT NULL,
    permission_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (role_id, permission_id),
    KEY idx_role_permissions_permission (permission_id),
    CONSTRAINT fk_role_permissions_role
        FOREIGN KEY (role_id) REFERENCES roles (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_role_permissions_permission
        FOREIGN KEY (permission_id) REFERENCES permissions (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(150) NOT NULL,
    username VARCHAR(100) NOT NULL,
    password_hash VARCHAR(255) NULL DEFAULT NULL,
    must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    role_id INT UNSIGNED NOT NULL,
    last_login_at DATETIME NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_username (username),
    KEY idx_users_role (role_id),
    KEY idx_users_active (is_active),
    CONSTRAINT fk_users_role
        FOREIGN KEY (role_id) REFERENCES roles (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_permissions (
    user_id INT UNSIGNED NOT NULL,
    permission_id INT UNSIGNED NOT NULL,
    granted TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (user_id, permission_id),
    KEY idx_user_permissions_permission (permission_id),
    CONSTRAINT fk_user_permissions_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_user_permissions_permission
        FOREIGN KEY (permission_id) REFERENCES permissions (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS branches (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(150) NOT NULL,
    type ENUM('hotel', 'casino') NOT NULL DEFAULT 'hotel',
    code VARCHAR(20) NULL DEFAULT NULL,
    pay_rule ENUM('all', 'room') NOT NULL DEFAULT 'room',
    latitude DECIMAL(10,7) NULL DEFAULT NULL,
    longitude DECIMAL(10,7) NULL DEFAULT NULL,
    geofence_radius_m INT UNSIGNED NULL DEFAULT NULL,
    daily_target DECIMAL(12,2) NOT NULL DEFAULT 0,
    -- Legacy column kept for history; api.php never reads or writes it.
    tariff_multiplier DECIMAL(6,3) NOT NULL DEFAULT 1.000,
    -- Feature 10: owner-set receivables balance alert threshold per
    -- branch (hotel or casino). 0 = alert off until the owner sets a
    -- real threshold in the dashboard settings card.
    receivables_alert_threshold_egp DECIMAL(12,2) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_branches_code (code),
    KEY idx_branches_type_active (type, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_branches (
    user_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, branch_id),
    KEY idx_user_branches_branch (branch_id),
    CONSTRAINT fk_user_branches_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_user_branches_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cars (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    branch_id INT UNSIGNED NOT NULL,
    plate VARCHAR(50) NOT NULL,
    model VARCHAR(150) NOT NULL DEFAULT '',
    base_status ENUM('available', 'maintenance') NOT NULL DEFAULT 'available',
    odometer DECIMAL(12,1) NOT NULL DEFAULT 0,
    last_service_km DECIMAL(12,1) NOT NULL DEFAULT 0,
    service_every DECIMAL(12,1) NOT NULL DEFAULT 10000,
    license_exp DATE NULL DEFAULT NULL,
    -- Feature 13: insurance expiry sits next to license_exp; both NULL
    -- until staff enter the real dates (never invented).
    insurance_exp DATE NULL DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cars_plate (plate),
    KEY idx_cars_branch_active (branch_id, is_active),
    KEY idx_cars_base_status (base_status),
    CONSTRAINT fk_cars_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS drivers (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    branch_id INT UNSIGNED NOT NULL,
    name VARCHAR(150) NOT NULL,
    phone VARCHAR(50) NOT NULL DEFAULT '',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_drivers_branch_active (branch_id, is_active),
    CONSTRAINT fk_drivers_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Feature 5: advance bookings + scheduling. A booking is created ahead of
-- the trip (status new -> confirmed -> assigned), dispatched to the driver
-- over WhatsApp (dispatched_at/by), then converted into a real movement
-- (movements.booking_id, unique: one movement per booking) which moves it
-- to in_progress; closing that movement completes the booking, cancelling
-- it returns the booking to assigned. duration_minutes is the expected
-- trip length used for overlap/conflict detection between bookings.
-- requested_car_type is free text (cars carry a model, no type column).
-- expected_pay_method/expected_price are expectations only — the real
-- price/payment are finalised when the movement closes (room-only
-- branches force expected_pay_method='room' server-side).
-- estimated_km is an optional planning estimate. The legacy
-- suggested_price / override_reason columns below are kept for
-- history only; api.php never reads or writes them.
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
    estimated_km DECIMAL(12,1) NULL DEFAULT NULL,
    suggested_price DECIMAL(12,2) NULL DEFAULT NULL,
    override_reason VARCHAR(500) NULL DEFAULT NULL,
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

CREATE TABLE IF NOT EXISTS shifts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    serial INT NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    supervisor_id INT UNSIGNED NOT NULL,
    shift_date DATE NOT NULL,
    shift_type ENUM('morning', 'evening') NOT NULL,
    status ENUM('open', 'closed') NOT NULL DEFAULT 'open',
    custody_in_egp DECIMAL(12,2) NOT NULL DEFAULT 0,
    custody_in_usd DECIMAL(12,2) NOT NULL DEFAULT 0,
    custody_in_eur DECIMAL(12,2) NOT NULL DEFAULT 0,
    counted_egp DECIMAL(12,2) NULL DEFAULT NULL,
    counted_usd DECIMAL(12,2) NULL DEFAULT NULL,
    counted_eur DECIMAL(12,2) NULL DEFAULT NULL,
    -- Carried custody balance at close (= expected, may be negative:
    -- expenses stay with the custody and roll to the next shift).
    custody_out_egp DECIMAL(12,2) NULL DEFAULT NULL,
    custody_out_usd DECIMAL(12,2) NULL DEFAULT NULL,
    custody_out_eur DECIMAL(12,2) NULL DEFAULT NULL,
    receiver_id INT UNSIGNED NULL DEFAULT NULL,
    handover_note VARCHAR(255) NULL DEFAULT NULL,
    handover_confirmed_at DATETIME NULL DEFAULT NULL,
    opened_by INT UNSIGNED NOT NULL,
    closed_by INT UNSIGNED NULL DEFAULT NULL,
    opened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_at DATETIME NULL DEFAULT NULL,
    -- One open shift per branch/date/type is enforced in api.php
    -- (actionShiftsOpen, inside a transaction with the branch row locked
    -- FOR UPDATE). A generated-column unique key cannot be used here:
    -- MariaDB rejects generated columns that reference FK columns
    -- (error 1901 on branch_id).
    PRIMARY KEY (id),
    UNIQUE KEY uq_shifts_serial (serial),
    KEY idx_shifts_branch_date_type (branch_id, shift_date, shift_type),
    KEY idx_shifts_supervisor (supervisor_id),
    KEY idx_shifts_status_date (status, shift_date),
    KEY idx_shifts_receiver (receiver_id),
    KEY idx_shifts_opened_by (opened_by),
    KEY idx_shifts_closed_by (closed_by),
    CONSTRAINT fk_shifts_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_shifts_supervisor
        FOREIGN KEY (supervisor_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_shifts_receiver
        FOREIGN KEY (receiver_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_shifts_opened_by
        FOREIGN KEY (opened_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_shifts_closed_by
        FOREIGN KEY (closed_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS movements (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id INT UNSIGNED NOT NULL,
    booking_id INT UNSIGNED NULL DEFAULT NULL,
    car_id INT UNSIGNED NOT NULL,
    driver_id INT UNSIGNED NOT NULL,
    move_date DATE NOT NULL,
    out_time VARCHAR(20) NOT NULL,
    in_time VARCHAR(20) NULL DEFAULT NULL,
    out_at DATETIME NULL DEFAULT NULL,
    expected_return_at DATETIME NULL DEFAULT NULL,
    km_out DECIMAL(12,1) NOT NULL DEFAULT 0,
    km_in DECIMAL(12,1) NULL DEFAULT NULL,
    from_place VARCHAR(255) NOT NULL DEFAULT '',
    to_place VARCHAR(255) NOT NULL DEFAULT '',
    price DECIMAL(12,2) NULL DEFAULT NULL,
    -- estimated_km / estimated_duration_minutes are optional planning
    -- estimates. The legacy suggested_price / override_reason columns
    -- are kept for history only; api.php never reads or writes them.
    estimated_km DECIMAL(12,1) NULL DEFAULT NULL,
    estimated_duration_minutes INT UNSIGNED NULL DEFAULT NULL,
    suggested_price DECIMAL(12,2) NULL DEFAULT NULL,
    override_reason VARCHAR(500) NULL DEFAULT NULL,
    currency ENUM('EGP', 'USD', 'EUR') NOT NULL DEFAULT 'EGP',
    pay_method ENUM('cash', 'visa', 'hotel', 'casino', 'room') NULL DEFAULT NULL,
    casino_code VARCHAR(10) NULL DEFAULT NULL,
    client_ref VARCHAR(255) NULL DEFAULT NULL,
    receipt_no VARCHAR(50) NULL DEFAULT NULL,
    notes TEXT NULL,
    status ENUM('open', 'closed', 'cancelled') NOT NULL DEFAULT 'open',
    cancel_reason VARCHAR(255) NULL DEFAULT NULL,
    commission_rate DECIMAL(5,2) NULL DEFAULT NULL,
    commission_amount DECIMAL(12,2) NULL DEFAULT NULL,
    -- Migration 18 (voice notes): trip_type paid/free/tourism;
    -- end_state returned/outside («إنهاء عند العميل» — chained orders
    -- via parent_movement_id); carried_from_shift_id = origin shift
    -- when an open movement is carried into the next shift;
    -- beneficiary for free orders; daily_value for tourism daily;
    -- collection_edited flags a post-close collection edit.
    -- pay_method/currency above are the split-payment summary
    -- (majority method / single-or-EGP currency); the real lines
    -- live in movement_payments.
    trip_type VARCHAR(20) NOT NULL DEFAULT 'paid',
    end_state VARCHAR(20) NULL DEFAULT NULL,
    parent_movement_id INT UNSIGNED NULL DEFAULT NULL,
    carried_from_shift_id INT UNSIGNED NULL DEFAULT NULL,
    beneficiary VARCHAR(255) NULL DEFAULT NULL,
    daily_value DECIMAL(12,2) NULL DEFAULT NULL,
    collection_edited TINYINT(1) NOT NULL DEFAULT 0,
    created_by INT UNSIGNED NOT NULL,
    closed_by INT UNSIGNED NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_movements_booking (booking_id),
    KEY idx_movements_parent (parent_movement_id),
    KEY idx_movements_trip_type (trip_type),
    KEY idx_movements_car_status (car_id, status),
    KEY idx_movements_trip_type_date (trip_type, move_date),
    KEY idx_movements_carried (carried_from_shift_id, status),
    KEY idx_movements_receipt_no (receipt_no),
    KEY idx_movements_shift (shift_id),
    KEY idx_movements_car (car_id),
    KEY idx_movements_driver (driver_id),
    KEY idx_movements_move_date (move_date),
    KEY idx_movements_status (status),
    KEY idx_movements_status_expected (status, expected_return_at),
    KEY idx_movements_shift_status (shift_id, status),
    KEY idx_movements_car_date (car_id, move_date),
    KEY idx_movements_driver_date (driver_id, move_date),
    KEY idx_movements_created_by (created_by),
    KEY idx_movements_closed_by (closed_by),
    CONSTRAINT fk_movements_shift
        FOREIGN KEY (shift_id) REFERENCES shifts (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_movements_booking
        FOREIGN KEY (booking_id) REFERENCES bookings (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_movements_car
        FOREIGN KEY (car_id) REFERENCES cars (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_movements_driver
        FOREIGN KEY (driver_id) REFERENCES drivers (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_movements_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_movements_closed_by
        FOREIGN KEY (closed_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_movements_parent
        FOREIGN KEY (parent_movement_id) REFERENCES movements (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_movements_carried_from_shift
        FOREIGN KEY (carried_from_shift_id) REFERENCES shifts (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration 18: split payment lines for a closed paid movement
-- (amounts sum to movements.price; only cash may be USD/EUR;
-- casino lines carry their casino_code). Legacy movements without
-- lines fall back to movements.pay_method/price/currency.
CREATE TABLE IF NOT EXISTS movement_payments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    movement_id INT UNSIGNED NOT NULL,
    method VARCHAR(20) NOT NULL,
    currency VARCHAR(3) NOT NULL DEFAULT 'EGP',
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    casino_code VARCHAR(10) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_movement_payments_movement (movement_id),
    CONSTRAINT fk_movement_payments_movement
        FOREIGN KEY (movement_id) REFERENCES movements (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration 18: collection-edit history (price + payment lines of a
-- closed paid movement). old_json/new_json are TEXT snapshots;
-- custody_note records the cash delta when the shift was already
-- closed (custody itself is never rewritten after handover).
CREATE TABLE IF NOT EXISTS movement_collection_edits (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    movement_id INT UNSIGNED NOT NULL,
    edited_by INT UNSIGNED NULL DEFAULT NULL,
    reason VARCHAR(500) NOT NULL,
    old_json TEXT NULL,
    new_json TEXT NULL,
    custody_note VARCHAR(500) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_movement_collection_edits_movement (movement_id),
    CONSTRAINT fk_movement_collection_edits_movement
        FOREIGN KEY (movement_id) REFERENCES movements (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_movement_collection_edits_user
        FOREIGN KEY (edited_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migration 19: generic owner-only alerts. Collection edits persist
-- an alert of type 'collection_edit' with old/new snapshots in
-- details_json; carried open movements are computed live into the
-- same bootstrap feed (type 'carried_movement', severity 'high'
-- when out > 12 hours) and are not stored. Supervisors never see
-- this table's rows in bootstrap.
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

CREATE TABLE IF NOT EXISTS shift_expenses (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id INT UNSIGNED NOT NULL,
    car_id INT UNSIGNED NOT NULL,
    driver_id INT UNSIGNED NOT NULL,
    tolls DECIMAL(12,2) NOT NULL DEFAULT 0,
    parking DECIMAL(12,2) NOT NULL DEFAULT 0,
    fuel DECIMAL(12,2) NOT NULL DEFAULT 0,
    other DECIMAL(12,2) NOT NULL DEFAULT 0,
    updated_by INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_shift_expenses_shift_car_driver (shift_id, car_id, driver_id),
    KEY idx_shift_expenses_car (car_id),
    KEY idx_shift_expenses_driver (driver_id),
    KEY idx_shift_expenses_updated_by (updated_by),
    CONSTRAINT fk_shift_expenses_shift
        FOREIGN KEY (shift_id) REFERENCES shifts (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_shift_expenses_car
        FOREIGN KEY (car_id) REFERENCES cars (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_shift_expenses_driver
        FOREIGN KEY (driver_id) REFERENCES drivers (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_shift_expenses_updated_by
        FOREIGN KEY (updated_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS commission_adjustments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id INT UNSIGNED NOT NULL,
    car_id INT UNSIGNED NOT NULL,
    driver_id INT UNSIGNED NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    reason VARCHAR(255) NOT NULL DEFAULT '',
    adjusted_by INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_commission_adj_shift_car_driver (shift_id, car_id, driver_id),
    KEY idx_commission_adjustments_car (car_id),
    KEY idx_commission_adjustments_driver (driver_id),
    KEY idx_commission_adjustments_adjusted_by (adjusted_by),
    CONSTRAINT fk_commission_adjustments_shift
        FOREIGN KEY (shift_id) REFERENCES shifts (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_commission_adjustments_car
        FOREIGN KEY (car_id) REFERENCES cars (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_commission_adjustments_driver
        FOREIGN KEY (driver_id) REFERENCES drivers (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_commission_adjustments_adjusted_by
        FOREIGN KEY (adjusted_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS custody_handovers (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id INT UNSIGNED NOT NULL,
    from_supervisor_id INT UNSIGNED NOT NULL,
    to_supervisor_id INT UNSIGNED NULL DEFAULT NULL,
    amount_egp DECIMAL(12,2) NOT NULL DEFAULT 0,
    amount_usd DECIMAL(12,2) NOT NULL DEFAULT 0,
    amount_eur DECIMAL(12,2) NOT NULL DEFAULT 0,
    expected_egp DECIMAL(12,2) NOT NULL DEFAULT 0,
    expected_usd DECIMAL(12,2) NOT NULL DEFAULT 0,
    expected_eur DECIMAL(12,2) NOT NULL DEFAULT 0,
    diff_egp DECIMAL(12,2) NOT NULL DEFAULT 0,
    diff_usd DECIMAL(12,2) NOT NULL DEFAULT 0,
    diff_eur DECIMAL(12,2) NOT NULL DEFAULT 0,
    note VARCHAR(255) NULL DEFAULT NULL,
    confirmed_by INT UNSIGNED NULL DEFAULT NULL,
    confirmed_at DATETIME NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_custody_handovers_shift (shift_id),
    KEY idx_custody_handovers_from_supervisor (from_supervisor_id),
    KEY idx_custody_handovers_to_supervisor (to_supervisor_id),
    KEY idx_custody_handovers_confirmed_by (confirmed_by),
    CONSTRAINT fk_custody_handovers_shift
        FOREIGN KEY (shift_id) REFERENCES shifts (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_custody_handovers_from_supervisor
        FOREIGN KEY (from_supervisor_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_custody_handovers_to_supervisor
        FOREIGN KEY (to_supervisor_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_custody_handovers_confirmed_by
        FOREIGN KEY (confirmed_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS safe_withdrawals (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    currency ENUM('EGP', 'USD', 'EUR') NOT NULL DEFAULT 'EGP',
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    note VARCHAR(255) NULL DEFAULT NULL,
    withdrawn_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_safe_withdrawals_shift (shift_id),
    KEY idx_safe_withdrawals_branch (branch_id),
    KEY idx_safe_withdrawals_withdrawn_by (withdrawn_by),
    KEY idx_safe_withdrawals_created_at (created_at),
    CONSTRAINT fk_safe_withdrawals_shift
        FOREIGN KEY (shift_id) REFERENCES shifts (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_safe_withdrawals_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_safe_withdrawals_withdrawn_by
        FOREIGN KEY (withdrawn_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS receivables (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    movement_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    party VARCHAR(150) NOT NULL,
    party_type ENUM('hotel', 'casino', 'room') NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    receivable_date DATE NOT NULL,
    label VARCHAR(255) NOT NULL DEFAULT '',
    status ENUM('open', 'partial', 'paid') NOT NULL DEFAULT 'open',
    -- Migration 18: per-line casino code (split payments may create
    -- several receivables for one movement, one per hotel/casino/
    -- room line — hence no unique key on movement_id any more).
    casino_code VARCHAR(10) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_receivables_movement (movement_id),
    KEY idx_receivables_branch (branch_id),
    KEY idx_receivables_status_date (status, receivable_date),
    KEY idx_receivables_party_type (party_type),
    CONSTRAINT fk_receivables_movement
        FOREIGN KEY (movement_id) REFERENCES movements (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_receivables_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS receivable_payments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    receivable_id INT UNSIGNED NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    payment_date DATE NOT NULL,
    note VARCHAR(255) NULL DEFAULT NULL,
    received_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_receivable_payments_receivable (receivable_id),
    KEY idx_receivable_payments_received_by (received_by),
    KEY idx_receivable_payments_payment_date (payment_date),
    CONSTRAINT fk_receivable_payments_receivable
        FOREIGN KEY (receivable_id) REFERENCES receivables (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_receivable_payments_received_by
        FOREIGN KEY (received_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Feature 10: monthly receivables reconciliation statements, one row
-- per generation for a hotel branch or a casino branch. Totals and the
-- aging buckets are snapshotted as columns and the full detail (charge
-- and payment lines) as encoded text in snapshot_text, so a reprint is
-- identical to what was issued even after later payments. sent_* is a
-- manual mark (WhatsApp / email / manual) recorded by staff.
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

CREATE TABLE IF NOT EXISTS driver_settlements (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    driver_id INT UNSIGNED NOT NULL,
    type ENUM('paid', 'advance', 'deduction') NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    settlement_date DATE NOT NULL,
    note VARCHAR(255) NULL DEFAULT NULL,
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_driver_settlements_driver_date (driver_id, settlement_date),
    KEY idx_driver_settlements_type (type),
    KEY idx_driver_settlements_created_by (created_by),
    CONSTRAINT fk_driver_settlements_driver
        FOREIGN KEY (driver_id) REFERENCES drivers (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_driver_settlements_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Feature 13: predictive maintenance schedules per car. The oil/periodic
-- service stays on cars.service_every + cars.last_service_km; custom items
-- (brakes, tires, battery, ...) live here with an interval in km and/or
-- days and the last-done km/date they were actually done at. An interval
-- without a last-done baseline is honestly "unknown" server-side, never
-- guessed. Default items are seeded ONLY when the owner explicitly adds
-- them for a car (maintenance.schedule_seed_defaults) with no fake
-- last-done dates. Recording maintenance linked to a schedule
-- (maintenance_records.schedule_id) resets last_done_km/last_done_date.
-- is_active=0 is a soft delete so history keeps its schedule link.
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

CREATE TABLE IF NOT EXISTS maintenance_records (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    car_id INT UNSIGNED NOT NULL,
    schedule_id INT UNSIGNED NULL DEFAULT NULL,
    type VARCHAR(100) NOT NULL,
    cost DECIMAL(12,2) NOT NULL DEFAULT 0,
    record_date DATE NOT NULL,
    km DECIMAL(12,1) NOT NULL DEFAULT 0,
    notes TEXT NULL,
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_maintenance_records_car_date (car_id, record_date),
    KEY idx_maintenance_records_schedule (schedule_id),
    KEY idx_maintenance_records_created_by (created_by),
    CONSTRAINT fk_maintenance_records_car
        FOREIGN KEY (car_id) REFERENCES cars (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_maintenance_records_schedule
        FOREIGN KEY (schedule_id) REFERENCES maintenance_schedules (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_maintenance_records_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
    setting_key VARCHAR(100) NOT NULL,
    setting_value VARCHAR(255) NOT NULL DEFAULT '',
    updated_by INT UNSIGNED NULL DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (setting_key),
    KEY idx_settings_updated_by (updated_by),
    CONSTRAINT fk_settings_updated_by
        FOREIGN KEY (updated_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NULL DEFAULT NULL,
    action VARCHAR(255) NOT NULL,
    entity_type VARCHAR(50) NULL DEFAULT NULL,
    entity_id INT NULL DEFAULT NULL,
    details TEXT NULL,
    ip_address VARCHAR(45) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_audit_log_user (user_id),
    KEY idx_audit_log_action (action),
    KEY idx_audit_log_entity (entity_type, entity_id),
    KEY idx_audit_log_created_at (created_at),
    CONSTRAINT fk_audit_log_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(100) NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    success TINYINT(1) NOT NULL DEFAULT 0,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_login_attempts_username_time (username, attempted_at),
    KEY idx_login_attempts_ip_time (ip_address, attempted_at),
    KEY idx_login_attempts_attempted_at (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Feature 4: device fingerprint per employee. The browser generates a
-- persistent UUID in localStorage and sends it (with user agent, platform
-- and screen) on login and attendance check-in/out; only its SHA-256 hash
-- is stored. The first device seen for a user is auto-approved (baseline);
-- every later new device starts 'pending' (login/attendance still allowed,
-- flagged for the owner) until approved or blocked. A blocked device
-- cannot log in or record attendance. Browser-based fingerprint: clearing
-- site data or switching browser looks like a new device.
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

CREATE TABLE IF NOT EXISTS attendance_records (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NULL DEFAULT NULL,
    type ENUM('check_in', 'check_out') NOT NULL,
    recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    latitude DECIMAL(10,7) NULL DEFAULT NULL,
    longitude DECIMAL(10,7) NULL DEFAULT NULL,
    accuracy_m DECIMAL(10,2) NULL DEFAULT NULL,
    distance_m DECIMAL(12,2) NULL DEFAULT NULL,
    inside_geofence TINYINT(1) NULL DEFAULT NULL,
    status ENUM('approved', 'pending', 'rejected') NOT NULL DEFAULT 'approved',
    is_late TINYINT(1) NOT NULL DEFAULT 0,
    is_early_leave TINYINT(1) NOT NULL DEFAULT 0,
    reason VARCHAR(500) NULL DEFAULT NULL,
    device_info VARCHAR(500) NULL DEFAULT NULL,
    user_device_id INT UNSIGNED NULL DEFAULT NULL,
    device_status ENUM('approved', 'pending', 'blocked') NULL DEFAULT NULL,
    ip_address VARCHAR(45) NULL DEFAULT NULL,
    photo_path VARCHAR(255) NULL DEFAULT NULL,
    approved_by INT UNSIGNED NULL DEFAULT NULL,
    approved_at DATETIME NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_attendance_user_time (user_id, recorded_at),
    KEY idx_attendance_branch_time (branch_id, recorded_at),
    KEY idx_attendance_status_time (status, recorded_at),
    KEY idx_attendance_type_time (type, recorded_at),
    KEY idx_attendance_approved_by (approved_by),
    KEY idx_attendance_user_device (user_device_id),
    CONSTRAINT fk_attendance_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_attendance_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_attendance_approved_by
        FOREIGN KEY (approved_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_attendance_user_device
        FOREIGN KEY (user_device_id) REFERENCES user_devices (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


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

-- Feature 3: shift-close photos. One row per (shift, kind): 'cash' = photo of
-- the counted cash/custody, 'revenue_sheet' = photo of the revenue sheet.
-- Files live under uploads/shift-close/ with random names and are served only
-- through the RBAC api action shifts.close_photo; photo_path is never exposed.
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

-- Feature 6: live fleet board location pings. OPTIONAL and manual only:
-- a row is written when the person in the car presses «مشاركة موقعي» and
-- grants the browser geolocation prompt — no background tracking. Only
-- the LAST ping per movement is kept (unique movement_id, upserted);
-- branch/car are denormalized for branch scoping, pinged_by records who
-- shared it. A ping older than 30 minutes is shown as stale in the UI.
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

-- Feature 15: client tracking link. Staff generate a public token link
-- for one booking OR one open movement (exactly one of booking_id /
-- movement_id, enforced in api.php — no CHECK constraint for MariaDB
-- compatibility). Only the SHA-256 hash of the random token is stored;
-- the raw token is shown to staff exactly once at generation, so a lost
-- link is regenerated (which revokes the previous active link for the
-- same booking/movement) and can never be read back from the database.
-- branch_id is denormalized for branch-scoped RBAC. expires_at is the
-- stored cap (booking: pickup + 24h, at least generation + 12h; movement: expected return + 2h or
-- generation + 12h); api.php additionally stops showing a completed
-- trip 2 hours after it closed. revoked_at/by record manual revocation.
-- last_viewed_at / view_count are staff-visible usage counters only.
-- tracking_attempts rate-limits token guessing on the public endpoint
-- (login_attempts pattern: failed lookups per IP inside a window).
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

-- Feature 16: post-trip rating. Separate rating token table on
-- purpose (a tracking token can never rate, a rating token can never
-- track): rating_links stores only the SHA-256 hash of the random
-- token, generated by staff for a completed trip only (closed
-- movement / completed booking), expiring 7 days after generation,
-- revocable, regeneration revokes the previous active link for the
-- same trip (booking + converted movement ids both stored when
-- known). The public rate.html page shows only driver first name,
-- trip date and branch. trip_ratings is one rating per trip
-- (UNIQUE movement_id / booking_id, NULLs exempt), stars 1-5 plus
-- optional comment, branch/driver denormalized for scoped lists and
-- driver averages, comment_hidden = moderation flag. rating_attempts
-- rate-limits token guessing per IP (tracking_attempts pattern).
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


INSERT IGNORE INTO roles (code, name_ar) VALUES
    ('owner', 'المالك والمدير'),
    ('supervisor', 'مشرف'),
    ('maintenance', 'صيانة');

INSERT IGNORE INTO permissions (code, name_ar) VALUES
    ('users.manage', 'إدارة المستخدمين'),
    ('devices.view', 'عرض أجهزة الموظفين'),
    ('devices.manage', 'اعتماد وحظر أجهزة الموظفين'),
    ('branches.view', 'عرض الفروع'),
    ('branches.manage', 'إدارة الفروع'),
    ('cars.view', 'عرض السيارات'),
    ('cars.manage', 'إدارة السيارات'),
    ('drivers.view', 'عرض السائقين'),
    ('drivers.manage', 'إدارة السائقين'),
    ('shifts.view', 'عرض الورديات'),
    ('shifts.open', 'فتح وردية'),
    ('shifts.close', 'إغلاق وردية'),
    ('movements.manage', 'إدارة الحركات'),
    ('bookings.view', 'عرض الحجوزات'),
    ('bookings.manage', 'إدارة الحجوزات'),
    ('fleet.view', 'عرض الأسطول الآن'),
    ('fleet.ping', 'مشاركة موقع رحلة جارية'),
    ('ratings.view', 'عرض تقييمات العملاء'),
    ('ratings.manage', 'إشراف تعليقات التقييمات'),
    ('alerts.view', 'عرض تنبيهات فرق العداد'),
    ('alerts.manage', 'اعتماد وحل تنبيهات فرق العداد'),
    ('trip_flags.view', 'عرض تنبيهات الرحلات المشبوهة'),
    ('trip_flags.manage', 'مراجعة واستبعاد تنبيهات الرحلات المشبوهة'),
    ('custody.view', 'عرض العهدة'),
    ('safe.view', 'عرض الخزنة'),
    ('safe.withdraw', 'السحب من الخزنة'),
    ('receivables.view', 'عرض المستحقات'),
    ('receivables.manage', 'إدارة المستحقات'),
    ('settlements.view', 'عرض تسويات السائقين'),
    ('settlements.manage', 'إدارة تسويات السائقين'),
    ('maintenance.view', 'عرض الصيانة'),
    ('maintenance.manage', 'إدارة الصيانة'),
    ('reports.view', 'عرض التقارير'),
    ('audit.view', 'عرض سجل التدقيق'),
    ('attendance.checkin', 'تسجيل الحضور والانصراف'),
    ('attendance.view', 'عرض الحضور والانصراف'),
    ('attendance.manage', 'اعتماد الحضور والانصراف'),
    ('settings.manage', 'إدارة الإعدادات');

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.code = 'owner';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.code IN (
    'branches.view',
    'cars.view',
    'drivers.view',
    'shifts.view',
    'shifts.open',
    'shifts.close',
    'movements.manage',
    'bookings.view',
    'bookings.manage',
    'fleet.view',
    'fleet.ping',
    'ratings.view',
    'ratings.manage',
    'custody.view',
    'receivables.view',
    'receivables.manage',
    'settlements.view',
    'settlements.manage',
    -- Feature 13: supervisor views maintenance branch-scoped only;
    -- owner + maintenance role manage schedules/records by default
    -- (the owner may still open maintenance.manage per person).
    'maintenance.view',
    'reports.view',
    'audit.view',
    'attendance.checkin',
    'attendance.view'
)
WHERE r.code = 'supervisor';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.code IN (
    'cars.view',
    'maintenance.view',
    'maintenance.manage',
    'attendance.checkin',
    'attendance.view'
)
WHERE r.code = 'maintenance';

INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('commission_normal', '5'),
    ('commission_casino', '10'),
    ('attendance_late_after', '09:00'),
    ('attendance_early_leave_before', '17:00'),
    ('attendance_selfie_required', '1'),
    ('trip_flag_min_price_egp', '0'),
    ('trip_flag_max_speed_kmh', '140'),
    ('shift_close_photos_required', '1'),
    -- Feature 10: receivables aging alert in days. 0 = alert off until
    -- the owner sets a real limit; per-branch balance thresholds live
    -- on branches.receivables_alert_threshold_egp (also default 0/off).
    ('receivables_aging_alert_days', '0'),
    -- Feature 13: predictive-maintenance warning window. An item due
    -- within this many km / days (but not yet overdue) alerts amber;
    -- overdue is always red. 0 = no early warning for that dimension.
    ('maintenance_warn_km', '500'),
    ('maintenance_warn_days', '30');
