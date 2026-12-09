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

