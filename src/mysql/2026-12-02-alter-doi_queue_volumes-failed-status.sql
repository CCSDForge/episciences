-- doi_queue_volumes: 'failed' status, and the volume DOIs queued before the deposit was automated
-- (see docs/doi-management-workflow.md).
--
-- Apply this migration BEFORE deploying the code and BEFORE enabling the `doi:manage --all --request
-- --volumes` cron: the new code writes 'failed', and the cron deposits every 'assigned' row.
--
-- 1. doi_status: 'failed' (deposit rejected by Crossref, or set aside by step 3) is appended after the
--    legacy '' value: from the definition enum('assigned','requested','public',''), MySQL 8 applies the
--    change instantly (metadata only, no table copy). Running this statement again changes nothing.

ALTER TABLE `doi_queue_volumes`
    MODIFY `doi_status` enum ('assigned','requested','public','','failed')
        CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'assigned';

-- 2. Review the rows written by the former volume form, which only recorded the DOI: some may have been
--    deposited by hand at Crossref, others never meant to be registered. Check each DOI at
--    https://doi.org/ before going on.

SELECT DQ.id, DQ.vid, V.RVID, VS.VALUE AS conference_doi, DQ.date_init, DQ.date_updated
FROM doi_queue_volumes DQ
         JOIN VOLUME V ON V.VID = DQ.vid
         LEFT JOIN VOLUME_SETTING VS ON VS.VID = DQ.vid AND VS.SETTING = 'conference_proceedings_doi'
WHERE DQ.doi_status = 'assigned'
ORDER BY V.RVID, DQ.vid;

-- 3. Set them all aside: the cron does not deposit 'failed' rows, and the volume form shows them as
--    "Dépôt à reprendre". Saving the volume queues its DOI again ('assigned') for the next cron run.

UPDATE doi_queue_volumes
SET doi_status = 'failed'
WHERE doi_status = 'assigned';

-- 4. Mark as registered the DOIs that step 2 found already deposited at Crossref, by hand:
-- UPDATE doi_queue_volumes SET doi_status = 'public' WHERE vid IN (...);
