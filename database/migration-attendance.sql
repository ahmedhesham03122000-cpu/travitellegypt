-- Travitell Egypt — smart attendance (GPS check-in/check-out) migration
-- Run once in phpMyAdmin on the live database (u114219307_travitell).
-- Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.

SET NAMES utf8mb4;

-- 1) Branch geofence location (nullable until the owner sets it)
ALTER TABLE branches ADD COLUMN IF NOT EXISTS latitude DECIMAL(10,7) NULL DEFAULT NULL;
ALTER TABLE branches ADD COLUMN IF NOT EXISTS longitude DECIMAL(10,7) NULL DEFAULT NULL;
ALTER TABLE branches ADD COLUMN IF NOT EXISTS geofence_radius_m INT UNSIGNED NULL DEFAULT NULL;

-- 2) Attendance records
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
    ip_address VARCHAR(45) NULL DEFAULT NULL,
    approved_by INT UNSIGNED NULL DEFAULT NULL,
    approved_at DATETIME NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_attendance_user_time (user_id, recorded_at),
    KEY idx_attendance_branch_time (branch_id, recorded_at),
    KEY idx_attendance_status_time (status, recorded_at),
    KEY idx_attendance_type_time (type, recorded_at),
    KEY idx_attendance_approved_by (approved_by),
    CONSTRAINT fk_attendance_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_attendance_branch
        FOREIGN KEY (branch_id) REFERENCES branches (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_attendance_approved_by
        FOREIGN KEY (approved_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Permissions
INSERT IGNORE INTO permissions (code, name_ar) VALUES
    ('attendance.checkin', 'تسجيل الحضور والانصراف'),
    ('attendance.view', 'عرض الحضور والانصراف'),
    ('attendance.manage', 'اعتماد الحضور والانصراف');

-- Owner: every permission (including the new attendance ones)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
WHERE r.code = 'owner';

-- Supervisor + maintenance defaults: check in/out + view
-- (supervisor additionally approves pending records of his own branches
--  via the API branch rule; attendance.manage stays owner-grantable per user)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.code IN ('attendance.checkin', 'attendance.view')
WHERE r.code IN ('supervisor', 'maintenance');

-- 4) Attendance time settings (owner-editable from the attendance page)
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('attendance_late_after', '09:00'),
    ('attendance_early_leave_before', '17:00');
