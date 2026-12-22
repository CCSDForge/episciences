-- Mail template for the password change of an account.
-- user_password_changed: notice sent to the account address once its password has been changed
-- (from the profile or with a reset link).
-- Date: 2026-11-28

INSERT INTO MAIL_TEMPLATE (PARENTID, RVID, RVCODE, `KEY`, `TYPE`, POSITION)
SELECT NULL, NULL, NULL, 'user_password_changed', 'user', 9
WHERE NOT EXISTS (SELECT 1 FROM MAIL_TEMPLATE WHERE `KEY` = 'user_password_changed');
