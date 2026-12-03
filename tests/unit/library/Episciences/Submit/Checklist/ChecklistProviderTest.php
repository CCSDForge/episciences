<?php

declare(strict_types=1);

namespace unit\library\Episciences\Submit\Checklist;

use Episciences\Submit\Checklist\ChecklistItem;
use Episciences\Submit\Checklist\ChecklistProvider;
use Episciences\Submit\Checklist\ChecklistRepository;
use Episciences\Submit\Checklist\DefaultChecklist;
use Episciences\Submit\Checklist\JournalChecklist;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Pdo_Sqlite;
use Zend_Translate;

require_once __DIR__ . '/ChecklistTestDatabase.php';

/**
 * Journal list, else default list (RVID 0), else code fallback; read through a real repository
 * on in-memory SQLite.
 *
 * @covers \Episciences\Submit\Checklist\ChecklistProvider
 */
final class ChecklistProviderTest extends TestCase
{
    private const RVID = 3;

    private ?Zend_Db_Adapter_Pdo_Sqlite $db = null;
    private ?ChecklistRepository $repository = null;
    private ?ChecklistProvider $provider = null;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is required');
        }

        $this->db = ChecklistTestDatabase::create();
        $counter = 0;
        $this->repository = new ChecklistRepository(
            $this->db,
            static function () use (&$counter): string {
                return sprintf('c_%06x', ++$counter);
            }
        );
        $translator = new Zend_Translate(['adapter' => Zend_Translate::AN_ARRAY, 'content' => ['' => ''], 'locale' => 'en']);
        $this->provider = new ChecklistProvider($this->repository, new DefaultChecklist($translator));
    }

    public function testNothingStoredGivesTheCodeFallback(): void
    {
        self::assertSame([], $this->provider->items(self::RVID));
        self::assertFalse($this->provider->isCustomised(self::RVID));
    }

    public function testDefaultListIsUsedWhenTheJournalHasNone(): void
    {
        $default = $this->saveDefault('Default');

        self::assertEquals($default->items, $this->provider->items(self::RVID));
        self::assertFalse($this->provider->isCustomised(self::RVID));
    }

    public function testJournalListWinsOverTheDefaultList(): void
    {
        $this->saveDefault('Default');
        $journal = $this->repository->save(self::RVID, new JournalChecklist([
            self::item('First'),
            self::item('Second'),
        ]));

        self::assertEquals($journal->items, $this->provider->items(self::RVID));
        self::assertTrue($this->provider->isCustomised(self::RVID));
    }

    public function testEmptyJournalListFallsBackToTheDefaultList(): void
    {
        $default = $this->saveDefault('Default');
        $this->repository->save(self::RVID, new JournalChecklist([]));

        self::assertEquals($default->items, $this->provider->items(self::RVID));
        self::assertFalse($this->provider->isCustomised(self::RVID));
    }

    public function testInvalidJournalRowFallsBackToTheDefaultList(): void
    {
        $default = $this->saveDefault('Default');
        $this->db->insert(T_REVIEW_SETTINGS, ['RVID' => self::RVID, 'SETTING' => ChecklistRepository::SETTING, 'VALUE' => '{not json']);

        self::assertEquals($default->items, $this->provider->items(self::RVID));
    }

    public function testJournalListWithOnlyInvalidKeysFallsBackToTheDefaultList(): void
    {
        $default = $this->saveDefault('Default');
        $this->storeJournalJson('{"version":1,"items":[{"key":"bad","labels":{"en":"Bad","fr":"Bad FR"}},{"labels":{"en":"No key","fr":"No key FR"}}]}');

        self::assertEquals($default->items, $this->provider->items(self::RVID));
        self::assertFalse($this->provider->isCustomised(self::RVID));
    }

    public function testItemsWithInvalidKeysAreSkipped(): void
    {
        $this->saveDefault('Default');
        $this->storeJournalJson('{"version":1,"items":[{"key":"bad","labels":{"en":"Bad","fr":"Bad FR"}},{"key":"c_00abcd","labels":{"en":"Good","fr":"Good FR"}}]}');

        self::assertSame(['c_00abcd'], self::keys($this->provider->items(self::RVID)));
        self::assertTrue($this->provider->isCustomised(self::RVID));
    }

    public function testOtherJournalListIsIgnored(): void
    {
        $this->repository->save(self::RVID + 1, new JournalChecklist([self::item('Other journal')]));

        self::assertSame([], $this->provider->items(self::RVID));
        self::assertFalse($this->provider->isCustomised(self::RVID));
    }

    public function testPortalIsNeverCustomised(): void
    {
        $this->saveDefault('Default');

        self::assertFalse($this->provider->isCustomised(ChecklistProvider::DEFAULT_RVID));
    }

    public function testDefaultItemsComeFromTheStoredDefaultListWithTheirKeys(): void
    {
        $default = $this->saveDefault('Default');

        self::assertEquals($default->items, $this->provider->defaultItems());
        self::assertSame(['c_000001'], self::keys($this->provider->defaultItems()));
    }

    public function testDefaultItemsFallBackToTheCodeTextsWithoutKey(): void
    {
        $items = $this->provider->defaultItems();

        self::assertSame(
            array_values(DefaultChecklist::ELEMENTS),
            array_map(static fn (ChecklistItem $item): string => $item->getLabel('fr'), $items)
        );
        self::assertSame([null, null], self::keys($items));
    }

    public function testCreateBuildsAProviderWithoutQueryingTheDatabase(): void
    {
        self::assertInstanceOf(ChecklistProvider::class, ChecklistProvider::create());
    }

    private function storeJournalJson(string $json): void
    {
        $this->db->insert(T_REVIEW_SETTINGS, ['RVID' => self::RVID, 'SETTING' => ChecklistRepository::SETTING, 'VALUE' => $json]);
    }

    private function saveDefault(string $label): JournalChecklist
    {
        return $this->repository->save(ChecklistProvider::DEFAULT_RVID, new JournalChecklist([self::item($label)]));
    }

    /**
     * @param list<ChecklistItem> $items
     * @return list<?string>
     */
    private static function keys(array $items): array
    {
        return array_map(static fn (ChecklistItem $item): ?string => $item->key, $items);
    }

    private static function item(string $label): ChecklistItem
    {
        return new ChecklistItem(null, ['en' => $label, 'fr' => $label . ' FR']);
    }
}
