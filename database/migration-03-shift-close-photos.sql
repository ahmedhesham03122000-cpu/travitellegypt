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
