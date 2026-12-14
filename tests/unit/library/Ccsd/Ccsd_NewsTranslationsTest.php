<?php

declare(strict_types=1);

namespace unit\library\Ccsd;

use Ccsd_News;
use Episciences\Security\AccessLog;
use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionProperty;
use SplFileInfo;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use Zend_Db_Adapter_Pdo_Mysql;

require_once dirname(__DIR__, 1) . '/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Translation handling and site scoping of Ccsd_News::save().
 */
final class Ccsd_NewsTranslationsTest extends TestCase
{
    use SecurityLogCaptureTrait;

    private const int SITE_ID = 7;

    private string $root = '';

    private string $langDir = '';

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 4) . '/build/phpunit-news-translations-' . bin2hex(random_bytes(6));
        $this->langDir = $this->root . '/languages/';
        self::assertTrue(mkdir($this->langDir, 0777, true), 'temporary folder created');
        unset($GLOBALS['ccsd_news_probe']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['ccsd_news_probe']);

        if ($this->root === '' || !is_dir($this->root)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            /** @var SplFileInfo $entry */
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->root);
    }

    /**
     * @return MockObject&Zend_Db_Adapter_Pdo_Mysql
     */
    private function buildAdapter(): Zend_Db_Adapter_Pdo_Mysql
    {
        return $this->getMockBuilder(Zend_Db_Adapter_Pdo_Mysql::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['_connect', 'fetchOne', 'delete', 'update', 'insert', 'lastInsertId'])
            ->getMock();
    }

    private function buildNews(Zend_Db_Adapter_Pdo_Mysql $db): Ccsd_News
    {
        $stub = new class extends Ccsd_News {
            public function __construct()
            {
            }

            /**
             * @param array<string, mixed> $bind
             * @param mixed $news
             */
            #[\Override]
            public function insertNewJournalNews(mixed $id, array $bind, $news, string $visibility): void
            {
            }
        };

        $properties = [
            '_db' => $db,
            '_sid' => self::SITE_ID,
            '_sidField' => 'RVID',
            '_languages' => ['en', 'fr'],
            '_dirLangFiles' => $this->langDir,
        ];
        foreach ($properties as $name => $value) {
            $reflection = new ReflectionProperty(Ccsd_News::class, $name);
            $reflection->setAccessible(true);
            $reflection->setValue($stub, $value);
        }

        return $stub;
    }

    /**
     * @return list<string>
     */
    private function writtenFiles(): array
    {
        $files = [];
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            /** @var SplFileInfo $entry */
            if ($entry->isFile()) {
                $files[] = substr($entry->getPathname(), strlen($this->root) + 1);
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function disallowedLanguageProvider(): array
    {
        return [
            'parent segment' => ['../../other'],
            'other language code' => ['de'],
            'upper case' => ['EN'],
            'empty' => [''],
        ];
    }

    #[DataProvider('disallowedLanguageProvider')]
    public function testSaveRejectsTitleLanguageOutsideJournalLanguages(string $language): void
    {
        $db = $this->buildAdapter();
        $db->expects(self::never())->method('insert');
        $db->expects(self::never())->method('update');

        $news = $this->buildNews($db);

        try {
            $news->save([
                'newsid' => 0,
                'online' => 1,
                'uid' => 42,
                'title' => ['en' => 'Valid', $language => 'Invalid'],
            ]);
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->writtenFiles());
            self::assertSame([[AccessLog::UNSAFE_PATH, 'news_language_not_allowed']], $this->loggedEvents());
        }
    }

    public function testSaveRejectsContentLanguageOutsideJournalLanguages(): void
    {
        $db = $this->buildAdapter();
        $db->expects(self::never())->method('insert');
        $db->expects(self::never())->method('update');

        $news = $this->buildNews($db);

        try {
            $news->save([
                'newsid' => 0,
                'online' => 1,
                'uid' => 42,
                'title' => ['en' => 'Valid'],
                'content' => ['../../other' => 'Invalid'],
            ]);
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->writtenFiles());
            self::assertSame([[AccessLog::UNSAFE_PATH, 'news_language_not_allowed']], $this->loggedEvents());
        }
    }

    public function testSaveRejectsNonStringTranslationValue(): void
    {
        $db = $this->buildAdapter();
        $db->expects(self::never())->method('insert');

        $news = $this->buildNews($db);

        try {
            $news->save([
                'newsid' => 0,
                'online' => 1,
                'uid' => 42,
                'title' => ['fr' => ['nested']],
            ]);
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->writtenFiles());
            self::assertSame([[AccessLog::UNSAFE_PATH, 'news_language_not_allowed']], $this->loggedEvents());
        }
    }

    public function testSaveKeepsInstanceSiteIdentifierEvenWhenPayloadIncludesSiteKeys(): void
    {
        $db = $this->buildAdapter();
        $capturedBind = null;
        $db->expects(self::once())->method('insert')
            ->with(
                'NEWS',
                self::callback(static function (array $bind) use (&$capturedBind): bool {
                    $capturedBind = $bind;
                    return true;
                })
            )
            ->willReturn(1);
        $db->method('lastInsertId')->willReturn('15');

        $this->buildNews($db)->save([
            'newsid' => 0,
            'online' => 1,
            'uid' => 42,
            'rvid' => 999,
            'sid' => 999,
            'extra_col' => 'x',
            'title' => ['en' => 'Hello', 'fr' => 'Bonjour'],
        ]);

        self::assertIsArray($capturedBind);
        self::assertSame(self::SITE_ID, $capturedBind['RVID']);
        self::assertSame(1, $capturedBind['ONLINE']);
        self::assertSame(42, $capturedBind['UID']);
        self::assertArrayNotHasKey('SID', $capturedBind);
        self::assertArrayNotHasKey('EXTRA_COL', $capturedBind);
    }

    public function testSaveInsertWritesLiteralTranslationsWithSpecialCharacters(): void
    {
        $db = $this->buildAdapter();
        $db->expects(self::once())->method('insert')->willReturn(1);
        $db->method('lastInsertId')->willReturn('18');

        $rawTitle = 'Titre \\"; $GLOBALS[\'ccsd_news_probe\'] = true; //';
        $this->buildNews($db)->save([
            'newsid' => 0,
            'online' => 1,
            'uid' => 42,
            'title' => ['fr' => $rawTitle, 'en' => 'Title $var'],
            'content' => ['fr' => 'Corps \\"test\\"'],
        ]);

        self::assertSame(['languages/en/news.php', 'languages/fr/news.php'], $this->writtenFiles());

        /** @var array<string, string> $fr */
        $fr = include $this->langDir . 'fr/news.php';
        /** @var array<string, string> $en */
        $en = include $this->langDir . 'en/news.php';

        self::assertFalse(isset($GLOBALS['ccsd_news_probe']));
        self::assertSame([
            'title_18' => $rawTitle,
            'content_18' => 'Corps \\"test\\"',
        ], $fr);
        self::assertSame([
            'title_18' => 'Title $var',
        ], $en);
        self::assertSame([], $this->loggedEvents());
    }
}
