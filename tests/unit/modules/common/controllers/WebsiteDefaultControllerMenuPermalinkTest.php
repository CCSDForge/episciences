<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Ccsd_View_Helper_DisplayFlashMessages;
use Episciences_Acl;
use Episciences_Website_Navigation;
use Episciences_Website_Navigation_Page_Custom;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use unit\modules\ControllerTestCase;
use WebsiteDefaultController;
use Zend_Controller_Action_Helper_FlashMessenger;
use Zend_Form;
use Zend_Registry;
use Zend_Session_Namespace;

/**
 * Permalink of a custom page changed from the menu of the site.
 *
 * The files of the page are in a folder under build/, a few levels deep. The form of the page is
 * refused in every test, so that the menu is never saved.
 */
final class WebsiteDefaultControllerMenuPermalinkTest extends ControllerTestCase
{
    private const string OLD = 'old-page';

    private const string USED = "Le permalien '%s' est déjà utilisé par une autre page. Veuillez choisir un autre permalien.";

    private const string FORMAT = "Le permalien '%s' n'est pas valide : utilisez des lettres minuscules sans accent, des chiffres et des tirets (100 caractères au plus).";

    private string $root = '';

    private string $pageDirectory = '';

    private ?Episciences_Website_Navigation_Page_Custom $page = null;

    /** @var array<string, mixed>|null */
    private ?array $savedOptions = null;

    protected function setUp(): void
    {
        self::loadController('common', 'WebsiteDefaultController');
        $this->logInAs([Episciences_Acl::ROLE_WEBMASTER]);
        Zend_Registry::set('languages', ['en', 'fr']);

        $build = dirname(__DIR__, 5) . '/build';
        $this->root = $build . '/phpunit-menu-permalink-' . bin2hex(random_bytes(6));
        $this->pageDirectory = $this->root . '/a/b/c/d/pages/';
        self::assertTrue(mkdir($this->pageDirectory, 0777, true), 'temporary folder created');
        self::assertStringStartsWith(realpath($build) . '/', (string)realpath($this->pageDirectory));
        file_put_contents($this->pageDirectory . self::OLD . '.en.html', '<p>en</p>');
        file_put_contents($this->pageDirectory . self::OLD . '.fr.html', '<p>fr</p>');

        $this->page = $this->customPage(self::OLD);

        $navigation = $this->createMock(Episciences_Website_Navigation::class);
        $navigation->method('getPage')->willReturnCallback(fn(): ?Episciences_Website_Navigation_Page_Custom => $this->page);
        $navigation->method('setPage')->willReturnCallback(function (mixed $pageId, array $options): void {
            $this->savedOptions = $options;
            $this->page?->setOptions(array_merge($options, ['languages' => ['en', 'fr']]));
        });
        $navigation->expects(self::never())->method('save');
        $navigation->expects(self::never())->method('createNavigation');
        $navigation->method('getPages')->willReturn([]);
        $navigation->method('getOrder')->willReturn([]);
        $navigation->method('getPageTypes')->willReturn([]);
        $session = new Zend_Session_Namespace(SESSION_NAMESPACE);
        $session->website = $navigation;
    }

    protected function tearDown(): void
    {
        if ($this->root === '' || !is_dir($this->root)) {
            return;
        }
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    /**
     * Custom page of the menu, whose permalink was saved as $permalien and whose form answers $isFormValid
     */
    private function customPage(string $permalien, bool $isFormValid = false): Episciences_Website_Navigation_Page_Custom
    {
        $form = $this->createMock(Zend_Form::class);
        $form->method('isValid')->willReturn($isFormValid);

        return new class ($this->pageDirectory, $form, $permalien) extends Episciences_Website_Navigation_Page_Custom {
            public function __construct(private readonly string $directory, private readonly Zend_Form $refusedForm, string $permalien)
            {
                parent::__construct(['languages' => ['en', 'fr'], 'permalien' => $permalien]);
            }

            #[\Override]
            protected function getPageDirectory(): string
            {
                return $this->directory;
            }

            /**
             * @param mixed $pageidx
             */
            #[\Override]
            public function getForm($pageidx): Zend_Form
            {
                return $this->refusedForm;
            }
        };
    }

    /**
     * Row of the `pages` table of the journal for $pageCode
     */
    private function givenStoredPage(string $pageCode): void
    {
        $this->db->respondTo('/page_code = \'' . preg_quote($pageCode, '/') . '\'/', [[
            'id' => 7,
            'code' => RVCODE,
            'uid' => self::UID,
            'date_creation' => '2026-01-01 00:00:00',
            'date_updated' => '2026-01-01 00:00:00',
            'title' => '{"en":"Stored page"}',
            'content' => '{"en":"Text"}',
            'page_code' => $pageCode,
            'visibility' => 'public',
        ]]);
    }

    /**
     * @return list<string> files under the temporary folder, relative to it
     */
    private function files(): array
    {
        $files = [];
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            $files[] = substr($entry->getPathname(), strlen($this->root));
        }
        sort($files);

        return $files;
    }

    /**
     * @return list<string>
     */
    private function errorMessages(): array
    {
        $flash = new Zend_Controller_Action_Helper_FlashMessenger();

        return array_values($flash->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->getCurrentMessages());
    }

    private function postPermalink(mixed $permalien): void
    {
        $this->dispatch(
            WebsiteDefaultController::class,
            'menu',
            $this->postRequest(['pages_1' => ['labels' => ['en' => 'My page'], 'permalien' => $permalien]], true)
        );
    }

    /**
     * @return iterable<string, array{string, string}> permalink, as shown in the message
     */
    public static function permalinksOutOfFormatProvider(): iterable
    {
        yield 'parent folder' => ['../moved', '../moved'];
        yield 'sub folder' => ['sub/moved', 'sub/moved'];
        yield 'capital letter' => ['Moved', 'Moved'];
        yield 'dot' => ['moved.page', 'moved.page'];
        yield 'underscore' => ['moved_page', 'moved_page'];
        yield 'leading dash' => ['-moved', '-moved'];
        yield 'over 100 characters' => [str_repeat('a', 101), str_repeat('a', 101)];
        yield 'markup' => ['<b>moved</b>', '&lt;b&gt;moved&lt;/b&gt;'];
    }

    #[DataProvider('permalinksOutOfFormatProvider')]
    public function testNewPermalinkMustBeLowercaseLettersDigitsAndDashes(string $permalien, string $shown): void
    {
        $this->postPermalink($permalien);

        self::assertSame([sprintf(self::FORMAT, $shown)], $this->errorMessages());
        self::assertIsArray($this->savedOptions);
        self::assertArrayNotHasKey('permalien', $this->savedOptions);
        self::assertSame(['en' => 'My page'], $this->savedOptions['labels']);
        self::assertSame(self::OLD, $this->page?->getPermalien());
        self::assertSame(['/a/b/c/d/pages/old-page.en.html', '/a/b/c/d/pages/old-page.fr.html'], $this->files());
    }

    public function testPermalinkMustBeText(): void
    {
        $this->postPermalink(['new-page']);

        self::assertSame([sprintf(self::FORMAT, '')], $this->errorMessages());
        self::assertIsArray($this->savedOptions);
        self::assertArrayNotHasKey('permalien', $this->savedOptions);
        self::assertSame(['/a/b/c/d/pages/old-page.en.html', '/a/b/c/d/pages/old-page.fr.html'], $this->files());
    }

    public function testUnchangedPermalinkIsKept(): void
    {
        $this->givenStoredPage(self::OLD);

        $this->postPermalink(self::OLD);

        self::assertSame(['Error while saving, please try again, it might be a temporary problem'], $this->errorMessages());
        self::assertSame(self::OLD, $this->savedOptions['permalien'] ?? null);
        self::assertSame(['/a/b/c/d/pages/old-page.en.html', '/a/b/c/d/pages/old-page.fr.html'], $this->files());
    }

    public function testRefusedMenuKeepsTheFilesOfANewPermalink(): void
    {
        $this->postPermalink('new-page-2');

        self::assertSame(['Error while saving, please try again, it might be a temporary problem'], $this->errorMessages());
        self::assertSame(self::OLD, $this->page?->getPermalien());
        self::assertSame(['/a/b/c/d/pages/old-page.en.html', '/a/b/c/d/pages/old-page.fr.html'], $this->files());
    }

    public function testFilesFollowTheNewPermalinkOfASavedMenu(): void
    {
        $this->page = $this->customPage(self::OLD, true);
        $navigation = $this->createMock(Episciences_Website_Navigation::class);
        $navigation->method('getPage')->willReturnCallback(fn(): ?Episciences_Website_Navigation_Page_Custom => $this->page);
        $navigation->method('setPage')->willReturnCallback(function (mixed $pageId, array $options): void {
            $this->page?->setOptions(array_merge($options, ['languages' => ['en', 'fr']]));
        });
        $navigation->expects(self::once())->method('save');
        $session = new Zend_Session_Namespace(SESSION_NAMESPACE);
        $session->website = $navigation;

        $this->postPermalink('new-page-2');

        self::assertSame([], $this->errorMessages());
        self::assertSame('new-page-2', $this->page->getPermalien());
        self::assertSame(['/a/b/c/d/pages/new-page-2.en.html', '/a/b/c/d/pages/new-page-2.fr.html'], $this->files());
    }

    public function testUnchangedPermalinkSavedInAnotherFormatIsKept(): void
    {
        $this->page = $this->customPage('Former_Page');

        $this->postPermalink('Former_Page');

        self::assertSame(['Error while saving, please try again, it might be a temporary problem'], $this->errorMessages());
        self::assertSame('Former_Page', $this->savedOptions['permalien'] ?? null);
    }

    public function testNewPermalinkMustNotBeUsedByAnotherPage(): void
    {
        $this->givenStoredPage('other-page');

        $this->postPermalink('other-page');

        self::assertSame([sprintf(self::USED, 'other-page')], $this->errorMessages());
        self::assertIsArray($this->savedOptions);
        self::assertArrayNotHasKey('permalien', $this->savedOptions);
        self::assertSame(['/a/b/c/d/pages/old-page.en.html', '/a/b/c/d/pages/old-page.fr.html'], $this->files());
    }
}
