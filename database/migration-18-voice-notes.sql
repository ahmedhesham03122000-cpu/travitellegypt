-- Travitell Egypt — owner voice-notes batch (migration 18)
-- 1) Smart tariff REMOVED in api.php (suggested price always null, no
--    override reason, settings save ignores tariff fields). The
--    tariff_* settings rows, branches.tariff_multiplier and the
--    suggested_price/override_reason columns are KEPT for history —
--    this migration intentionally does not drop them.
-- 2) Chained orders: movements.end_state 'returned' | 'outside'
--    («إنهاء عند العميل») + parent_movement_id for the next order.
-- 3) Shift close carries open movements: carried_from_shift_id
--    records the origin shift when they move to the next open shift.
-- 4) Split payments: movement_payments lines (sum = movements.price;
--    only cash may be USD/EUR; casino lines carry casino_code).
--    movements.pay_method/currency become the summary (majority
--    method / single-or-EGP currency). One receivable per
--    hotel/casino/room line, so the one-receivable-per-movement
--    unique key is dropped and receivables.casino_code records the
--    per-line casino for statement attribution.
-- 5) Collection edits: movement_collection_edits history with
--    old_json/new_json TEXT snapshots + custody_note (cash delta
--    when the shift was already closed; custody is not rewritten).
-- 6) Free orders (trip_type 'free', beneficiary required, price 0)
--    and tourism daily (trip_type 'tourism', daily_value, price 0).
--
-- api.php also runs ensureV18Schema() once per authenticated request
-- (idempotent, guarded), so deploying code before this migration is
-- safe; run this in phpMyAdmin when convenient to make it explicit.
-- Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.

SET NAMES utf8mb4;

ALTER TABLE movements
    ADD COLUMN IF NOT EXISTS trip_type VARCHAR(20) NOT NULL DEFAULT 'paid';
ALTER TABLE movements
    ADD COLUMN IF NOT EXISTS end_state VARCHAR(20) NULL DEFAULT NULL;
ALTER TABLE movements
    ADD COLUMN IF NOT EXISTS parent_movement_id INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE movements
    ADD COLUMN IF NOT EXISTS carried_from_shift_id INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE movements
    ADD COLUMN IF NOT EXISTS beneficiary VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE movements
    ADD COLUMN IF NOT EXISTS daily_value DECIMAL(12,2) NULL DEFAULT NULL;
ALTER TABLE movements
    ADD COLUMN IF NOT EXISTS collection_edited TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE movements
    ADD INDEX IF NOT EXISTS idx_movements_parent (parent_movement_id);
ALTER TABLE movements
    ADD INDEX IF NOT EXISTS idx_movements_trip_type (trip_type);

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

ALTER TABLE receivables
    ADD COLUMN IF NOT EXISTS casino_code VARCHAR(10) NULL DEFAULT NULL;
ALTER TABLE receivables
    ADD INDEX IF NOT EXISTS idx_receivables_movement (movement_id);

-- Drop the one-receivable-per-movement unique key if it still exists
-- (split payments create several receivables for one movement).
-- MariaDB has no DROP INDEX IF EXISTS in older versions, so guard it
-- with a prepared statement; re-running is a no-op.
SET @uq_exists = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'receivables'
      AND INDEX_NAME = 'uq_receivables_movement'
);
SET @drop_uq = IF(@uq_exists > 0,
    'ALTER TABLE receivables DROP INDEX uq_receivables_movement',
    'SELECT 1');
PREPARE stmt_drop_uq FROM @drop_uq;
EXECUTE stmt_drop_uq;
DEALLOCATE PREPARE stmt_drop_uq;
