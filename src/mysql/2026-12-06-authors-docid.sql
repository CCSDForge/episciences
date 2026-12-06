-- Authors of a paper per version, only when the author list changes between versions.
-- docid NULL: reference row of the paper, the authors of its latest version (one row per paper);
-- docid set: authors of a former version, kept when a new version changed the author list.
-- Date: 2026-12-06

-- 1. Duplicate rows of a paper with the same content (former insertions instead of updates): the first one is kept.
--    Duplicates whose content differs are not deleted: the unique key below then fails, list them with
--    SELECT paperid, COUNT(*), COUNT(DISTINCT MD5(authors)) FROM authors GROUP BY paperid HAVING COUNT(*) > 1;
DELETE duplicate
FROM `authors` duplicate
JOIN `authors` kept
    ON kept.`paperid` = duplicate.`paperid`
    AND kept.`idauthors` < duplicate.`idauthors`
    AND MD5(kept.`authors`) = MD5(duplicate.`authors`);

-- 2. Version of the row; a single reference row per paper, a single row per former version
ALTER TABLE `authors`
    ADD `docid` int UNSIGNED NULL DEFAULT NULL COMMENT 'NULL: authors of the latest version; set: authors of a former version' AFTER `paperid`,
    ADD `docid_key` int UNSIGNED GENERATED ALWAYS AS (IFNULL(`docid`, 0)) STORED,
    ADD UNIQUE KEY `paperid_docid` (`paperid`, `docid_key`);
