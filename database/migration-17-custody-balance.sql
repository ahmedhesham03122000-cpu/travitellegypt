-- Travitell Egypt — custody balance carry-forward (migration 17)
-- Rule (Ahmed): «المصروفات تبقى ماشية مع العهدة» — expenses stay
-- deducted from custody and the custody BALANCE, even negative
-- (room-charge branches with expenses but no cash), carries forward
-- to the next shift instead of vanishing as a variance.
--
-- shifts.custody_out_* = carried balance at close (= expected:
-- opening + cash - expenses - withdrawals; may be negative).
-- counted_* stays the physically counted cash (>= 0); variance diff
-- is counted - max(expected, 0). custody_handovers.amount_* now
-- snapshots the carried balance too.
--
-- api.php tolerates these columns being absent (SHOW COLUMNS check,
-- balance snapshot in custody_handovers.amount_*), so code may deploy
-- before this runs; run it in phpMyAdmin when convenient.
-- Idempotent: safe to re-run. MariaDB / MySQL, utf8mb4.

SET NAMES utf8mb4;

ALTER TABLE shifts
    ADD COLUMN IF NOT EXISTS custody_out_egp DECIMAL(12,2) NULL DEFAULT NULL AFTER counted_eur;
ALTER TABLE shifts
    ADD COLUMN IF NOT EXISTS custody_out_usd DECIMAL(12,2) NULL DEFAULT NULL AFTER custody_out_egp;
ALTER TABLE shifts
    ADD COLUMN IF NOT EXISTS custody_out_eur DECIMAL(12,2) NULL DEFAULT NULL AFTER custody_out_usd;

-- Backfill closed shifts from the handover balance snapshot
-- (legacy handovers hold counted cash, which is the correct legacy
-- carried balance for those shifts).
UPDATE shifts s
JOIN custody_handovers ch ON ch.shift_id = s.id
SET s.custody_out_egp = ch.amount_egp,
    s.custody_out_usd = ch.amount_usd,
    s.custody_out_eur = ch.amount_eur
WHERE s.status = 'closed'
  AND s.custody_out_egp IS NULL
  AND s.custody_out_usd IS NULL
  AND s.custody_out_eur IS NULL;
