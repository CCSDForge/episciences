<?php

declare(strict_types=1);

namespace unit\library\Ccsd\Website;

use Ccsd_Website_Navigation;
use Episciences\Security\AccessLog;
use Episciences_Website_Navigation;
use Episciences_Website_Navigation_Page_Custom;
use Episciences_Website_Navigation_Page_File;
use Episciences_Website_Navigation_Page_Folder;
use Episciences_Website_Navigation_Page_Link;
use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;

require_once dirname(__DIR__, 2) . '/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Only page types declared by the navigation class (plus folders) can be instantiated.
 */
final class Ccsd_Website_NavigationPageTypeTest extends TestCase
{
    use SecurityLogCaptureTrait;

    private string $probeRoot = '';

    private string $probeRelativeType = '';

    protected function setUp(): void
    {
        unset($GLOBALS['ccsd_nav_probe_loaded']);
        $dirName = 'phpunit-nav-probe-' . bin2hex(random_bytes(6));
        $this->probeRoot = dirname(__DIR__, 5) . '/build/' . $dirName;
        self::assertTrue(mkdir($this->probeRoot, 0777, true));
        file_put_contents($this->probeRoot . '/Probe.php', "<?php\n\$GLOBALS['ccsd_nav_probe_loaded'] = true;\n");
        $this->probeRelativeType = '../../../../../build/' . $dirName . '/Probe';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['ccsd_nav_probe_loaded']);

        if ($this->probeRoot === '' || !is_dir($this->probeRoot)) {
            return;
        }
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->probeRoot, FilesystemIterator::SKIP_DOTS),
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
        rmdir($this->probeRoot);
    }

    private function buildNavigation(): Episciences_Website_Navigation
    {
        return new Episciences_Website_Navigation(['languages' => ['en', 'fr'], 'sid' => 7]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function disallowedPageTypeProvider(): iterable
    {
        yield 'unknown type' => ['unknown'];
        yield 'parent class segment' => ['../Navigation'];
        yield 'relative subfolder' => ['sub/page'];
        yield 'underscore path segment' => ['custom_../x'];
        yield 'empty string' => [''];
        yield 'array' => [['custom']];
    }

    #[DataProvider('disallowedPageTypeProvider')]
    public function testGetPageClassRejectsUnknownOrPathPageType(mixed $type): void
    {
        $navigation = $this->buildNavigation();

        try {
            $navigation->getPageClass($type);
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException) {
            self::assertFalse(isset($GLOBALS['ccsd_nav_probe_loaded']));
            self::assertSame([[AccessLog::UNSAFE_PATH, 'navigation_page_type']], $this->loggedEvents());
        }
    }

    public function testGetPageClassRejectsRelativeFilePathBeforeLoading(): void
    {
        $navigation = $this->buildNavigation();

        try {
            $navigation->getPageClass($this->probeRelativeType);
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException) {
            self::assertFalse(isset($GLOBALS['ccsd_nav_probe_loaded']));
            self::assertSame([[AccessLog::UNSAFE_PATH, 'navigation_page_type']], $this->loggedEvents());
        }
    }

    #[DataProvider('disallowedPageTypeProvider')]
    public function testAddPageRejectsUnknownOrPathPageType(mixed $type): void
    {
        $navigation = $this->buildNavigation();

        self::assertFalse($navigation->addPage($type));
        self::assertSame(0, $navigation->getPagesCount());
        self::assertFalse(isset($GLOBALS['ccsd_nav_probe_loaded']));
        self::assertSame([[AccessLog::UNSAFE_PATH, 'navigation_page_type']], $this->loggedEvents());
    }

    public function testAddPageRejectsRelativeFilePathBeforeLoading(): void
    {
        $navigation = $this->buildNavigation();

        self::assertFalse($navigation->addPage($this->probeRelativeType));
        self::assertSame(0, $navigation->getPagesCount());
        self::assertFalse(isset($GLOBALS['ccsd_nav_probe_loaded']));
        self::assertSame([[AccessLog::UNSAFE_PATH, 'navigation_page_type']], $this->loggedEvents());
    }

    public function testGetPageClassAndAddPageAcceptDeclaredPageTypesAndFolder(): void
    {
        $navigation = $this->buildNavigation();

        self::assertTrue(Ccsd_Website_Navigation::isAllowedPageTypeFor($navigation, 'custom'));
        self::assertTrue(Ccsd_Website_Navigation::isAllowedPageTypeFor($navigation, 'folder'));
        self::assertTrue(Ccsd_Website_Navigation::isAllowedPageTypeFor($navigation, 'link'));
        self::assertTrue(Ccsd_Website_Navigation::isAllowedPageTypeFor($navigation, 'file'));
        self::assertTrue(Ccsd_Website_Navigation::isAllowedPageTypeFor($navigation, 'EditorialWorkflow'));

        self::assertSame(Episciences_Website_Navigation_Page_Custom::class, $navigation->getPageClass('custom'));
        self::assertSame(Episciences_Website_Navigation_Page_Link::class, $navigation->getPageClass('link'));
        self::assertSame(Episciences_Website_Navigation_Page_File::class, $navigation->getPageClass('file'));
        self::assertSame(Episciences_Website_Navigation_Page_Folder::class, $navigation->getPageClass('folder'));

        self::assertSame(0, $navigation->addPage('custom'));
        self::assertSame(1, $navigation->addPage('folder'));
        self::assertSame(2, $navigation->getPagesCount());
        self::assertSame([], $this->loggedEvents());
    }

    public function testGetPageTypesDoesNotExposeFolderInSelectDropdown(): void
    {
        $navigation = $this->buildNavigation();

        self::assertContains('folder', Ccsd_Website_Navigation::allowedPageTypesFor($navigation));
        self::assertArrayNotHasKey('folder', $navigation->getPageTypes(true));
    }
}
