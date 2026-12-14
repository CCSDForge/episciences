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
 * pending, DELAY days after their expiration date, then every REPETITION days, until the editorial team gets another
 * reviewer on the paper.
 * Rows are inserted in a transaction that is rolled back after each test.
 *
 * @covers Episciences_Mail_Reminder::getExpiredInvitationQuery
 * @covers Episciences_Mail_Reminder::getLatestPendingInvitationsQuery
 * @covers Episciences_Mail_Reminder::getReviewerAddedSinceExpirationQuery
 */
final class Episciences_Mail_Reminder_ExpiredInvitationQueryTest extends TestCase
{
    private const int DOCID = 999401;
    private const int UID = 999402;
    private const string SENDING_DATE = '2024-01-01 10:00:00';
    private const string EXPIRATION_DATE = '2024-02-01 10:00:00';

    private ?Zend_Db_Adapter_Abstract $db = null;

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
    private function insertInvitation(
        array $steps,
        int $rvid = RVID,
        string $expirationDate = self::EXPIRATION_DATE,
        int $uid = self::UID,
        string $sendingDate = self::SENDING_DATE
    ): void {
        $aid = null;

        foreach ($steps as [$invitationStatus, $assignmentStatus]) {
            $this->db->insert(T_ASSIGNMENTS, [
                'RVID' => $rvid,
                'ITEMID' => self::DOCID,
                'ITEM' => 'paper',
                'UID' => $uid,
                'TMP_USER' => 0,
                'ROLEID' => 'reviewer',
                'STATUS' => $assignmentStatus,
                'WHEN' => $sendingDate,
            ]);
            $assignmentId = (int)$this->db->lastInsertId();
            $aid ??= $assignmentId;

            $this->db->insert(T_USER_INVITATIONS, [
                'AID' => $aid,
                'STATUS' => $invitationStatus,
                'SENDING_DATE' => $sendingDate,
                'EXPIRATION_DATE' => $expirationDate,
            ]);
            $this->db->update(T_ASSIGNMENTS, ['INVITATION_ID' => (int)$this->db->lastInsertId()], ['ID = ?' => $assignmentId]);
        }
    }

    /**
     * A reviewer assignment row of the test paper, without invitation row
     *
     * @param int|null $invitationId null: a reviewer assigned without invitation
     */
    private function insertAssignment(int $uid, string $status, string $when, ?int $invitationId = null): void
    {
        $this->db->insert(T_ASSIGNMENTS, [
            'RVID' => RVID,
            'ITEMID' => self::DOCID,
            'ITEM' => 'paper',
            'UID' => $uid,
            'TMP_USER' => 0,
            'ROLEID' => 'reviewer',
            'STATUS' => $status,
            'WHEN' => $when,
            'INVITATION_ID' => $invitationId,
        ]);
    }

    private function insertPendingInvitation(
        int $rvid = RVID,
        string $expirationDate = self::EXPIRATION_DATE,
        int $uid = self::UID,
        string $sendingDate = self::SENDING_DATE
    ): void {
        $this->insertInvitation(
            [[Episciences_User_Invitation::STATUS_PENDING, Episciences_User_Assignment::STATUS_PENDING]],
            $rvid,
            $expirationDate,
            $uid,
            $sendingDate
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
        return array_map('intval', array_column($this->fetchRows($date, $delay, $repetition), 'DOCID'));
    }

    /**
     * @return array<int, array<string, mixed>> the rows of the query for the test paper
     */
    private function fetchRows(string $date, int $delay, int $repetition = 0): array
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRvid(RVID);
        $reminder->setDelay($delay);
        $reminder->setRepetition($repetition);

        $query = new ReflectionMethod(Episciences_Mail_Reminder::class, 'getExpiredInvitationQuery');
        $sql = $query->invoke($reminder, $this->db->quote($date));
        // the database may hold other invitations of the journal
        $sql->where('ua.ITEMID = ?', self::DOCID);

        return $this->db->fetchAll($sql);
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

    /**
     * The test invitation expired on 2024-02-01 at 10:00: a reviewer invited on the paper from the expiration day (the
     * same one, or someone else, whatever the answer) means the editorial team has replaced it
     *
     * @return array<string, array{0: int, 1: array<int, array{0: string, 1: string}>, 2: string}>
     *     (reviewer, invitation steps, sending date)
     */
    public static function reviewersInvitedSinceTheExpiration(): array
    {
        $pending = [Episciences_User_Invitation::STATUS_PENDING, Episciences_User_Assignment::STATUS_PENDING];
        $accepted = [Episciences_User_Invitation::STATUS_ACCEPTED, Episciences_User_Assignment::STATUS_ACTIVE];

        return [
            'same reviewer re-invited after the expiration' => [self::UID, [$pending], '2024-02-02 10:00:00'],
            'same reviewer re-invited after the expiration, then accepted' => [self::UID, [$pending, $accepted], '2024-02-02 10:00:00'],
            'another reviewer invited after the expiration' => [self::UID + 1, [$pending], '2024-02-02 10:00:00'],
            'same reviewer re-invited on the expiration day, before the expiration time' => [self::UID, [$pending], '2024-02-01 08:00:00'],
        ];
    }

    /**
     * @dataProvider reviewersInvitedSinceTheExpiration
     * @param array<int, array{0: string, 1: string}> $steps
     */
    public function testTheReminderStopsOnceAReviewerIsInvitedSinceTheExpiration(int $uid, array $steps, string $sendingDate): void
    {
        $this->insertPendingInvitation();
        $this->insertInvitation($steps, RVID, '2024-03-02 10:00:00', $uid, $sendingDate);

        // repeated reminder: without the new invitation, 2024-02-06 is a reminder day
        $this->assertSame([], $this->fetchDocids('2024-02-06', 2, 3));
    }

    /**
     * The pending row of an invitation is saved before the invitation: when the invitation fails to save, the row
     * stays without INVITATION_ID and no reviewer has been invited
     */
    public function testAPendingRowWhoseInvitationWasNotSavedDoesNotStopTheReminder(): void
    {
        $this->insertPendingInvitation();
        $this->insertAssignment(self::UID + 1, Episciences_User_Assignment::STATUS_PENDING, '2024-02-02 10:00:00');

        $this->assertSame([self::DOCID], $this->fetchDocids('2024-02-06', 2, 3));
    }

    public function testTheReminderStopsOnceAReviewerIsAssignedWithoutInvitation(): void
    {
        $this->insertPendingInvitation();
        $this->insertAssignment(self::UID + 1, Episciences_User_Assignment::STATUS_ACTIVE, '2024-02-02 10:00:00');

        $this->assertSame([], $this->fetchDocids('2024-02-06', 2, 3));
    }

    /**
     * A reviewer added before the expiration of the test invitation is a second reviewer, not an answer to the
     * expiration
     *
     * @return array<string, array{0: array<int, array{0: string, 1: string}>, 1: string}> (invitation steps, sending date)
     */
    public static function reviewersInvitedBeforeTheExpiration(): array
    {
        $pending = [Episciences_User_Invitation::STATUS_PENDING, Episciences_User_Assignment::STATUS_PENDING];
        $accepted = [Episciences_User_Invitation::STATUS_ACCEPTED, Episciences_User_Assignment::STATUS_ACTIVE];

        return [
            'invited before the test invitation' => [[$pending], '2023-12-15 10:00:00'],
            'invited while the test invitation was open' => [[$pending], '2024-01-15 10:00:00'],
            'invited while the test invitation was open, then accepted' => [[$pending, $accepted], '2024-01-15 10:00:00'],
            'invited the day before the expiration' => [[$pending], '2024-01-31 23:00:00'],
        ];
    }

    /**
     * @dataProvider reviewersInvitedBeforeTheExpiration
     * @param array<int, array{0: string, 1: string}> $steps
     */
    public function testAReviewerInvitedBeforeTheExpirationDoesNotStopTheReminder(array $steps, string $sendingDate): void
    {
        $this->insertPendingInvitation();
        $this->insertInvitation($steps, RVID, '2024-03-01 10:00:00', self::UID + 1, $sendingDate);

        $this->assertSame([self::DOCID], $this->fetchDocids('2024-02-06', 2, 3));
    }

    public function testAReviewerAssignedWithoutInvitationBeforeTheExpirationDoesNotStopTheReminder(): void
    {
        $this->insertPendingInvitation();
        $this->insertAssignment(self::UID + 1, Episciences_User_Assignment::STATUS_ACTIVE, '2024-01-20 10:00:00');

        $this->assertSame([self::DOCID], $this->fetchDocids('2024-02-06', 2, 3));
    }

    /**
     * The answer to an invitation sent before the expiration adds an assignment row after it: it is not a new
     * reviewer
     *
     * @return array<string, array{0: string}> (status of the assignment row added by the answer)
     */
    public static function answersToAnEarlierInvitation(): array
    {
        return [
            'accepted' => [Episciences_User_Assignment::STATUS_ACTIVE],
            'declined' => [Episciences_User_Assignment::STATUS_DECLINED],
            'cancelled' => [Episciences_User_Assignment::STATUS_CANCELLED],
        ];
    }

    /**
     * @dataProvider answersToAnEarlierInvitation
     */
    public function testTheAnswerToAnEarlierInvitationDoesNotStopTheReminder(string $assignmentStatus): void
    {
        $this->insertPendingInvitation();
        $this->insertPendingInvitation(RVID, '2024-01-15 10:00:00', self::UID + 1, '2023-12-15 10:00:00');
        $earlierInvitationId = (int)$this->db->lastInsertId();
        $this->insertAssignment(self::UID + 1, $assignmentStatus, '2024-02-02 10:00:00', $earlierInvitationId);

        $this->assertSame([self::DOCID], $this->fetchDocids('2024-02-06', 2, 3));
    }

    /**
     * @return array<string, array{0: string, 1: int}> (reminder date, expected IS_FIRST_REMINDER)
     */
    public static function firstAndRepeatedReminders(): array
    {
        return [
            'first reminder' => ['2024-02-03', 1],
            'second reminder' => ['2024-02-06', 0],
        ];
    }

    /**
     * @dataProvider firstAndRepeatedReminders
     */
    public function testTheQueryTellsTheFirstReminderFromTheRepeatedOnes(string $date, int $isFirstReminder): void
    {
        $this->insertPendingInvitation();

        $rows = $this->fetchRows($date, 2, 3);

        $this->assertCount(1, $rows);
        $this->assertSame($isFirstReminder, (int)$rows[0]['IS_FIRST_REMINDER']);
    }

    public function testAReviewerInvitedOnAnotherPaperDoesNotStopTheReminder(): void
    {
        $this->insertPendingInvitation();
        $this->db->insert(T_ASSIGNMENTS, [
            'RVID' => RVID,
            'ITEMID' => self::DOCID + 1,
            'ITEM' => 'paper',
            'UID' => self::UID,
            'TMP_USER' => 0,
            'ROLEID' => 'reviewer',
            'STATUS' => Episciences_User_Assignment::STATUS_PENDING,
            'WHEN' => '2024-02-02 10:00:00',
        ]);
        $this->db->insert(T_USER_INVITATIONS, [
            'AID' => (int)$this->db->lastInsertId(),
            'STATUS' => Episciences_User_Invitation::STATUS_PENDING,
            'SENDING_DATE' => '2024-02-02 10:00:00',
            'EXPIRATION_DATE' => '2024-03-02 10:00:00',
        ]);

        $this->assertSame([self::DOCID], $this->fetchDocids('2024-02-06', 2, 3));
    }
}
