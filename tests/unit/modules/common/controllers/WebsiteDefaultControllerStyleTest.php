<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Ccsd_View_Helper_DisplayFlashMessages;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Website_Style;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use WebsiteDefaultController;
use Zend_Controller_Action_Helper_FlashMessenger;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';
require_once APPLICATION_PATH . '/modules/common/controllers/WebsiteDefaultController.php';

/**
 * Style form handling in WebsiteDefaultController::styleAction().
 */
final class WebsiteDefaultControllerStyleTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private string $root = '';

    private string $publicDir = '';

    private string $uploadDir = '';

    /** @var array<array-key, mixed> */
    private array $previousFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::loadController('common', 'WebsiteDefaultController');
        $this->logInAs([Episciences_Acl::ROLE_WEBMASTER]);
        Zend_Registry::set('languages', ['en', 'fr']);
        if (!Zend_Registry::isRegistered('Zend_Locale')) {
            Zend_Registry::set('Zend_Locale', new \Zend_Locale('en'));
        }

        $this->root = dirname(__DIR__, 5) . '/build/phpunit-style-ctrl-' . bin2hex(random_bytes(6));
        $this->publicDir = $this->root . '/public/';
        $this->uploadDir = $this->root . '/upload/';
        self::assertTrue(mkdir($this->uploadDir, 0777, true));

        $this->previousFiles = $_FILES;
        $_FILES = [
            'bg_img_file' => [
                'name' => '',
                'type' => '',
                'tmp_name' => '',
                'error' => UPLOAD_ERR_NO_FILE,
                'size' => 0,
            ],
        ];
        StubbedStyleWebsiteDefaultController::$stylePublicDir = $this->publicDir;
    }

    protected function tearDown(): void
    {
        $_FILES = $this->previousFiles;
        StubbedStyleWebsiteDefaultController::$stylePublicDir = null;

        if ($this->root !== '' && is_dir($this->root)) {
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

        parent::tearDown();
    }

    /**
     * @return list<string>
     */
    private function flashMessages(string $namespace): array
    {
        $flash = new Zend_Controller_Action_Helper_FlashMessenger();

        return array_values($flash->setNamespace($namespace)->getCurrentMessages());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function disallowedStyleUploadProvider(): iterable
    {
        yield 'html page in form type' => ['page.html', '<html><body>Hello</body></html>', 'form'];
        yield 'svg in template type' => ['drawing.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>', 'template'];
        yield 'php script in css type' => ['script.php', '<?php echo "hello";', 'css'];
        yield 'text named as png' => ['fake.png', 'plain text', 'form'];
    }

    #[DataProvider('disallowedStyleUploadProvider')]
    public function testStyleRefusesNonImageUploadRegardlessOfSelectedType(string $name, string $content, string $type): void
    {
        $tmpPath = $this->uploadDir . 'upload_' . bin2hex(random_bytes(4));
        file_put_contents($tmpPath, $content);
        $_FILES = [
            'bg_img_file' => [
                'name' => $name,
                'type' => 'image/png',
                'tmp_name' => $tmpPath,
                'error' => UPLOAD_ERR_OK,
                'size' => strlen($content),
            ],
        ];

        $this->dispatch(
            StubbedStyleWebsiteDefaultController::class,
            'style',
            $this->postRequest([
                'navigation' => 'tabs',
                'container_width' => 'container',
                'breadcrumbs' => 'no',
                'type' => $type,
                'template' => 'tpl1',
                'bg_img' => '1',
            ], true)
        );

        self::assertSame([], $this->db->deletes());
        self::assertSame([], $this->db->inserts());
        self::assertDirectoryDoesNotExist($this->publicDir);
        self::assertNotSame([], $this->flashMessages(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR));
        self::assertSame([[AccessLog::UNSAFE_PATH, 'style_image_not_allowed']], $this->loggedEvents());
    }

    public function testStyleRefusesArrayShapedUpload(): void
    {
        $tmpPath = $this->uploadDir . 'upload_array';
        file_put_contents($tmpPath, '<?php echo "hello";');
        $_FILES = [
            'bg_img_file' => [
                'name' => ['script.php'],
                'type' => ['image/png'],
                'tmp_name' => [$tmpPath],
                'error' => [UPLOAD_ERR_OK],
                'size' => [19],
            ],
        ];

        $this->dispatch(
            StubbedStyleWebsiteDefaultController::class,
            'style',
            $this->postRequest([
                'navigation' => 'tabs',
                'container_width' => 'container',
                'breadcrumbs' => 'no',
                'type' => 'form',
                'bg_img' => '1',
            ], true)
        );

        self::assertSame([], $this->db->deletes());
        self::assertSame([], $this->db->inserts());
        self::assertDirectoryDoesNotExist($this->publicDir);
        self::assertNotSame([], $this->flashMessages(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR));
        self::assertSame([[AccessLog::UNSAFE_PATH, 'style_image_not_allowed']], $this->loggedEvents());
    }

    public function testStyleIgnoresQueryParametersOnPost(): void
    {
        $request = $this->postRequest([
            'navigation' => 'list',
            'container_width' => 'container',
            'breadcrumbs' => 'no',
            'type' => 'template',
            'template' => 'tpl1',
        ], true, ['navigation' => 'tabs']);

        $this->dispatch(StubbedStyleWebsiteDefaultController::class, 'style', $request);

        $inserts = $this->db->inserts();
        $navigationRows = array_values(array_filter(
            $inserts,
            static fn(array $insert): bool => ($insert['values']['SETTING'] ?? '') === 'navigation'
        ));
        self::assertCount(1, $navigationRows);
        self::assertSame('list', $navigationRows[0]['values']['VALUE']);
        self::assertSame([], $this->loggedEvents());
    }

    public function testStyleSavesValidSettingsWithoutBackgroundUpload(): void
    {
        $this->dispatch(
            StubbedStyleWebsiteDefaultController::class,
            'style',
            $this->postRequest([
                'navigation' => 'tabs',
                'container_width' => 'container',
                'breadcrumbs' => 'no',
                'type' => 'template',
                'template' => 'tpl1',
            ], true)
        );

        self::assertSame([], $this->flashMessages(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR));
        self::assertSame(
            ['Les modifications ont bien été enregistrées.'],
            $this->flashMessages(Ccsd_View_Helper_DisplayFlashMessages::MSG_SUCCESS)
        );
        self::assertNotEmpty($this->db->inserts());
        self::assertSame([], $this->loggedEvents());
    }
}

final class StubbedStyleWebsiteDefaultController extends WebsiteDefaultController
{
    public static ?string $stylePublicDir = null;

    #[\Override]
    protected function newStyle(): Episciences_Website_Style
    {
        return new Episciences_Website_Style(self::$stylePublicDir);
    }
}
