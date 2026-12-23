<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Zend_Db_Adapter_Abstract;

/**
 * Rows of review_reports in the state a test needs
 */
final class ReviewReportFixtures
{
    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function row(array $values = []): array
    {
        return $values + [
            'id' => 1,
            'paperid' => 999310,
            'docid' => 999311,
            'rvid' => 999312,
            'uid' => 42,
            'hal_id' => 'hal-01234567',
            'hal_version' => 1,
            'hal_status' => 'online',
            'hal_comment' => null,
            'doi' => '10.12345/jtest.999310.review',
            'doi_status' => 'assigned',
            'hal_doi_status' => 'pending',
            'relation_status' => 'pending',
            'last_error' => null,
            'metadata' => json_encode([
                'title' => 'Open Review of "Notes on the <Analytical> Engine & more"',
                'titleLanguage' => 'en',
                'language' => 'en',
                'licence' => 'https://creativecommons.org/licenses/by/4.0/',
                'authors' => [
                    ['given' => 'Ada', 'family' => 'Lovelace', 'role' => 'author', 'orcid' => '0000-0002-1825-0097', 'idHal' => null, 'affiliations' => [
                        ['name' => 'Analytical Society', 'structureId' => null, 'ror' => 'https://ror.org/02feahw73'],
                        ['name' => '', 'structureId' => 12, 'ror' => null],
                    ]],
                    ['given' => '', 'family' => 'Babbage', 'role' => 'editor', 'orcid' => null, 'idHal' => null, 'affiliations' => []],
                    ['given' => 'Grace', 'family' => 'Hopper', 'role' => 'reviewer', 'orcid' => null, 'idHal' => null, 'affiliations' => []],
                    ['given' => 'Secret', 'family' => 'Reviewer', 'role' => 'reviewer', 'orcid' => null, 'idHal' => null, 'affiliations' => []],
                ],
            ], JSON_THROW_ON_ERROR),
            'consents' => '[{"name":"Grace Hopper"}]',
            'file_name' => 'report.pdf',
            'report_date' => '2026-03-05',
            'origin' => 'deposit',
            'claimed_at' => null,
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function insert(Zend_Db_Adapter_Abstract $db, array $values = []): void
    {
        $row = self::row($values);
        unset($row['id']);
        $db->insert(T_REVIEW_REPORTS, $row);
    }
}
