<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use DateTimeImmutable;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_Logger;
use Episciences_Repositories;
use Zend_Locale;
use Zend_Registry;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Publication date changed by the journal staff (savepublicationdate): the history of the paper follows the new date.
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
     */
    private function givenAcceptedPaper(): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => 99,
            'STATUS' => Episciences_Paper::STATUS_ACCEPTED,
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
}
