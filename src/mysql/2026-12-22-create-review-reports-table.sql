-- Review reports deposited in HAL, with their DOI: one per paper (see library/Episciences/ReviewReport).
-- Run it before deploying the code: the deletion of a paper reads this table.

CREATE TABLE IF NOT EXISTS `review_reports` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `paperid` int unsigned NOT NULL,
  `docid` int unsigned NOT NULL COMMENT 'version of the paper the report was deposited from',
  `rvid` int unsigned NOT NULL,
  `uid` int unsigned DEFAULT NULL COMMENT 'depositor, NULL for a report that was already in HAL',
  `hal_id` varchar(50) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT NULL,
  `hal_version` smallint unsigned DEFAULT NULL,
  `hal_status` enum('depositing','submitted','online','changes_requested','refused','failed') CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL DEFAULT 'depositing',
  `hal_comment` text COLLATE utf8mb4_unicode_ci COMMENT 'comment of the HAL moderators',
  `doi` varchar(255) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  `doi_status` enum('assigned','requested','public','failed') CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL DEFAULT 'assigned',
  `hal_doi_status` enum('pending','present','failed') CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL DEFAULT 'pending' COMMENT 'DOI in the HAL record',
  `relation_status` enum('pending','done') CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL DEFAULT 'pending',
  `last_error` text COLLATE utf8mb4_unicode_ci,
  `metadata` json NOT NULL COMMENT 'authors, domains, language, licence',
  `consents` json NOT NULL COMMENT 'consents to the publication of the names of the reviewers',
  `file_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `report_date` date NOT NULL,
  `origin` enum('deposit','existing') CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL DEFAULT 'deposit',
  `claimed_at` datetime DEFAULT NULL COMMENT 'start of the deposit or of the DOI registration in progress',
  `date_deposited` datetime DEFAULT NULL,
  `date_online` datetime DEFAULT NULL,
  `date_created` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `date_updated` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_paperid` (`paperid`),
  UNIQUE KEY `uniq_doi` (`doi`),
  KEY `idx_rvid_hal_status` (`rvid`,`hal_status`),
  KEY `idx_uid` (`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
