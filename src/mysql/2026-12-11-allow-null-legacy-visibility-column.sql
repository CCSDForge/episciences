-- Step 1 of the removal of the legacy JSON `visibility` column of `news` and `pages`
-- (step 2: 2026-12-11-drop-legacy-visibility-column.sql).
--
-- The column is NOT NULL without default and the application no longer writes it: make it nullable so that
-- both the previous version (which still writes it) and the new one (which does not) can insert rows while
-- the branches sharing a database are deployed one after the other.
--
-- When to run it: on each database, BEFORE deploying the Episciences version that no longer writes `visibility`.
-- It can be run again safely.

ALTER TABLE `news` MODIFY `visibility` json NULL;
ALTER TABLE `pages` MODIFY `visibility` json NULL;
