<?php

declare(strict_types=1);

namespace unit\library\Episciences\Crossref;

use Episciences\Crossref\CrossrefXmlInspector;
use Episciences\Crossref\DoiDepositGuard;
use Episciences\Crossref\DoiDepositOperation;
use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use Episciences_Review;
use Episciences_Review_DoiSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CrossrefTestFixtures.php';

final class DoiDepositGuardTest extends TestCase
{
    /** @param array<array-key, mixed> $legacyPrefixes */
    private function check(
        ?Episciences_Review $journal = null,
        string $expectedDoi = CrossrefTestFixtures::DOI,
        DoiDepositOperation $operation = DoiDepositOperation::Registration,
        ?Episciences_Paper_DoiQueue $doiQueue = null,
        ?Episciences_Paper $publishedVersion = null,
        bool $hasCredentials = true,
        bool $noQueue = false,
        bool $noPublishedVersion = false,
        array $legacyPrefixes = []
    ): ?string {
        return (new DoiDepositGuard($legacyPrefixes))->checkBeforeXml(
            $journal ?? CrossrefTestFixtures::journal(),
            CrossrefTestFixtures::PAPER_ID,
            $expectedDoi,
            $operation,
            $noQueue ? null : ($doiQueue ?? CrossrefTestFixtures::doiQueue(Episciences_Paper_DoiQueue::STATUS_ASSIGNED)),
            $noPublishedVersion ? null : ($publishedVersion ?? CrossrefTestFixtures::publishedPaper()),
            $hasCredentials
        );
    }

    public function testAcceptsARegistrationOfAPublishedPaper(): void
    {
        self::assertNull($this->check());
    }

    public function testAcceptsAnUpdateOfAPublicDoi(): void
    {
        self::assertNull($this->check(
            operation: DoiDepositOperation::Update,
            doiQueue: CrossrefTestFixtures::doiQueue(Episciences_Paper_DoiQueue::STATUS_PUBLIC)
        ));
    }

    public function testRefusesWithoutCredentials(): void
    {
        self::assertStringContainsString('credentials', (string) $this->check(hasCredentials: false));
    }

    public function testRefusesAJournalWithoutLoadedDoiSettings(): void
    {
        $journal = new Episciences_Review();
        $journal->setRvid(CrossrefTestFixtures::RVID);
        $journal->setCode(CrossrefTestFixtures::RVCODE);

        self::assertStringContainsString('not loaded', (string) $this->check(journal: $journal));
    }

    public function testRefusesAJournalRegisteringWithAnotherAgency(): void
    {
        self::assertStringContainsString('not Crossref', (string) $this->check(
            journal: CrossrefTestFixtures::journal(agency: 'datacite')
        ));
    }

    public function testRefusesAJournalWithDoiAssignmentDisabled(): void
    {
        self::assertStringContainsString('disabled', (string) $this->check(
            journal: CrossrefTestFixtures::journal(assignMode: Episciences_Review_DoiSettings::DOI_ASSIGN_MODE_DISABLED)
        ));
    }

    public function testRefusesAJournalWithAnInvalidPrefix(): void
    {
        self::assertStringContainsString('prefix', (string) $this->check(journal: CrossrefTestFixtures::journal(prefix: '')));
    }

    public function testRefusesAPaperWithoutQueueEntry(): void
    {
        self::assertStringContainsString('no doi_queue entry', (string) $this->check(noQueue: true));
    }

    /** @return iterable<string, array{DoiDepositOperation, string}> */
    public static function incompatibleStatuses(): iterable
    {
        yield 'registration of a public DOI' => [DoiDepositOperation::Registration, Episciences_Paper_DoiQueue::STATUS_PUBLIC];
        yield 'registration already requested' => [DoiDepositOperation::Registration, Episciences_Paper_DoiQueue::STATUS_REQUESTED];
        yield 'registration pending an update' => [DoiDepositOperation::Registration, Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING];
        yield 'update of an assigned DOI' => [DoiDepositOperation::Update, Episciences_Paper_DoiQueue::STATUS_ASSIGNED];
        yield 'update of a requested DOI' => [DoiDepositOperation::Update, Episciences_Paper_DoiQueue::STATUS_REQUESTED];
        yield 'update of a failed registration' => [DoiDepositOperation::Update, 'failed'];
    }

    #[DataProvider('incompatibleStatuses')]
    public function testRefusesAnIncompatibleQueueStatus(DoiDepositOperation $operation, string $status): void
    {
        self::assertStringContainsString('cannot be sent from the DOI status', (string) $this->check(
            operation: $operation,
            doiQueue: CrossrefTestFixtures::doiQueue($status)
        ));
    }

    public function testRefusesAPaperWithoutPublishedVersion(): void
    {
        self::assertStringContainsString('no published version', (string) $this->check(noPublishedVersion: true));
    }

    public function testRefusesAVersionThatIsNotPublished(): void
    {
        $paper = CrossrefTestFixtures::publishedPaper();
        $paper->setStatus(Episciences_Paper::STATUS_ACCEPTED);

        self::assertStringContainsString('is not published', (string) $this->check(publishedVersion: $paper));
    }

    public function testRefusesAVersionOfAnotherPaper(): void
    {
        $paper = CrossrefTestFixtures::publishedPaper();
        $paper->setPaperid(43);

        self::assertStringContainsString('belongs to paper #43', (string) $this->check(publishedVersion: $paper));
    }

    public function testRefusesAVersionOfAnotherJournal(): void
    {
        $paper = CrossrefTestFixtures::publishedPaper();
        $paper->setRvid(8);

        self::assertStringContainsString('of journal #8', (string) $this->check(publishedVersion: $paper));
    }

    public function testRefusesAVersionWithoutPublicationDate(): void
    {
        $paper = CrossrefTestFixtures::publishedPaper();
        $paper->setPublication_date('');

        self::assertStringContainsString('no publication date', (string) $this->check(publishedVersion: $paper));
    }

    public function testRefusesAnEmptyDoi(): void
    {
        self::assertStringContainsString('no DOI', (string) $this->check(expectedDoi: ''));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidDois(): iterable
    {
        yield 'not a DOI' => ['jtest.42'];
        yield 'space in the suffix' => ['10.12345/jtest 42'];
        yield 'control character' => ["10.12345/jtest\n42"];
        yield 'empty suffix' => ['10.12345/'];
        yield 'URL form' => ['https://doi.org/10.12345/jtest.42'];
    }

    #[DataProvider('invalidDois')]
    public function testRefusesAnInvalidDoi(string $doi): void
    {
        self::assertStringContainsString('not a valid DOI', (string) $this->check(
            expectedDoi: $doi,
            publishedVersion: CrossrefTestFixtures::publishedPaper($doi)
        ));
    }

    public function testRefusesADoiOutsideTheJournalPrefix(): void
    {
        self::assertStringContainsString('does not start with a prefix accepted', (string) $this->check(
            expectedDoi: '10.99999/jtest.42',
            publishedVersion: CrossrefTestFixtures::publishedPaper('10.99999/jtest.42')
        ));
    }

    private const LEGACY_DOI = '10.23638/jtest-old-42';

    /** @param array<array-key, mixed> $legacyPrefixes */
    private function checkLegacyDoi(DoiDepositOperation $operation, array $legacyPrefixes): ?string
    {
        $status = $operation === DoiDepositOperation::Update
            ? Episciences_Paper_DoiQueue::STATUS_PUBLIC
            : Episciences_Paper_DoiQueue::STATUS_ASSIGNED;

        return $this->check(
            expectedDoi: self::LEGACY_DOI,
            operation: $operation,
            doiQueue: CrossrefTestFixtures::doiQueue($status),
            publishedVersion: CrossrefTestFixtures::publishedPaper(self::LEGACY_DOI),
            legacyPrefixes: $legacyPrefixes
        );
    }

    public function testAcceptsAFormerPrefixOfTheJournalForAnUpdate(): void
    {
        self::assertNull($this->checkLegacyDoi(
            DoiDepositOperation::Update,
            [CrossrefTestFixtures::RVCODE => ['10.23638']]
        ));
    }

    /** @return iterable<string, array{string}> */
    public static function formerDoiFormats(): iterable
    {
        yield 'issue numbering' => ['10.23638/DMTCS-22-1-6'];
        yield 'parentheses and colon' => ['10.23638/LMCS-18(4:10)2022'];
        yield 'lower case and dots' => ['10.23638/jtest.old.42'];
    }

    /** The DOI format of the journal may have changed too: only the prefix and the DOI syntax are checked. */
    #[DataProvider('formerDoiFormats')]
    public function testAcceptsAnUpdateOfADoiInAFormerFormat(string $doi): void
    {
        self::assertNull($this->check(
            expectedDoi: $doi,
            operation: DoiDepositOperation::Update,
            doiQueue: CrossrefTestFixtures::doiQueue(Episciences_Paper_DoiQueue::STATUS_PUBLIC),
            publishedVersion: CrossrefTestFixtures::publishedPaper($doi),
            legacyPrefixes: [CrossrefTestFixtures::RVCODE => ['10.23638']]
        ));
    }

    public function testRefusesAFormerPrefixForARegistration(): void
    {
        // A registration creates a new, billed DOI: only the current prefix is allowed.
        self::assertStringContainsString('accepted for a registration (10.12345)', (string) $this->checkLegacyDoi(
            DoiDepositOperation::Registration,
            [CrossrefTestFixtures::RVCODE => ['10.23638']]
        ));
    }

    public function testRefusesAFormerPrefixListedForAnotherJournal(): void
    {
        self::assertStringContainsString('does not start with a prefix accepted', (string) $this->checkLegacyDoi(
            DoiDepositOperation::Update,
            ['otherjournal' => ['10.23638']]
        ));
    }

    /** @return iterable<string, array{array<array-key, mixed>}> */
    public static function invalidLegacyPrefixes(): iterable
    {
        yield 'not a prefix' => [[CrossrefTestFixtures::RVCODE => ['23638']]];
        yield 'prefix with a suffix' => [[CrossrefTestFixtures::RVCODE => ['10.23638/jtest']]];
        yield 'not a list' => [[CrossrefTestFixtures::RVCODE => '10.23638']];
        yield 'no journal code' => [['10.23638']];
    }

    /** @param array<array-key, mixed> $legacyPrefixes */
    #[DataProvider('invalidLegacyPrefixes')]
    public function testIgnoresInvalidFormerPrefixes(array $legacyPrefixes): void
    {
        self::assertNotNull($this->checkLegacyDoi(DoiDepositOperation::Update, $legacyPrefixes));
    }

    public function testRefusesWhenTheDatabaseHoldsAnotherDoi(): void
    {
        self::assertStringContainsString('holds the DOI "10.12345/jtest.43"', (string) $this->check(
            publishedVersion: CrossrefTestFixtures::publishedPaper('10.12345/jtest.43')
        ));
    }

    // -------------------------------------------------------------------------
    // Proceedings volume DOI
    // -------------------------------------------------------------------------

    private const PROCEEDINGS_DOI = '10.12345/jtest.proceedings.icalp';

    public function testAcceptsAProceedingsDoiOfTheJournal(): void
    {
        self::assertNull((new DoiDepositGuard())->checkProceedingsDoi(CrossrefTestFixtures::journal(), self::PROCEEDINGS_DOI, true));
    }

    /** @return iterable<string, array{Episciences_Review, string, bool, string}> */
    public static function refusedProceedingsDois(): iterable
    {
        yield 'no credentials' => [CrossrefTestFixtures::journal(), self::PROCEEDINGS_DOI, false, 'credentials'];
        yield 'another agency' => [CrossrefTestFixtures::journal(agency: 'datacite'), self::PROCEEDINGS_DOI, true, 'not Crossref'];
        yield 'assignment disabled' => [
            CrossrefTestFixtures::journal(assignMode: Episciences_Review_DoiSettings::DOI_ASSIGN_MODE_DISABLED),
            self::PROCEEDINGS_DOI, true, 'disabled',
        ];
        yield 'invalid DOI' => [CrossrefTestFixtures::journal(), '10.12345/jtest proceedings', true, 'not a valid DOI'];
        yield 'another prefix' => [CrossrefTestFixtures::journal(), '10.99999/jtest.proceedings.icalp', true, 'accepted for a registration (10.12345)'];
    }

    #[DataProvider('refusedProceedingsDois')]
    public function testRefusesAProceedingsDoi(Episciences_Review $journal, string $doi, bool $hasCredentials, string $reason): void
    {
        self::assertStringContainsString($reason, (string) (new DoiDepositGuard())->checkProceedingsDoi($journal, $doi, $hasCredentials));
    }

    public function testRefusesAProceedingsDoiWithAFormerPrefixOfTheJournal(): void
    {
        $guard = new DoiDepositGuard([CrossrefTestFixtures::RVCODE => ['10.23638']]);

        self::assertStringContainsString(
            'does not start with a prefix accepted',
            (string) $guard->checkProceedingsDoi(CrossrefTestFixtures::journal(), '10.23638/jtest.proceedings.icalp', true)
        );
    }

    public function testTheDoiOfAReviewReportIsANewDoiOfTheJournal(): void
    {
        $guard = new DoiDepositGuard([CrossrefTestFixtures::RVCODE => ['10.23638']]);

        self::assertNull($guard->checkReviewReportDoi(CrossrefTestFixtures::journal(), CrossrefTestFixtures::DOI . '.review', true));
        self::assertNotNull($guard->checkReviewReportDoi(CrossrefTestFixtures::journal(), '10.23638/jtest.42.review', true));
        self::assertNotNull($guard->checkReviewReportDoi(CrossrefTestFixtures::journal(agency: 'datacite'), CrossrefTestFixtures::DOI . '.review', true));
    }

    public function testAcceptsTheMatchingXml(): void
    {
        self::assertNull($this->checkXml(CrossrefTestFixtures::depositXml()));
    }

    public function testRefusesAMalformedXml(): void
    {
        self::assertStringContainsString('malformed XML', (string) $this->checkXml('<doi_batch>'));
    }

    public function testRefusesAnXmlWithoutArticle(): void
    {
        self::assertStringContainsString('0 journal articles', (string) $this->checkXml(CrossrefTestFixtures::depositXml([])));
    }

    public function testRefusesAnXmlWithSeveralArticles(): void
    {
        self::assertStringContainsString('2 journal articles', (string) $this->checkXml(
            CrossrefTestFixtures::depositXml([CrossrefTestFixtures::DOI, '10.12345/jtest.43'])
        ));
    }

    public function testRefusesAnXmlWithAnotherDoi(): void
    {
        self::assertStringContainsString('differs from the expected DOI', (string) $this->checkXml(
            CrossrefTestFixtures::depositXml(['10.12345/jtest.43'])
        ));
    }

    public function testRefusesAnXmlWithAnotherLandingPage(): void
    {
        self::assertStringContainsString('landing page', (string) $this->checkXml(
            CrossrefTestFixtures::depositXml(resource: 'https://attacker.example/42')
        ));
    }

    private function checkXml(string $xml): ?string
    {
        return (new DoiDepositGuard())->checkXml(
            (new CrossrefXmlInspector())->inspect($xml),
            CrossrefTestFixtures::DOI,
            CrossrefTestFixtures::landingPage()
        );
    }
}
