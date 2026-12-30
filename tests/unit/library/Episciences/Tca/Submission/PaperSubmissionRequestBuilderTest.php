<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Submission;

use DateTimeImmutable;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionState;
use Episciences\Tca\Request\JournalOwner;
use Episciences\Tca\Submission\ChiefEditorDirectory;
use Episciences\Tca\Submission\PaperSubmissionRequestBuilder;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Review;
use Episciences_Volume;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Pdo_Sqlite;

/**
 * What the worker sends to Turnitin when it creates a submission: title, ids, journal, volume, chief editors, date.
 *
 * @covers \Episciences\Tca\Submission\PaperSubmissionRequestBuilder
 */
final class PaperSubmissionRequestBuilderTest extends TestCase
{
    private const int DOCID = 5678;
    private const int PAPERID = 1234;
    private const int RVID = 3;
    private const int VID = 9;

    /** @var list<array{string, int, int}> readers called: name, id, rvid */
    private array $calls = [];

    public function testBuildsTheRequestFromThePaperJournalVolumeAndChiefEditors(): void
    {
        $request = $this->builder($this->paper(self::VID))->build($this->check(ownerUid: 42, submitterUid: 7));

        self::assertNotNull($request);
        self::assertSame(42, $request->ownerUid);
        self::assertSame(7, $request->submitterUid);
        self::assertSame('Deep Residual Learning for Image Recognition', $request->title);
        self::assertSame(self::PAPERID, $request->paperId);
        self::assertSame(self::DOCID, $request->docId);
        self::assertSame('jtcam', $request->journalCode);
        self::assertSame('Journal of Theoretical, Computational and Applied Mechanics', $request->journalName);
        self::assertEquals([new JournalOwner(11, 'Ada', 'Lovelace', 'ada@example.org')], $request->chiefEditors);
        self::assertEquals(new DateTimeImmutable('2026-12-01 10:20:30'), $request->originalSubmittedTime);
        self::assertSame(self::VID, $request->volumeId);
        self::assertSame('Volume 4', $request->volumeName);
        // The volume and the chief editors are read in the journal of the check, never the current one of a request
        self::assertContains(['volume', self::VID, self::RVID], $this->calls);
    }

    public function testAPaperOutsideAnyVolumeHasNoVolume(): void
    {
        $request = $this->builder($this->paper(0))->build($this->check());

        self::assertNotNull($request);
        self::assertNull($request->volumeId);
        self::assertNull($request->volumeName);
        self::assertNotContains('volume', array_column($this->calls, 0), 'no volume read for a paper outside any volume');
    }

    public function testAnUnknownVolumeIsLeftOut(): void
    {
        $request = $this->builder($this->paper(self::VID), volume: false)->build($this->check());

        self::assertNotNull($request);
        self::assertNull($request->volumeId);
        self::assertNull($request->volumeName);
    }

    public function testAnErasedSubmitterIsLeftOut(): void
    {
        $request = $this->builder($this->paper(0))->build($this->check(submitterUid: null));

        self::assertNotNull($request);
        self::assertNull($request->submitterUid);
    }

    public function testAnUnreadableSubmissionDateFallsBackToNow(): void
    {
        $before = new DateTimeImmutable('-1 second');
        $request = $this->builder($this->paper(0, when: 'not a date'))->build($this->check());

        self::assertNotNull($request);
        self::assertGreaterThanOrEqual($before, $request->originalSubmittedTime);
    }

    public function testNothingIsBuiltWithoutOwnerPaperOrJournal(): void
    {
        self::assertNull($this->builder($this->paper(0))->build($this->check(ownerUid: null)), 'owner erased');
        self::assertNull($this->builder(false)->build($this->check()), 'paper not found');
        self::assertNull($this->builder($this->paper(0), journal: false)->build($this->check()), 'journal not found');
    }

    private function builder(Episciences_Paper|false $paper, Episciences_Review|false|null $journal = null, Episciences_Volume|false|null $volume = null): PaperSubmissionRequestBuilder
    {
        $journal ??= new Episciences_Review(['rvid' => self::RVID, 'code' => 'jtcam', 'name' => 'Journal of Theoretical, Computational and Applied Mechanics']);
        $volume ??= (new Episciences_Volume(['vid' => self::VID, 'rvid' => self::RVID]))->setTitles(['fr' => 'Volume quatre', 'en' => 'Volume 4']);

        return new PaperSubmissionRequestBuilder(
            new ChiefEditorDirectory($this->chiefEditorsDatabase()),
            function (int $docId) use ($paper): Episciences_Paper|false {
                $this->calls[] = ['paper', $docId, 0];
                return $paper;
            },
            function (int $rvId) use ($journal): Episciences_Review|false {
                $this->calls[] = ['journal', $rvId, $rvId];
                return $journal;
            },
            function (int $vid, int $rvId) use ($volume): Episciences_Volume|false {
                $this->calls[] = ['volume', $vid, $rvId];
                return $volume;
            }
        );
    }

    private function paper(int $vid, string $when = '2026-12-01 10:20:30'): Episciences_Paper
    {
        $record = '<record xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/">'
            . '<metadata><oai_dc:dc><dc:title xml:lang="en">Deep Residual Learning for Image Recognition</dc:title>'
            . '<dc:creator>He, Kaiming</dc:creator><dc:language>en</dc:language></oai_dc:dc></metadata></record>';

        return new Episciences_Paper([
            'docid' => self::DOCID, 'paperid' => self::PAPERID, 'rvid' => self::RVID, 'vid' => $vid, 'when' => $when, 'record' => $record,
        ]);
    }

    private function check(?int $ownerUid = 42, ?int $submitterUid = 7): SubmissionRecord
    {
        $epoch = new DateTimeImmutable('2026-12-01');

        return new SubmissionRecord(12, self::DOCID, self::PAPERID, self::RVID, $ownerUid, $submitterUid, null, SubmissionState::QUEUED, null, null, null, null, null, null, null, null, [], null, null, null, null, $epoch, null, $epoch, null);
    }

    private function chiefEditorsDatabase(): Zend_Db_Adapter_Pdo_Sqlite
    {
        $db = new Zend_Db_Adapter_Pdo_Sqlite(['dbname' => ':memory:']);
        $db->query(sprintf('CREATE TABLE %s (UID INTEGER PRIMARY KEY, FIRSTNAME TEXT, LASTNAME TEXT NOT NULL, EMAIL TEXT NOT NULL, IS_VALID INTEGER NOT NULL)', T_USERS));
        $db->query(sprintf('CREATE TABLE %s (UID INTEGER NOT NULL, RVID INTEGER NOT NULL, ROLEID TEXT NOT NULL)', T_USER_ROLES));
        $db->insert(T_USERS, ['UID' => 11, 'FIRSTNAME' => 'Ada', 'LASTNAME' => 'Lovelace', 'EMAIL' => 'ada@example.org', 'IS_VALID' => 1]);
        $db->insert(T_USERS, ['UID' => 12, 'FIRSTNAME' => 'Alan', 'LASTNAME' => 'Turing', 'EMAIL' => 'alan@example.org', 'IS_VALID' => 1]);
        $db->insert(T_USER_ROLES, ['UID' => 11, 'RVID' => self::RVID, 'ROLEID' => Episciences_Acl::ROLE_CHIEF_EDITOR]);
        $db->insert(T_USER_ROLES, ['UID' => 12, 'RVID' => 99, 'ROLEID' => Episciences_Acl::ROLE_CHIEF_EDITOR]);

        return $db;
    }
}
