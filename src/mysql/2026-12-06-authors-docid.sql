-- Authors of a paper per version, only when the author list changes between versions.
-- docid NULL: reference row of the paper, the authors of its latest version (one row per paper);
-- docid set: authors of a former version, kept when a new version changed the author list.
-- Date: 2026-12-06
--
-- WARNING: run this script only once, on a table without the `docid` column
-- (SHOW COLUMNS FROM `authors` LIKE 'docid'; must return nothing).
-- Once the table is migrated, the rows of the former versions may hold the same authors as other rows of
-- the paper: step 1 does not look at `docid` and would delete them, before step 2 fails on the existing column.

-- 1. Duplicate rows of a paper with the same content (former insertions instead of updates): the first one is kept.
--    Duplicates whose content differs are not deleted: the unique key below then fails, list them with
--    SELECT paperid, COUNT(*), COUNT(DISTINCT MD5(authors)) FROM authors
--    GROUP BY paperid HAVING COUNT(DISTINCT MD5(authors)) > 1;
--    The aliases are not SQL keywords, so that the SQL parser of phpMyAdmin accepts the statement.
DELETE extra_row
FROM `authors` extra_row
JOIN `authors` kept_row
    ON kept_row.`paperid` = extra_row.`paperid`
    AND kept_row.`idauthors` < extra_row.`idauthors`
    AND MD5(kept_row.`authors`) = MD5(extra_row.`authors`);

-- 2. Version of the row; a single reference row per paper, a single row per former version
ALTER TABLE `authors`
    ADD `docid` int UNSIGNED NULL DEFAULT NULL COMMENT 'NULL: authors of the latest version; set: authors of a former version' AFTER `paperid`,
    ADD `docid_key` int UNSIGNED GENERATED ALWAYS AS (IFNULL(`docid`, 0)) STORED,
    ADD UNIQUE KEY `paperid_docid` (`paperid`, `docid_key`);
