<?php

declare(strict_types=1);

namespace unit\library\Episciences\Crossref;

use Episciences\Crossref\AutoUpdateResolver;
use Episciences\Crossref\AutoUpdateTarget;
use Episciences\Crossref\DoiDepositGuard;
use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CrossrefTestFixtures.php';
require_once __DIR__ . '/InMemoryDoiDepositRepository.php';

final class AutoUpdateResolverTest extends TestCase
{
    private function resolver(
        ?Episciences_Paper_DoiQueue $doiQueue,
        ?Episciences_Paper $publishedVersion = null,
        ?Episciences_Review $journal = null,
        bool $hasCredentials = true
    ): AutoUpdateResolver {
        $journal ??= CrossrefTestFixtures::journal();

        return new AutoUpdateResolver(
            new InMemoryDoiDepositRepository($doiQueue, $publishedVersion ?? CrossrefTestFixtures::publishedPaper()),
            new DoiDepositGuard(),
            $hasCredentials,
            static fn(int $rvid): ?Episciences_Review => $rvid === CrossrefTestFixtures::RVID ? $journal : null
        );
    }

    /** @return iterable<string, array{string}> */
    public static function updateStatuses(): iterable
    {
        yield 'public' => [Episciences_Paper_DoiQueue::STATUS_PUBLIC];
        yield 'update pending' => [Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING];
        yield 'update failed' => [Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED];
    }

    #[DataProvider('updateStatuses')]
    public function testARegisteredDoiOfAPublishedPaperIsUpdated(string $status): void
    {
        $target = $this->resolver(CrossrefTestFixtures::doiQueue($status))->resolve(CrossrefTestFixtures::PAPER_ID);

        self::assertInstanceOf(AutoUpdateTarget::class, $target);
        self::assertSame(CrossrefTestFixtures::PAPER_ID, $target->paperId);
        self::assertSame(CrossrefTestFixtures::DOI, $target->doi);
        self::assertSame(CrossrefTestFixtures::RVCODE, $target->journal->getCode());
    }

    /** @return iterable<string, array{string}> */
    public static function registrationStatuses(): iterable
    {
        yield 'assigned' => [Episciences_Paper_DoiQueue::STATUS_ASSIGNED];
        yield 'requested' => [Episciences_Paper_DoiQueue::STATUS_REQUESTED];
        yield 'failed' => [Episciences_Paper_DoiQueue::STATUS_FAILED];
    }

    #[DataProvider('registrationStatuses')]
    public function testADoiNotRegisteredAtCrossrefIsNeverUpdated(string $status): void
    {
        $reason = $this->resolver(CrossrefTestFixtures::doiQueue($status))->resolve(CrossrefTestFixtures::PAPER_ID);

        self::assertIsString($reason);
        self::assertStringContainsString(sprintf('"%s"', $status), $reason);
    }

    public function testAPaperWithoutDoiQueueEntryIsNotUpdated(): void
    {
        self::assertSame(
            'the DOI status is "none", not one of public, update-pending, update-failed',
            $this->resolver(null)->resolve(CrossrefTestFixtures::PAPER_ID)
        );
    }

    public function testAPaperWithoutPublishedVersionIsNotUpdated(): void
    {
        $resolver = new AutoUpdateResolver(
            new InMemoryDoiDepositRepository(CrossrefTestFixtures::doiQueue(Episciences_Paper_DoiQueue::STATUS_PUBLIC), null),
            new DoiDepositGuard(),
            true,
            static fn(int $rvid): Episciences_Review => CrossrefTestFixtures::journal()
        );

        self::assertSame('the paper has no published version', $resolver->resolve(CrossrefTestFixtures::PAPER_ID));
    }

    public function testAPaperOfAnUnknownJournalIsNotUpdated(): void
    {
        $paper = CrossrefTestFixtures::publishedPaper();
        $paper->setRvid(999);

        $reason = $this->resolver(CrossrefTestFixtures::doiQueue(Episciences_Paper_DoiQueue::STATUS_PUBLIC), $paper)
            ->resolve(CrossrefTestFixtures::PAPER_ID);

        self::assertSame('the journal #999 was not found', $reason);
    }

    public function testAJournalRegisteringItsDoisElsewhereIsNotUpdated(): void
    {
        $reason = $this->resolver(
            CrossrefTestFixtures::doiQueue(Episciences_Paper_DoiQueue::STATUS_PUBLIC),
            null,
            CrossrefTestFixtures::journal(agency: 'datacite')
        )->resolve(CrossrefTestFixtures::PAPER_ID);

        self::assertIsString($reason);
        self::assertStringContainsString('not Crossref', $reason);
    }

    public function testMissingCredentialsAreNotUpdated(): void
    {
        $reason = $this->resolver(CrossrefTestFixtures::doiQueue(Episciences_Paper_DoiQueue::STATUS_PUBLIC), null, null, false)
            ->resolve(CrossrefTestFixtures::PAPER_ID);

        self::assertSame('the Crossref credentials are not configured', $reason);
    }

    public function testAnUnpublishedVersionIsNotUpdated(): void
    {
        $paper = CrossrefTestFixtures::publishedPaper();
        $paper->setStatus(Episciences_Paper::STATUS_ACCEPTED);

        $reason = $this->resolver(CrossrefTestFixtures::doiQueue(Episciences_Paper_DoiQueue::STATUS_PUBLIC), $paper)
            ->resolve(CrossrefTestFixtures::PAPER_ID);

        self::assertIsString($reason);
        self::assertStringContainsString('is not published', $reason);
    }

    public function testAPaperWithoutDoiIsNotUpdated(): void
    {
        $reason = $this->resolver(
            CrossrefTestFixtures::doiQueue(Episciences_Paper_DoiQueue::STATUS_PUBLIC),
            CrossrefTestFixtures::publishedPaper('')
        )->resolve(CrossrefTestFixtures::PAPER_ID);

        self::assertSame('the paper has no DOI', $reason);
    }
}
