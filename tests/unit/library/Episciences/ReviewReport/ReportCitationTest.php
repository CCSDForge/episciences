<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Episciences\ReviewReport\ReportCitation;
use Episciences\ReviewReport\ReviewReport;
use PHPUnit\Framework\TestCase;
use Seboettg\CiteProc\CiteProc;
use Seboettg\CiteProc\StyleSheet;

require_once __DIR__ . '/ReviewReportFixtures.php';

final class ReportCitationTest extends TestCase
{
    public function testTheCitationIsRenderedWithoutTheReviewersWhoDidNotConsent(): void
    {
        $citation = $this->render([]);

        self::assertStringContainsString('Lovelace, A.', $citation);
        self::assertStringContainsString('Hopper, G.', $citation);
        self::assertStringNotContainsString('Reviewer', strip_tags($citation));
        self::assertStringContainsString('https://doi.org/10.12345/jtest.999310.review', $citation);
    }

    public function testNamesAreRenderedAsText(): void
    {
        $citation = $this->render(['metadata' => json_encode([
            'title' => 'Review <img src="t">', 'titleLanguage' => 'en', 'language' => 'en', 'licence' => 'https://creativecommons.org/licenses/by/4.0/',
            'authors' => [['given' => '<img src="g">Ada', 'family' => '<img src="f">Lovelace', 'role' => 'author', 'orcid' => null, 'idHal' => null, 'affiliations' => []]],
        ], JSON_THROW_ON_ERROR)]);

        self::assertStringContainsString('Lovelace', $citation);
        self::assertStringNotContainsString('<img', $citation);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function render(array $row): string
    {
        $json = ReportCitation::toCslJson(ReviewReport::fromRow(ReviewReportFixtures::row($row)), 'JTest');

        return (new CiteProc(StyleSheet::loadStyleSheet('apa'), 'en-US'))->render(json_decode("[$json]", false, 512, JSON_THROW_ON_ERROR), 'bibliography');
    }
}
