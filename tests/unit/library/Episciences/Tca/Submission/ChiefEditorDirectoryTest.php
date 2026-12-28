<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Submission;

use Episciences\Tca\Request\JournalOwner;
use Episciences\Tca\Submission\ChiefEditorDirectory;
use Episciences_Acl;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Pdo_Sqlite;

/**
 * @covers \Episciences\Tca\Submission\ChiefEditorDirectory
 */
final class ChiefEditorDirectoryTest extends TestCase
{
    public function testListsTheValidChiefEditorsOfTheGivenJournal(): void
    {
        $db = new Zend_Db_Adapter_Pdo_Sqlite(['dbname' => ':memory:']);
        $db->query(sprintf('CREATE TABLE %s (UID INTEGER PRIMARY KEY, FIRSTNAME TEXT, LASTNAME TEXT NOT NULL, EMAIL TEXT NOT NULL, IS_VALID INTEGER NOT NULL)', T_USERS));
        $db->query(sprintf('CREATE TABLE %s (UID INTEGER NOT NULL, RVID INTEGER NOT NULL, ROLEID TEXT NOT NULL)', T_USER_ROLES));
        $users = [
            [3, 'Ada', 'Lovelace', 'ada@example.org', 1],
            [1, null, 'Turing', 'alan@example.org', 1],
            [5, 'Grace', 'Hopper', 'grace@example.org', 0],
            [7, 'Emmy', 'Noether', 'emmy@example.org', 1],
        ];

        foreach ($users as [$uid, $first, $last, $email, $valid]) {
            $db->insert(T_USERS, ['UID' => $uid, 'FIRSTNAME' => $first, 'LASTNAME' => $last, 'EMAIL' => $email, 'IS_VALID' => $valid]);
        }

        $roles = [
            [3, 10, Episciences_Acl::ROLE_CHIEF_EDITOR],
            [1, 10, Episciences_Acl::ROLE_CHIEF_EDITOR],
            [5, 10, Episciences_Acl::ROLE_CHIEF_EDITOR], // account disabled
            [7, 10, Episciences_Acl::ROLE_EDITOR],       // editor only
            [7, 20, Episciences_Acl::ROLE_CHIEF_EDITOR], // another journal
        ];

        foreach ($roles as [$uid, $rvId, $role]) {
            $db->insert(T_USER_ROLES, ['UID' => $uid, 'RVID' => $rvId, 'ROLEID' => $role]);
        }

        self::assertEquals(
            [new JournalOwner(1, '', 'Turing', 'alan@example.org'), new JournalOwner(3, 'Ada', 'Lovelace', 'ada@example.org')],
            (new ChiefEditorDirectory($db))->forJournal(10)
        );
        self::assertSame([], (new ChiefEditorDirectory($db))->forJournal(99));
    }
}
