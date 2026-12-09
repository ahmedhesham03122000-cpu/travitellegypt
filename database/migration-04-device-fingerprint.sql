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
