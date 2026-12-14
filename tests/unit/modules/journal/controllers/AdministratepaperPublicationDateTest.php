<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use DateTimeImmutable;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_Logger;
use Episciences_Repositories;
use PHPUnit\Framework\Attributes\DataProvider;
use Zend_Locale;
use Zend_Registry;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Publication date changed by the journal staff (savepublicationdate): the history of the paper follows the new date;
 * the secretaries who may manage the paper change it.
 */
final class AdministratepaperPublicationDateTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;

    private mixed $previousLocale = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        $registry = Zend_Registry::getInstance();
        $this->previousLocale = $registry->isRegistered('Zend_Locale') ? $registry->get('Zend_Locale') : null;
        $registry->set('Zend_Locale', new Zend_Locale('en_US'));

        $this->db->recordPreparedStatements();
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->previousLocale !== null) {
            Zend_Registry::set('Zend_Locale', $this->previousLocale);
        } else {
            Zend_Registry::getInstance()->offsetUnset('Zend_Locale');
        }
    }

    private static function daysAgo(int $days): string
    {
        return (new DateTimeImmutable('today'))->modify(sprintf('-%d days', $days))->format('Y-m-d');
    }

    /**
     * An accepted paper (not published: neither indexed nor announced), accepted ten days ago
     *
     * @param int $status status of the paper, accepted unless a test changes it
     */
    private function givenAcceptedPaper(int $status = Episciences_Paper::STATUS_ACCEPTED): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => 99,
            'STATUS' => $status,
            'VERSION' => 1,
            'IDENTIFIER' => '0123.45678',
            'REPOID' => (int)Episciences_Repositories::ARXIV_REPO_ID,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => self::daysAgo(5) . ' 00:00:00',
        ]]);
        $this->db->respondTo('/FROM `' . T_LOGS . '`/', [[
            'DATE' => self::daysAgo(10) . ' 00:00:00',
            'STATUS' => Episciences_Paper::STATUS_ACCEPTED,
            'ACTION' => Episciences_Paper_Logger::CODE_STATUS,
        ]]);
    }

    /**
     * @return list<array{sql: string, bind: array<mixed>}>
     */
    private function historyDateUpdates(): array
    {
        return array_values(array_filter(
            $this->db->queries(),
            static fn(array $query): bool => str_contains($query['sql'], 'UPDATE PAPER_LOG')
        ));
    }

    public function testHistoryOfThePaperFollowsTheNewPublicationDate(): void
    {
        $this->givenAcceptedPaper();
        $newDate = self::daysAgo(2);

        $result = $this->dispatch(AdministratepaperController::class, 'savepublicationdate', $this->xhrPostRequest([
            'docid' => (string)self::DOCID,
            'publication-date-value-' . self::DOCID => $newDate,
        ], true));

        self::assertSame(200, $result->statusCode());
        self::assertNotSame('', $result->output, 'the new date is answered');
        $updates = $this->historyDateUpdates();
        self::assertCount(1, $updates);
        self::assertStringNotContainsString($newDate, $updates[0]['sql'], 'the values are bound, not written in the statement');
        self::assertStringNotContainsString((string)self::DOCID, $updates[0]['sql']);
        // the posted docid is bound as a number
        self::assertSame([$newDate, self::DOCID, Episciences_Paper::STATUS_ACCEPTED], $updates[0]['bind']);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function postPublicationDate(array $post = []): DispatchResult
    {
        return $this->dispatch(AdministratepaperController::class, 'savepublicationdate', $this->xhrPostRequest($post + [
            'docid' => (string)self::DOCID,
            'publication-date-value-' . self::DOCID => self::daysAgo(2),
        ], true));
    }

    /**
     * The refusal is explained by the {message} of a JSON answer, which the page displays
     */
    private function assertRefusedWith(DispatchResult $result, int $httpCode, string $message): void
    {
        self::assertSame($httpCode, $result->statusCode());
        self::assertSame(['message' => $message], $result->json());
        self::assertNull($result->redirectUrl());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->historyDateUpdates());
    }

    public function testPublicationDateIsAText(): void
    {
        $this->givenAcceptedPaper();

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED);
        try {
            $result = $this->postPublicationDate(['publication-date-value-' . self::DOCID => [self::daysAgo(2)]]);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);

        $this->assertRefusedWith($result, 400, 'Invalid request');
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusablePaperIds(): iterable
    {
        yield 'list of ids' => [[(string)self::DOCID]];
        yield 'zero' => ['0'];
        yield 'text' => ['twelve'];
    }

    #[DataProvider('unusablePaperIds')]
    public function testPublicationDateOfAnUnusablePaperIdIsAnsweredAsUnknown(mixed $docId): void
    {
        $this->givenAcceptedPaper();

        $result = $this->postPublicationDate(['docid' => $docId]);

        $this->assertRefusedWith($result, 404, 'Le document demandé n’existe pas.');
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    public function testPublicationDateOfAnOwnSubmissionIsKept(): void
    {
        $this->givenAcceptedPaper();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], 99);

        $result = $this->postPublicationDate();

        $this->assertRefusedWith($result, 403, 'Vous ne pouvez pas modifier un article que vous avez vous-même déposé.');
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'own_submission']], $this->loggedEvents());
    }

    public function testPublicationDateOfARemovedPaperIsKept(): void
    {
        $this->givenAcceptedPaper(Episciences_Paper::STATUS_REMOVED);

        $result = $this->postPublicationDate();

        $this->assertRefusedWith($result, 403, 'Le document demandé a été supprimé par la revue.');
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'deleted_or_removed']], $this->loggedEvents());
    }

    public function testPublicationDateIsChangedByTheSecretariesOnly(): void
    {
        $this->givenAcceptedPaper();
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);

        $result = $this->postPublicationDate();

        $this->assertRefusedWith($result, 403, "Vous n'avez pas les droits suffisants pour modifier cet article");
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'paper_permissions']], $this->loggedEvents());
    }
}
