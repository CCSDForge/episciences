-- doi_queue: Crossref deposit statuses and tracking columns (see docs/doi-management-workflow.md).
--
-- 1. doi_status: 'update-pending' is already written by `doi:manage --update`; 'failed' (first
--    registration rejected by Crossref) and 'update-failed' (metadata update rejected) are new.
--    The legacy '' value is kept and the new values are appended after it: from the definition
--    enum('assigned','requested','public',''), MySQL 8 applies the change instantly (metadata
--    only, no table copy). Removing or reordering a member would rebuild the table.
--    Running this statement again changes nothing.
--
-- 2. last_error: last diagnostic message returned by Crossref for the paper.
--    last_deposit_hash: sha256 of the last deposited XML, <timestamp> and <doi_batch_id> excluded.
--    MySQL 8.4 has no ADD COLUMN IF NOT EXISTS: run this statement once.

-- Apply this migration BEFORE deploying the code: the new deposit code writes 'update-pending',
-- which the former ENUM does not hold.
--
-- 0. Check (optional): the current definition, to know whether the change is instant
-- SHOW COLUMNS FROM doi_queue LIKE 'doi_status';

ALTER TABLE `doi_queue`
    MODIFY `doi_status` enum ('assigned','requested','public','','update-pending','failed','update-failed')
        CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'assigned';

ALTER TABLE `doi_queue`
    ADD COLUMN `last_error` text COLLATE utf8mb4_unicode_ci NULL AFTER `doi_status`,
    ADD COLUMN `last_deposit_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER `last_error`;
