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
