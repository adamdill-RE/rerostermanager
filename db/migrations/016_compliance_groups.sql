-- ---------------------------------------------------------------------------
-- 016: three more scored requirements (Phase 15, spec-v2 §25).
--
-- Rodeo Houston's 2026-27 export carries a `Code of Conduct` column between
-- Indemnity and Background Check Completed, and the committee now scores
-- members on seven requirements rather than four: the four Primary
-- Compliance Items, plus Legal Name Verified, Code of Conduct and Handbook
-- Acknowledged as the Other Compliance Items. Each is one more value of
-- `member_metric.metric`, read by the import exactly as the four are, with
-- the same imported/progress pair and the same N-to-Y progress reset.
--
-- Appending values to an ENUM is a metadata-only change on MySQL 8.0 and
-- MariaDB 10.11 alike: no row is rewritten, existing values keep their
-- positions. Nothing is dropped and no row is touched.
--
-- Handbook Acknowledged is not in any export yet. It is in the ENUM so the
-- day the column appears it is imported with no migration; until then no
-- row carries it, and Rerm\Roster\Scoring leaves it out of every figure.
--
-- `member.legal_name_verified` stays as a column and is no longer written
-- by the import: the value now lives in member_metric like the other six,
-- where it can carry progress and be counted. Rows written before this
-- keep what they held.
--
-- Schema, so NOT atomic: MySQL commits implicitly on DDL. MODIFY is
-- idempotent — a re-run after a half-applied attempt sets the same type.
-- ---------------------------------------------------------------------------
ALTER TABLE `member_metric`
    MODIFY `metric` ENUM(
        'hlsr_dues', 'committee_dues', 'indemnity', 'background_check', 'harassment_training',
        'legal_name_verified', 'code_of_conduct', 'handbook_acknowledged'
    ) NOT NULL;
