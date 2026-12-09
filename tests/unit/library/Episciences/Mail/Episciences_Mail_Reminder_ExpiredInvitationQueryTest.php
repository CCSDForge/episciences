<?php

declare(strict_types=1);

namespace unit\library\Episciences\Mail;

use Episciences_Mail_Reminder;
use Episciences_User_Assignment;
use Episciences_User_Invitation;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;
use Zend_Locale;
use Zend_Registry;
use Zend_Translate;

/**
 * The expired invitation reminder concerns the invitations whose latest row (highest ID of the assignment) is still
 * pending, DELAY days after their expiration date, then every REPETITION days.
 * Rows are inserted in a transaction that is rolled back after each test.
 *
 * @covers Episciences_Mail_Reminder::getExpiredInvitationQuery
 * @covers Episciences_Mail_Reminder::getLatestPendingInvitationsQuery
 */
final class Episciences_Mail_Reminder_ExpiredInvitationQueryTest extends TestCase
{
    private const DOCID = 999401;
    private const UID = 999402;
    private const SENDING_DATE = '2024-01-01 10:00:00';
    private const EXPIRATION_DATE = '2024-02-01 10:00:00';

    private Zend_Db_Adapter_Abstract $db;

    /** @var string[] registry entries set by this test, removed after it */
    private array $registered = [];

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }
        $this->db = $db;

        // the constructor sets the locale of the reminder (see Episciences_Mail_ReminderTest)
        $this->register('Zend_Locale', static fn() => new Zend_Locale('en'));
        $this->register('languages', static fn() => ['en', 'fr']);
        $this->register('Zend_Translate', static fn() => new Zend_Translate([
            'adapter' => Zend_Translate::AN_ARRAY,
            'content' => ['' => ''],
            'locale' => 'en',
        ]));

        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();

        foreach ($this->registered as $key) {
            Zend_Registry::getInstance()->offsetUnset($key);
        }
        $this->registered = [];
    }

    /**
     * Sets a registry entry only if it is missing, and remembers it to remove it after the test
     */
    private function register(string $key, callable $value): void
    {
        if (!Zend_Registry::isRegistered($key)) {
            Zend_Registry::set($key, $value());
            $this->registered[] = $key;
        }
    }

    /**
     * An invitation of the reviewer and its answers (one assignment and one invitation row by step, same AID)
     *
     * @param array<int, array{0: string, 1: string}> $steps (status of the invitation, status of the assignment)
     */
    private function insertInvitation(array $steps, int $rvid = RVID, string $expirationDate = self::EXPIRATION_DATE): void
    {
        $aid = null;

        foreach ($steps as [$invitationStatus, $assignmentStatus]) {
            $this->db->insert(T_ASSIGNMENTS, [
                'RVID' => $rvid,
                'ITEMID' => self::DOCID,
                'ITEM' => 'paper',
                'UID' => self::UID,
                'TMP_USER' => 0,
                'ROLEID' => 'reviewer',
                'STATUS' => $assignmentStatus,
                'WHEN' => self::SENDING_DATE,
            ]);
            $assignmentId = (int)$this->db->lastInsertId();
            $aid ??= $assignmentId;

            $this->db->insert(T_USER_INVITATIONS, [
                'AID' => $aid,
                'STATUS' => $invitationStatus,
                'SENDING_DATE' => self::SENDING_DATE,
                'EXPIRATION_DATE' => $expirationDate,
            ]);
            $this->db->update(T_ASSIGNMENTS, ['INVITATION_ID' => (int)$this->db->lastInsertId()], ['ID = ?' => $assignmentId]);
        }
    }

    private function insertPendingInvitation(int $rvid = RVID, string $expirationDate = self::EXPIRATION_DATE): void
    {
        $this->insertInvitation(
            [[Episciences_User_Invitation::STATUS_PENDING, Episciences_User_Assignment::STATUS_PENDING]],
            $rvid,
            $expirationDate
        );
    }

    /**
     * @param string $date reference date of the reminder
     * @param int $delay days after the expiration date
     * @param int $repetition days between two reminders (0: a single reminder)
     * @return int[] the docids returned by the query (only the test paper)
     */
    private function fetchDocids(string $date, int $delay, int $repetition = 0): array
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRvid(RVID);
        $reminder->setDelay($delay);
        $reminder->setRepetition($repetition);

        $query = new ReflectionMethod(Episciences_Mail_Reminder::class, 'getExpiredInvitationQuery');
        $sql = $query->invoke($reminder, $this->db->quote($date));
        // the database may hold other invitations of the journal
        $sql->where('ua.ITEMID = ?', self::DOCID);

        return array_map('intval', array_column($this->db->fetchAll($sql), 'DOCID'));
    }

    /**
     * Invitation expired on 2024-02-01, reminder 2 days later
     *
     * @return array<string, array{0: string, 1: bool}> (reference date, reminded)
     */
    public static function singleReminderDates(): array
    {
        return [
            'expiration day' => ['2024-02-01', false],
            'the day after the expiration' => ['2024-02-02', false],
            'delay reached' => ['2024-02-03', true],
            'the day after the reminder' => ['2024-02-04', false],
        ];
    }

    /**
     * @dataProvider singleReminderDates
     */
    public function testAPendingInvitationIsRemindedDelayDaysAfterItsExpiration(string $date, bool $reminded): void
    {
        $this->insertPendingInvitation();

        $this->assertSame($reminded ? [self::DOCID] : [], $this->fetchDocids($date, 2));
    }

    public function testADelayOfZeroIsSentTheDayAfterTheExpirationNotOnTheExpirationDay(): void
    {
        $this->insertPendingInvitation();

        $this->assertSame([], $this->fetchDocids('2024-02-01', 0));
        $this->assertSame([self::DOCID], $this->fetchDocids('2024-02-02', 0));
    }

    /**
     * Invitation expired on 2024-02-01, first reminder 2 days later, then every 3 days
     *
     * @return array<string, array{0: string, 1: bool}> (reference date, reminded)
     */
    public static function repeatedReminderDates(): array
    {
        return [
            'before the expiration, at a multiple of the repetition' => ['2024-01-31', false],
            'expiration day' => ['2024-02-01', false],
            'first reminder' => ['2024-02-03', true],
            'between two reminders' => ['2024-02-04', false],
            'second reminder' => ['2024-02-06', true],
            'third reminder' => ['2024-02-09', true],
        ];
    }

    /**
     * @dataProvider repeatedReminderDates
     */
    public function testARepeatedReminderIsSentEveryRepetitionDaysAfterTheFirstOne(string $date, bool $reminded): void
    {
        $this->insertPendingInvitation();

        $this->assertSame($reminded ? [self::DOCID] : [], $this->fetchDocids($date, 2, 3));
    }

    /**
     * @return array<string, array{0: string, 1: string}> (status of the latest invitation row, of its assignment)
     */
    public static function answeredInvitations(): array
    {
        return [
            'accepted' => [Episciences_User_Invitation::STATUS_ACCEPTED, Episciences_User_Assignment::STATUS_ACTIVE],
            'declined' => [Episciences_User_Invitation::STATUS_DECLINED, Episciences_User_Assignment::STATUS_DECLINED],
            'cancelled' => [Episciences_User_Invitation::STATUS_CANCELLED, Episciences_User_Assignment::STATUS_CANCELLED],
        ];
    }

    /**
     * @dataProvider answeredInvitations
     */
    public function testAnAnsweredInvitationIsNotReminded(string $invitationStatus, string $assignmentStatus): void
    {
        $this->insertInvitation([
            [Episciences_User_Invitation::STATUS_PENDING, Episciences_User_Assignment::STATUS_PENDING],
            [$invitationStatus, $assignmentStatus],
        ]);

        $this->assertSame([], $this->fetchDocids('2024-02-03', 2));
    }

    public function testAnInvitationThatHasNotExpiredIsNotReminded(): void
    {
        $this->insertPendingInvitation(RVID, '2024-02-10 10:00:00');

        $this->assertSame([], $this->fetchDocids('2024-02-03', 2));
    }

    public function testAnInvitationOfAnotherJournalIsNotReminded(): void
    {
        $this->insertPendingInvitation(RVID + 1);

        $this->assertSame([], $this->fetchDocids('2024-02-03', 2));
    }
}
