<?php

use PHPUnit\Framework\TestCase;

/**
 * Site scoping of Ccsd_News write operations.
 *
 * @covers Ccsd_News
 */
class Ccsd_NewsTest extends TestCase
{
    private const SID = 7;

    private function buildNews(Zend_Db_Adapter_Abstract $db): Ccsd_News
    {
        $news = (new ReflectionClass(Ccsd_News::class))->newInstanceWithoutConstructor();
        foreach (['_db' => $db, '_sid' => self::SID] as $property => $value) {
            $reflection = new ReflectionProperty(Ccsd_News::class, $property);
            $reflection->setAccessible(true);
            $reflection->setValue($news, $value);
        }

        return $news;
    }

    /**
     * Concrete adapter so that select() and identifier quoting stay real;
     * only the methods reaching the database (connection included) are stubbed.
     */
    private function buildAdapter(): Zend_Db_Adapter_Pdo_Mysql
    {
        return $this->getMockBuilder(Zend_Db_Adapter_Pdo_Mysql::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['_connect', 'fetchOne', 'fetchRow', 'delete', 'update', 'insert'])
            ->getMock();
    }

    public function testBelongsToSiteRejectsNonPositiveId(): void
    {
        $db = $this->buildAdapter();
        $db->expects(self::never())->method('fetchOne');

        self::assertFalse($this->buildNews($db)->belongsToSite(0));
    }

    public function testBelongsToSiteQueriesCurrentSite(): void
    {
        $db = $this->buildAdapter();
        $db->expects(self::once())->method('fetchOne')
            ->with(self::callback(static fn(Zend_Db_Select $select): bool => $select->getPart(Zend_Db_Select::WHERE) === [
                '(NEWSID = 12)',
                'AND (SID = ' . self::SID . ')',
            ]))
            ->willReturn('12');

        self::assertTrue($this->buildNews($db)->belongsToSite(12));
    }

    public function testBelongsToSiteIsFalseForForeignNews(): void
    {
        $db = $this->buildAdapter();
        $db->method('fetchOne')->willReturn(false);

        self::assertFalse($this->buildNews($db)->belongsToSite(12));
    }

    public function testDeleteIsScopedToCurrentSite(): void
    {
        $db = $this->buildAdapter();
        $db->expects(self::once())->method('delete')
            ->with('NEWS', [
                'NEWSID = ?' => 12,
                'SID = ?' => self::SID,
            ])
            ->willReturn(0);

        self::assertFalse($this->buildNews($db)->delete(12));
    }

    public function testDeleteRejectsNonPositiveId(): void
    {
        $db = $this->buildAdapter();
        $db->expects(self::never())->method('delete');

        self::assertFalse($this->buildNews($db)->delete(0));
    }

    public function testSaveRejectsForeignNews(): void
    {
        $db = $this->buildAdapter();
        $db->method('fetchOne')->willReturn(false);
        $db->expects(self::never())->method('update');
        $db->expects(self::never())->method('insert');

        $this->expectException(InvalidArgumentException::class);

        $this->buildNews($db)->save(['newsid' => 12, 'online' => 1, 'title' => ['fr' => 't'], 'uid' => 1]);
    }

    private function buildNewsWithTexts(Zend_Db_Adapter_Abstract $db, string $path): Ccsd_News
    {
        $texts = ['title_12' => 'Old title', 'content_12' => 'Old content', 'title_120' => 'Other news'];
        foreach (['en', 'fr', 'es'] as $lang) {
            self::assertTrue(mkdir($path . $lang, 0777, true));
        }
        Episciences_Tools::writeTranslations(['en' => $texts, 'fr' => $texts, 'es' => $texts], $path, 'news.php');

        $news = $this->buildNews($db);
        // Spanish is no longer a language of the journal
        foreach (['_dirLangFiles' => $path, '_languages' => ['en', 'fr']] as $property => $value) {
            (new ReflectionProperty(Ccsd_News::class, $property))->setValue($news, $value);
        }

        return $news;
    }

    /**
     * @param callable(string): void $test receives a temporary folder, removed afterwards
     */
    private function withLanguageFolder(callable $test): void
    {
        // build/ of the project: ignored by git, and writable by the test user (see make test-php)
        $path = dirname(__DIR__, 4) . '/build/phpunit-news-' . bin2hex(random_bytes(6)) . '/';

        try {
            $test($path);
        } finally {
            foreach (glob($path . '*/*') ?: [] as $file) {
                unlink($file);
            }
            foreach (glob($path . '*') ?: [] as $folder) {
                rmdir($folder);
            }
            if (is_dir($path)) {
                rmdir($path);
            }
        }
    }

    public function testSaveKeepsTheTextsOfTheInactiveLanguages(): void
    {
        $db = $this->buildAdapter();
        $db->method('fetchOne')->willReturn('12');
        $db->method('fetchRow')->willReturn(['id' => 1, 'legacy_id' => 12, 'code' => 'test', 'uid' => 1]);
        $db->method('update')->willReturn(0);
        $previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        Zend_Db_Table_Abstract::setDefaultAdapter($db);

        try {
            $this->withLanguageFolder(function (string $path) use ($db): void {
                $this->buildNewsWithTexts($db, $path)->save([
                    'newsid' => 12, 'online' => 1, 'uid' => 1, 'title' => ['en' => 'New title'], 'content' => [],
                ]);

                self::assertEquals([
                    'en' => ['title_12' => 'New title', 'title_120' => 'Other news'],
                    'fr' => ['title_120' => 'Other news'],
                    'es' => ['title_12' => 'Old title', 'content_12' => 'Old content', 'title_120' => 'Other news'],
                ], Episciences_Tools::getTranslations($path, 'news.php'));
            });
        } finally {
            Zend_Db_Table_Abstract::setDefaultAdapter($previousAdapter);
        }
    }

    public function testDeleteRemovesTheTextsInEveryLanguage(): void
    {
        $db = $this->buildAdapter();
        $db->method('delete')->willReturn(1);

        $this->withLanguageFolder(function (string $path) use ($db): void {
            self::assertTrue($this->buildNewsWithTexts($db, $path)->delete(12));

            $others = ['title_120' => 'Other news'];
            self::assertEquals(
                ['en' => $others, 'fr' => $others, 'es' => $others],
                Episciences_Tools::getTranslations($path, 'news.php')
            );
        });
    }
}
