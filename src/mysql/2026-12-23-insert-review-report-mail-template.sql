-- Mail template of the review reports deposited in HAL.
-- review_report_hal_action_required: tells the depositor that HAL asks for changes or refused the report.
-- Date: 2026-12-23

INSERT INTO MAIL_TEMPLATE (PARENTID, RVID, RVCODE, `KEY`, `TYPE`, POSITION)
SELECT NULL, NULL, NULL, 'review_report_hal_action_required', 'paper_review', NULL
WHERE NOT EXISTS (SELECT 1 FROM MAIL_TEMPLATE WHERE `KEY` = 'review_report_hal_action_required');
