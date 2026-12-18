-- Turnitin Core API (TCA) similarity check: submissions and received webhook events
-- Main database. Spec D2 (Lot 1). Created: 2026-11-24
--
-- tca_submissions: one row per similarity check of a paper version (DOCID). A version may have several rows over
-- time (a new check after an error); the latest one is the current one, and at most one may be open (open_docid).
-- The status column holds the local lifecycle (Episciences\Tca\Repository\SubmissionState):
--   QUEUED -> CREATING -> CREATED -> UPLOADED -> REPORT_REQUESTED -> PDF_REQUESTED -> COMPLETE
--   final: COMPLETE, ERROR, PURGED; blocked until tca:retry: FAILED, STALLED (failed_step keeps the state to resume)
-- Every update increments revision, so that a conditional update always changes the row it matches.
-- Dates are written in UTC by the application.
-- Rows are purged by: php scripts/console.php tca:retention:purge (5 years) and tca:gdpr:purge (article 17).
-- A purged row keeps a non-nominative audit trail: ids and dates, without UIDs, scores nor report.
--
-- tca_webhook_events: every webhook received, kept 12 months. Turnitin events carry no id, and a re-sent event is
-- byte-identical: body_sha256 (SHA-256 of the raw body) is the deduplication key. The JSON column normalizes the
-- payload: the stored text is not the signed raw body.

CREATE TABLE IF NOT EXISTS `tca_submissions` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `docid` int unsigned NOT NULL COMMENT 'Paper version (PAPERS.DOCID)',
  `paperid` int unsigned NOT NULL COMMENT 'Paper, common to all its versions (PAPERS.PAPERID)',
  `rvid` int unsigned NOT NULL COMMENT 'Journal (REVIEW.RVID)',
  `owner_uid` int unsigned DEFAULT NULL COMMENT 'Corresponding author, sent as the Turnitin owner; NULL once purged',
  `submitter_uid` int unsigned DEFAULT NULL COMMENT 'Editorial user who started the check; NULL once purged or erased',
  `submission_id` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT 'Turnitin submission id, NULL until created',
  `status` varchar(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'Local lifecycle state',
  `open_docid` int unsigned GENERATED ALWAYS AS (IF(`status` IN ('COMPLETE', 'ERROR', 'PURGED'), NULL, `docid`)) STORED COMMENT 'docid while the check is open: one open check per version',
  `failed_step` varchar(30) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT 'State to resume from when FAILED or STALLED',
  `error_code` varchar(40) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT 'Turnitin error_code, or MANUSCRIPT_UNAVAILABLE / MANUSCRIPT_TOO_LARGE',
  `last_error` varchar(255) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT 'Last failure, for support: endpoint and HTTP status or exception class, never personal data',
  `overall_match_percentage` decimal(5,2) DEFAULT NULL,
  `internet_match_percentage` decimal(5,2) DEFAULT NULL,
  `publication_match_percentage` decimal(5,2) DEFAULT NULL,
  `submitted_works_match_percentage` decimal(5,2) DEFAULT NULL,
  `top_source_largest_matched_word_count` int unsigned DEFAULT NULL,
  `top_matches` json DEFAULT NULL COMMENT 'Main matched sources, as returned by Turnitin',
  `pdf_id` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT 'Turnitin id of the report PDF',
  `pdf_path` varchar(255) DEFAULT NULL COMMENT 'Archived report PDF, relative to the journal files',
  `time_requested` datetime DEFAULT NULL COMMENT 'Similarity report requested (Turnitin time, UTC)',
  `time_generated` datetime DEFAULT NULL COMMENT 'Similarity report generated (Turnitin time, UTC): a newer one replaces the scores',
  `status_changed_at` datetime NOT NULL COMMENT 'Last change of status: start of the polling delay and of the stall delay',
  `last_polled_at` datetime DEFAULT NULL COMMENT 'Last polling backstop call (tca:check-pending)',
  `revision` int unsigned NOT NULL DEFAULT '0' COMMENT 'Incremented by every update',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  `purged_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_submission_id` (`submission_id`),
  UNIQUE KEY `uniq_open_docid` (`open_docid`),
  KEY `idx_docid` (`docid`),
  KEY `idx_rvid_docid` (`rvid`, `docid`, `id`),
  KEY `idx_paperid` (`paperid`),
  KEY `idx_owner_uid` (`owner_uid`),
  KEY `idx_submitter_uid` (`submitter_uid`),
  KEY `idx_status` (`status`, `status_changed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Turnitin similarity checks of paper versions';

CREATE TABLE IF NOT EXISTS `tca_webhook_events` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `event_type` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'X-Turnitin-EventType',
  `submission_id` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT 'Turnitin submission id, when the payload has one',
  `body_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'SHA-256 of the raw body: deduplication key',
  `payload` json NOT NULL COMMENT 'Webhook body (normalized by MySQL)',
  `status` varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'RECEIVED, QUEUED, PROCESSED, IGNORED, FAILED',
  `received_at` datetime NOT NULL,
  `processed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_body_sha256` (`body_sha256`),
  KEY `idx_submission_id` (`submission_id`),
  KEY `idx_received_at` (`received_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Turnitin webhook events, kept 12 months';
