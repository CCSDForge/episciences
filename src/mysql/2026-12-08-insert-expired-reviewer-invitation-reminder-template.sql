-- Mail template of the automatic reminder sent after an unanswered reviewer invitation has expired.
-- reminder_expired_reviewer_invitation_editor_version: shared by the editor, chief editor and secretary copies
-- of the reminder (Episciences_Mail_Reminder::TYPE_EXPIRED_INVITATION).
-- Date: 2026-12-08

INSERT INTO MAIL_TEMPLATE (PARENTID, RVID, RVCODE, `KEY`, `TYPE`, POSITION)
SELECT NULL, NULL, NULL, 'reminder_expired_reviewer_invitation_editor_version', 'paper_review_reminder', 7
WHERE NOT EXISTS (SELECT 1 FROM MAIL_TEMPLATE WHERE `KEY` = 'reminder_expired_reviewer_invitation_editor_version');
