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
