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
