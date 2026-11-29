<?php

declare(strict_types=1);

namespace unit\library\Episciences\Submit\Checklist;

use Episciences\Submit\Checklist\ChecklistItem;
use Episciences\Submit\Checklist\ChecklistRepository;
use Episciences\Submit\Checklist\JournalChecklist;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Zend_Db_Adapter_Pdo_Sqlite;

require_once __DIR__ . '/ChecklistTestDatabase.php';

/**
 * Submission checklist storage, run against an in-memory SQLite copy of REVIEW_SETTING.
 *
 * @covers \Episciences\Submit\Checklist\ChecklistRepository
 */
final class ChecklistRepositoryTest extends TestCase
{
    private const RVID = 3;
    private const OTHER_RVID = 4;

    private ?Zend_Db_Adapter_Pdo_Sqlite $db = null;
    private ?ChecklistRepository $repository = null;

    /** @var list<string> keys returned by the test key generator, in order */
    private array $generatedKeys = [];

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is required');
        }

        $this->db = ChecklistTestDatabase::create();

        $counter = 0;
        $this->repository = new ChecklistRepository(
            $this->db,
            function () use (&$counter): string {
                return $this->generatedKeys[$counter++] ?? sprintf('c_%06x', $counter);
            }
        );
    }

    public function testFindReturnsNullWhenNothingIsStored(): void
    {
        self::assertNull($this->repository->find(self::RVID));
    }

    public function testSaveAssignsKeysToNewItemsAndFindReadsThemBack(): void
    {
        $saved = $this->repository->save(self::RVID, new JournalChecklist([
            self::item(null, 'First'),
            self::item(null, 'Second'),
        ]));

        self::assertSame(['c_000001', 'c_000002'], $saved->keys());
        self::assertEquals($saved, $this->repository->find(self::RVID));
    }

    public function testSaveKeepsExistingKeysAndOrder(): void
    {
        $saved = $this->repository->save(self::RVID, new JournalChecklist([
            self::item('c_abcdef', 'Existing'),
            self::item(null, 'New'),
        ]));

        self::assertSame(['c_abcdef', 'c_000001'], $saved->keys());
        self::assertSame(['Existing', 'New'], self::englishLabels($this->repository->find(self::RVID)));
    }

    public function testGeneratedKeyAlreadyUsedIsSkipped(): void
    {
        $this->generatedKeys = ['c_abcdef', 'c_abcdef', 'c_123456'];

        $saved = $this->repository->save(self::RVID, new JournalChecklist([
            self::item('c_abcdef', 'Existing'),
            self::item(null, 'New'),
        ]));

        self::assertSame(['c_abcdef', 'c_123456'], $saved->keys());
    }

    public function testGeneratorThatNeverGivesAFreeKeyFails(): void
    {
        $repository = new ChecklistRepository($this->db, static fn (): string => 'c_abcdef');

        $this->expectException(RuntimeException::class);
        $repository->save(self::RVID, new JournalChecklist([
            self::item('c_abcdef', 'Existing'),
            self::item(null, 'New'),
        ]));
    }

    public function testSecondSaveReplacesTheContentInTheSameRow(): void
    {
        $this->repository->save(self::RVID, new JournalChecklist([self::item(null, 'Old')]));
        $this->repository->save(self::RVID, new JournalChecklist([self::item('c_000001', 'New')]));

        $found = $this->repository->find(self::RVID);
        self::assertSame(1, $this->countRows(self::RVID));
        self::assertSame(['New'], self::englishLabels($found));
    }

    public function testSavingTheSameContentTwiceKeepsOneRow(): void
    {
        $checklist = new JournalChecklist([self::item('c_000001', 'Same')]);

        $this->repository->save(self::RVID, $checklist);
        $this->repository->save(self::RVID, $checklist);

        self::assertSame(1, $this->countRows(self::RVID));
        self::assertEquals($checklist, $this->repository->find(self::RVID));
    }

    public function testOtherSettingsAndOtherJournalsAreUntouched(): void
    {
        $this->db->insert(T_REVIEW_SETTINGS, ['RVID' => self::RVID, 'SETTING' => 'otherSetting', 'VALUE' => 'kept']);
        $this->repository->save(self::OTHER_RVID, new JournalChecklist([self::item(null, 'Other journal')]));

        $this->repository->save(self::RVID, new JournalChecklist([self::item(null, 'Mine')]));

        self::assertSame('kept', $this->db->fetchOne(
            sprintf('SELECT VALUE FROM %s WHERE RVID = ? AND SETTING = ?', T_REVIEW_SETTINGS),
            [self::RVID, 'otherSetting']
        ));
        self::assertSame(['Other journal'], self::englishLabels($this->repository->find(self::OTHER_RVID)));
        self::assertSame(['Mine'], self::englishLabels($this->repository->find(self::RVID)));
    }

    public function testCorruptedValueIsReadAsNothingStored(): void
    {
        $this->db->insert(T_REVIEW_SETTINGS, [
            'RVID' => self::RVID,
            'SETTING' => ChecklistRepository::SETTING,
            'VALUE' => '{not json',
        ]);

        self::assertNull($this->repository->find(self::RVID));
    }

    public function testDeleteRemovesOnlyTheChecklistOfTheJournal(): void
    {
        $this->db->insert(T_REVIEW_SETTINGS, ['RVID' => self::RVID, 'SETTING' => 'otherSetting', 'VALUE' => 'kept']);
        $this->repository->save(0, new JournalChecklist([self::item(null, 'Default')]));
        $this->repository->save(self::OTHER_RVID, new JournalChecklist([self::item(null, 'Other journal')]));
        $this->repository->save(self::RVID, new JournalChecklist([self::item(null, 'Mine')]));

        $this->repository->delete(self::RVID);

        self::assertNull($this->repository->find(self::RVID));
        self::assertSame(['Default'], self::englishLabels($this->repository->find(0)));
        self::assertSame(['Other journal'], self::englishLabels($this->repository->find(self::OTHER_RVID)));
        self::assertSame('kept', $this->db->fetchOne(
            sprintf('SELECT VALUE FROM %s WHERE RVID = ? AND SETTING = ?', T_REVIEW_SETTINGS),
            [self::RVID, 'otherSetting']
        ));
    }

    public function testDeleteWithoutRowDoesNothing(): void
    {
        $this->repository->delete(self::RVID);

        self::assertNull($this->repository->find(self::RVID));
    }

    private static function item(?string $key, string $label): ChecklistItem
    {
        return new ChecklistItem($key, ['en' => $label, 'fr' => $label . ' FR']);
    }

    /**
     * @return list<string>
     */
    private static function englishLabels(?JournalChecklist $checklist): array
    {
        self::assertNotNull($checklist);

        return array_map(static fn (ChecklistItem $item): string => $item->getLabel('en'), $checklist->items);
    }

    private function countRows(int $rvid): int
    {
        return (int) $this->db->fetchOne(
            sprintf('SELECT COUNT(*) FROM %s WHERE RVID = ? AND SETTING = ?', T_REVIEW_SETTINGS),
            [$rvid, ChecklistRepository::SETTING]
        );
    }
}
