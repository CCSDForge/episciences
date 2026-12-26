-- MAIL_TEMPLATE: variants of the refusal template of a journal, and type of refusal of a template.
--
-- IS_VARIANT: 1 for a variant, offered next to its parent template (PARENTID); 0 for a default template
--             and for the customised version of a default template, which replaces its parent.
-- REFUSAL_TYPE: desk_reject, after_review or other (Episciences\Mail\RefusalType); NULL when unspecified.
--
-- Apply this migration BEFORE deploying the code. The former code keeps working with the new columns
-- (default values). MySQL 8.4 has no ADD COLUMN IF NOT EXISTS: run this statement once.

ALTER TABLE `MAIL_TEMPLATE`
    ADD COLUMN `IS_VARIANT` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `PARENTID`,
    ADD COLUMN `REFUSAL_TYPE` VARCHAR(32) DEFAULT NULL AFTER `TYPE`;
