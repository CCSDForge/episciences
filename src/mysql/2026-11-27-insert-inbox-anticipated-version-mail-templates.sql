-- Mail templates for a new version received through COAR Notify (from an open archive) that the journal has not asked for.
-- The version is not imported, and the notification is never replayed automatically:
--   - inbox_anticipated_version_author_copy: tells the author (co-authors in copy) that the version was not taken into account;
--   - inbox_anticipated_version_editor_copy: tells the editors of the paper that an anticipated version exists on the repository.
-- Date: 2026-11-27

INSERT INTO MAIL_TEMPLATE (PARENTID, RVID, RVCODE, `KEY`, `TYPE`, POSITION)
SELECT NULL, NULL, NULL, 'inbox_anticipated_version_author_copy', 'paper_submission', 9
WHERE NOT EXISTS (SELECT 1 FROM MAIL_TEMPLATE WHERE `KEY` = 'inbox_anticipated_version_author_copy');

INSERT INTO MAIL_TEMPLATE (PARENTID, RVID, RVCODE, `KEY`, `TYPE`, POSITION)
SELECT NULL, NULL, NULL, 'inbox_anticipated_version_editor_copy', 'paper_submission', 10
WHERE NOT EXISTS (SELECT 1 FROM MAIL_TEMPLATE WHERE `KEY` = 'inbox_anticipated_version_editor_copy');
