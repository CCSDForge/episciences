-- Removal of the legacy JSON `visibility` column of `news` and `pages`
-- (@see 2026-06-03-visibility_json_to_enum_set.sql): the visibility is stored in `visibility_enum` (news) and
-- `visibility_set` (pages).
--
-- When to run it: right AFTER deploying the Episciences version that no longer writes `visibility`.
--
-- Modified: 2026-12-13

ALTER TABLE `news` DROP COLUMN `visibility`;
ALTER TABLE `pages` DROP COLUMN `visibility`;
