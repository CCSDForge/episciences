<?php

declare(strict_types=1);

namespace unit\modules\support;

use Episciences_Acl;
use Episciences_Paper_Logger;
use Zend_Locale;
use Zend_Registry;

/**
 * A reviewer without account, invited to review a paper and who did not answer yet: assignment 5, invitation 3.
 * For the tests extending unit\modules\ControllerTestCase.
 */
trait PendingReviewerInvitationTrait
{
    /** Record of the paper: its title and authors are in the mail sent to the reviewer */
    private const string RECORD_WITH_AUTHOR = '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
        . '<dc:title>A title</dc:title><dc:creator>Author, Ann</dc:creator></oai_dc:dc></metadata></record>';

    private function givenPendingReviewerInvitation(int $docId): void
    {
        // The mails hold formatted dates (the registry is restored after each test)
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));

        $assignment = ['RVID' => RVID, 'UID' => 77, 'TMP_USER' => 1, 'INVITATION_ID' => 3];
        $dates = ['EXPIRATION_DATE' => '2099-01-01 00:00:00'];

        // The invitations of the paper, with their assignment
        $this->db->respondTo('/AS `INVITATION_AID`/', [$assignment + $dates + [
            'ASSIGNMENT_ID' => 5,
            'DOCID' => $docId,
            'ASSIGNMENT_STATUS' => 'pending',
            'ASSIGNMENT_DATE' => '2026-01-01 00:00:00',
            'ASSIGNMENT_DEADLINE' => null,
            'INVITATION_AID' => 5,
            'INVITATION_STATUS' => 'pending',
            'SENDER_UID' => 1,
            'INVITATION_DATE' => '2026-01-01 00:00:00',
        ]]);
        $this->db->respondTo('/FROM `USER_ASSIGNMENT` WHERE \\(ID = /', [$assignment + [
            'ID' => 5,
            'ITEMID' => $docId,
            'ITEM' => 'paper',
            'ROLEID' => Episciences_Acl::ROLE_REVIEWER,
            'STATUS' => 'pending',
            'WHEN' => '2026-01-01 00:00:00',
            'DEADLINE' => null,
        ]]);
        $this->db->respondTo('/FROM `USER_INVITATION`/', [$dates + [
            'ID' => 3,
            'AID' => 5,
            'STATUS' => 'pending',
            'SENDER_UID' => 1,
            'SENDING_DATE' => '2026-01-01 00:00:00',
        ]]);
        $this->db->respondTo('/FROM `USER_TMP`/', [[
            'ID' => 77,
            'EMAIL' => 'reviewer@example.org',
            'FIRSTNAME' => 'Ada',
            'LASTNAME' => 'Lovelace',
            'LANG' => 'en',
        ]]);
    }

    /**
     * The invitation and the assignment are both cancelled, by new rows referring to one another, and logged once
     */
    private function assertPendingReviewerInvitationCancelled(int $docId): void
    {
        $invitations = $this->insertsInto(T_USER_INVITATIONS);
        self::assertCount(1, $invitations);
        [$invitationId, $invitation] = $invitations[0];
        self::assertSame('cancelled', $invitation['STATUS']);
        self::assertSame(5, (int)$invitation['AID']);

        $assignments = $this->insertsInto(T_ASSIGNMENTS);
        self::assertCount(1, $assignments);
        [$assignmentId, $assignment] = $assignments[0];
        self::assertSame('cancelled', $assignment['STATUS']);
        self::assertSame($docId, (int)$assignment['ITEMID']);
        self::assertSame(77, (int)$assignment['UID']);
        self::assertSame(1, (int)$assignment['TMP_USER']);
        self::assertSame(RVID, (int)$assignment['RVID']);

        $links = array_values(array_filter($this->db->updates(), static fn(array $update): bool => $update['table'] === T_ASSIGNMENTS));
        self::assertCount(1, $links);
        self::assertSame(['ID = ?' => $assignmentId], $links[0]['where']);
        self::assertSame($invitationId, (int)$links[0]['values']['INVITATION_ID']);

        // All or nothing: the three writes are the only ones of a committed transaction
        $journal = $this->db->journal();
        $begin = array_search('begin', $journal, true);
        self::assertIsInt($begin, 'the rows are written in a transaction');
        $commit = array_search('commit', $journal, true);
        self::assertIsInt($commit);
        $writes = preg_grep('/^(insert|update|delete):/', array_slice($journal, $begin, $commit - $begin));
        self::assertIsArray($writes);
        $linkIndex = array_search($links[0], $this->db->updates(), true);
        self::assertSame(
            ['insert:' . ($invitationId - 1), 'insert:' . ($assignmentId - 1), 'update:' . $linkIndex],
            array_values($writes)
        );

        $logs = array_values(array_filter(
            $this->insertsInto(T_LOGS),
            static fn(array $insert): bool => $insert[1]['ACTION'] === Episciences_Paper_Logger::CODE_REVIEWER_UNASSIGNMENT
        ));
        self::assertCount(1, $logs);
        $detail = json_decode((string)$logs[0][1]['DETAIL'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($detail);
        self::assertSame($invitationId, (int)$detail['invitation_id']);
    }

    /**
     * @return list<array{0: int, 1: array<string, mixed>}> id given by the recording adapter and values of each row
     */
    private function insertsInto(string $table): array
    {
        $rows = [];
        foreach ($this->db->inserts() as $index => $insert) {
            if ($insert['table'] === $table) {
                $rows[] = [$index + 1, $insert['values']];
            }
        }

        return $rows;
    }
}
