-- Mail templates for the e-mail address change of an account.
-- user_email_change_confirmation: link sent to the new address, which must be opened and confirmed to apply the change.
-- user_email_change_requested: notice sent to the current address when a change is requested.
-- user_email_changed: notice sent to the former address once the change is confirmed.
-- user_email_changed_by_administrator: notice sent to the former address when an administrator changed it.
-- user_email_changed_new_address: notice sent to the new address when an administrator changed it.
-- Date: 2026-11-28

INSERT INTO MAIL_TEMPLATE (PARENTID, RVID, RVCODE, `KEY`, `TYPE`, POSITION)
SELECT NULL, NULL, NULL, 'user_email_change_confirmation', 'user', 4
WHERE NOT EXISTS (SELECT 1 FROM MAIL_TEMPLATE WHERE `KEY` = 'user_email_change_confirmation');

INSERT INTO MAIL_TEMPLATE (PARENTID, RVID, RVCODE, `KEY`, `TYPE`, POSITION)
SELECT NULL, NULL, NULL, 'user_email_change_requested', 'user', 5
WHERE NOT EXISTS (SELECT 1 FROM MAIL_TEMPLATE WHERE `KEY` = 'user_email_change_requested');

INSERT INTO MAIL_TEMPLATE (PARENTID, RVID, RVCODE, `KEY`, `TYPE`, POSITION)
SELECT NULL, NULL, NULL, 'user_email_changed', 'user', 6
WHERE NOT EXISTS (SELECT 1 FROM MAIL_TEMPLATE WHERE `KEY` = 'user_email_changed');

INSERT INTO MAIL_TEMPLATE (PARENTID, RVID, RVCODE, `KEY`, `TYPE`, POSITION)
SELECT NULL, NULL, NULL, 'user_email_changed_by_administrator', 'user', 7
WHERE NOT EXISTS (SELECT 1 FROM MAIL_TEMPLATE WHERE `KEY` = 'user_email_changed_by_administrator');

INSERT INTO MAIL_TEMPLATE (PARENTID, RVID, RVCODE, `KEY`, `TYPE`, POSITION)
SELECT NULL, NULL, NULL, 'user_email_changed_new_address', 'user', 8
WHERE NOT EXISTS (SELECT 1 FROM MAIL_TEMPLATE WHERE `KEY` = 'user_email_changed_new_address');
