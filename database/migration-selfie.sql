-- Travitell Egypt — selfie check-in migration
-- Run once in phpMyAdmin on the live database (u114219307_travitell).
-- Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.

SET NAMES utf8mb4;

ALTER TABLE attendance_records ADD COLUMN IF NOT EXISTS photo_path VARCHAR(255) NULL DEFAULT NULL;

INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('attendance_selfie_required', '1');
