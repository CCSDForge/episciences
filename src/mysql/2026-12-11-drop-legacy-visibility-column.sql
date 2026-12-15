-- Step 2 of the removal of the legacy JSON `visibility` column of `news` and `pages`
-- (@see 2026-06-03-visibility_json_to_enum_set.sql): the visibility is stored in `visibility_enum` (news) and
-- `visibility_set` (pages).
--
-- When to run it: on each database, only once
--   - 2026-12-11-allow-null-legacy-visibility-column.sql (step 1) has been run,
--   - every application using this database runs the Episciences version that no longer writes `visibility`
--     (all the branches deployed on it, not only the first one),
--   - the deployed episciences-api reads `visibility_enum` / `visibility_set`.
-- Dropping it earlier makes the previous version fail when saving a page or a news item.
--
-- Modified: 2026-12-15

ALTER TABLE `news` DROP COLUMN `visibility`;
ALTER TABLE `pages` DROP COLUMN `visibility`;
