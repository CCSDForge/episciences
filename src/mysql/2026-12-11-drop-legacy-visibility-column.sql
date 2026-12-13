-- Removal of the legacy JSON `visibility` column of `news` and `pages`
-- (@see 2026-06-03-visibility_json_to_enum_set.sql): the visibility is stored in `visibility_enum` (news) and
-- `visibility_set` (pages).
-- Run right AFTER deploying the Episciences version that no longer writes `visibility`:
--   - not before: the previous version still writes it ("Unknown column 'visibility'");
--   - until it runs, page and news creation fails, the column being NOT NULL without default
--     ("Field 'visibility' doesn't have a default value"); updates are not affected.
-- Modified: 2026-12-13

ALTER TABLE `news` DROP COLUMN `visibility`;
ALTER TABLE `pages` DROP COLUMN `visibility`;
