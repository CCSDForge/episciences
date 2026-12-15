-- Add the repository licenses outside the SPDX list to the `license_spdx` table (arXiv non-exclusive license,
-- arXiv assumed license of the 1991-2003 submissions, HAL authorisation v1), so that the papers deposited
-- under them get a license code instead of an unrecognized license.
-- Codes outside the SPDX list (LicenseRef- prefix): kept by scripts/ImportSpdxLicenseListCommand.php,
-- which only inserts or updates the codes of the SPDX list.
-- Not recommended: not offered in the license form of the papers nor in the allowed licenses of the journals
-- (not open licenses); resolved from the license URL of the repository.
-- Existing papers: php scripts/console.php papers:licenses --resolve [--rvcode ...] (papers without code only)
-- Modified: 2026-12-08

INSERT INTO `license_spdx` (`code`, `name`, `recommended`)
VALUES ('LicenseRef-arXiv-nonexclusive-distrib-1.0', 'arXiv.org - Non-exclusive license to distribute', 0),
       ('LicenseRef-arXiv-assumed-1991-2003', 'arXiv.org - Assumed non-exclusive license to distribute', 0),
       ('LicenseRef-HAL-authorisation-1.0', 'HAL authorisation v1', 0) AS `new`
ON DUPLICATE KEY UPDATE `name` = `new`.`name`, `recommended` = `new`.`recommended`;
