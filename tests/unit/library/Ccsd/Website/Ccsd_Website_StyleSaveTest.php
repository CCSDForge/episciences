<?php

declare(strict_types=1);

namespace unit\library\Ccsd\Website;

use Ccsd_Website_Style;
use Episciences\Security\AccessLog;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Adapter_Pdo_Mysql;
use Zend_Db_Table_Abstract;
use Zend_Form_Element_File;
use Zend_Locale;
use Zend_Registry;

require_once dirname(__DIR__, 2) . '/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Style settings only store image files in the public directory of the site.
 */
final class Ccsd_Website_StyleSaveTest extends TestCase
{
    use SecurityLogCaptureTrait;

    private const string MINIMAL_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private string $root = '';

    private string $publicDir = '';

    private string $uploadDir = '';

    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;

    /** @var MockObject&Zend_Db_Adapter_Pdo_Mysql */
    private Zend_Db_Adapter_Pdo_Mysql $db;

    /** @var list<array<string, mixed>> */
    private array $insertedRows = [];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 5) . '/build/phpunit-style-save-' . bin2hex(random_bytes(6));
        $this->publicDir = $this->root . '/public/';
        $this->uploadDir = $this->root . '/upload/';
        self::assertTrue(mkdir($this->uploadDir, 0777, true));

        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->insertedRows = [];
        $this->db = $this->getMockBuilder(Zend_Db_Adapter_Pdo_Mysql::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['_connect', 'delete', 'insert', 'fetchAll', 'fetchOne'])
            ->getMock();
        $this->db->method('fetchAll')->willReturn([]);
        $this->db->method('fetchOne')->willReturn(false);
        $this->db->method('insert')->willReturnCallback(function (mixed $table, array $bind): int {
            $this->insertedRows[] = ['table' => $table, 'bind' => $bind];
            return 1;
        });
        Zend_Db_Table_Abstract::setDefaultAdapter($this->db);

        if (!Zend_Registry::isRegistered('Zend_Locale')) {
            Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        }
    }

    protected function tearDown(): void
    {
        if ($this->previousAdapter !== null) {
            Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
        }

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

    private function validPngBytes(): string
    {
        return base64_decode(self::MINIMAL_PNG_BASE64, true);
    }

    /**
     * @param string|array<string, string> $fileName what zf1 returns: a path, or [] when nothing was uploaded
     */
    private function styleWithUploadedFile(string|array $fileName): Ccsd_Website_Style
    {
        $style = new Ccsd_Website_Style(7, $this->publicDir, '/public/');
        $fileElement = $this->createMock(Zend_Form_Element_File::class);
        $fileElement->method('getType')->willReturn('Zend_Form_Element_File');
        $fileElement->method('getFileName')->willReturn($fileName);
        $style->getForm()->removeElement('bg_img_file');
        $style->getForm()->addElement($fileElement, 'bg_img_file');

        return $style;
    }

    /**
     * @return list<string>
     */
    private function publicFiles(): array
    {
        if (!is_dir($this->publicDir)) {
            return [];
        }
        $files = [];
        foreach (new FilesystemIterator($this->publicDir, FilesystemIterator::SKIP_DOTS) as $entry) {
            /** @var SplFileInfo $entry */
            $files[] = $entry->getFilename();
        }
        sort($files);

        return $files;
    }

    public function testValidateBackgroundImageUploadAcceptsEmptyUpload(): void
    {
        self::assertNull(Ccsd_Website_Style::validateBackgroundImageUpload(null));
        self::assertNull(Ccsd_Website_Style::validateBackgroundImageUpload([
            'name' => '',
            'tmp_name' => '',
            'error' => UPLOAD_ERR_NO_FILE,
            'size' => 0,
        ]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function nonImageUploadsProvider(): iterable
    {
        yield 'html page' => ['page.html', '<html><body>Hello</body></html>'];
        yield 'svg image' => ['drawing.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>'];
        yield 'php script' => ['script.php', '<?php echo "hello";'];
        yield 'plain text' => ['notes.txt', 'plain text'];
        yield 'text named as png' => ['fake.png', 'plain text'];
        yield 'pdf document' => ['doc.pdf', "%PDF-1.4\n%%EOF\n"];
        yield 'htaccess file' => ['.htaccess', 'Options -Indexes'];
    }

    #[DataProvider('nonImageUploadsProvider')]
    public function testValidateBackgroundImageUploadRejectsNonImageFiles(string $name, string $content): void
    {
        $tmpPath = $this->uploadDir . 'upload_' . bin2hex(random_bytes(4));
        file_put_contents($tmpPath, $content);

        $error = Ccsd_Website_Style::validateBackgroundImageUpload([
            'name' => $name,
            'tmp_name' => $tmpPath,
            'error' => UPLOAD_ERR_OK,
            'size' => strlen($content),
        ]);

        self::assertIsString($error);
        self::assertNotSame('', $error);
    }

    public function testValidateBackgroundImageUploadAcceptsRealPngImage(): void
    {
        $bytes = $this->validPngBytes();
        $tmpPath = $this->uploadDir . 'upload_png';
        file_put_contents($tmpPath, $bytes);

        $error = Ccsd_Website_Style::validateBackgroundImageUpload([
            'name' => 'bg.png',
            'tmp_name' => $tmpPath,
            'error' => UPLOAD_ERR_OK,
            'size' => strlen($bytes),
        ]);

        self::assertNull($error);
    }

    public function testValidateBackgroundImageUploadRejectsArrayShapedUpload(): void
    {
        $error = Ccsd_Website_Style::validateBackgroundImageUpload([
            'name' => ['script.php'],
            'tmp_name' => [$this->uploadDir . 'missing'],
            'error' => [UPLOAD_ERR_OK],
            'size' => [10],
        ]);

        self::assertIsString($error);
        self::assertNotSame('', $error);
    }

    #[DataProvider('nonImageUploadsProvider')]
    public function testSaveRefusesNonImageBackgroundFileAndWritesNothingToPublicFolder(string $name, string $content): void
    {
        $this->db->expects(self::never())->method('delete');
        $this->db->expects(self::never())->method('insert');

        $tmpPath = $this->uploadDir . 'staged_' . bin2hex(random_bytes(4));
        file_put_contents($tmpPath, $content);

        $style = $this->styleWithUploadedFile($tmpPath);
        $style->save([
            'navigation' => 'tabs',
            'type' => 'form',
            'bg_img' => '1',
            'bg_img_file' => $name,
        ]);

        self::assertSame([], $this->insertedRows);
        self::assertSame([], $this->publicFiles());
        self::assertDirectoryDoesNotExist($this->publicDir);
        self::assertFileDoesNotExist($tmpPath);
        self::assertSame([[AccessLog::UNSAFE_PATH, 'style_image_not_allowed']], $this->loggedEvents());
    }

    public function testSaveSanitizesDoubleExtensionAndAvoidsCollisionForValidPngImage(): void
    {
        $bytes = $this->validPngBytes();

        $firstTmp = $this->uploadDir . 'png_1';
        file_put_contents($firstTmp, $bytes);
        chmod($firstTmp, 0600); // mode of the files uploaded by PHP
        $this->styleWithUploadedFile($firstTmp)->save([
            'navigation' => 'tabs',
            'type' => 'form',
            'bg_img' => '1',
            'bg_img_file' => 'my.php.png',
        ]);

        $secondTmp = $this->uploadDir . 'png_2';
        file_put_contents($secondTmp, $bytes);
        $this->styleWithUploadedFile($secondTmp)->save([
            'navigation' => 'tabs',
            'type' => 'form',
            'bg_img' => '1',
            'bg_img_file' => 'my.php.png',
        ]);

        self::assertSame(['my_php.png', 'my_php_1.png', 'style.css'], $this->publicFiles());
        self::assertSame(0644, fileperms($this->publicDir . 'my_php.png') & 0777, 'readable by the web server');
        $bgRows = array_values(array_filter(
            array_column($this->insertedRows, 'bind'),
            static fn(array $row): bool => ($row['SETTING'] ?? '') === 'bg_img_file'
        ));
        self::assertSame('my_php.png', $bgRows[0]['VALUE'] ?? null);
        self::assertSame('my_php_1.png', $bgRows[1]['VALUE'] ?? null);
        $css = (new Ccsd_Website_Style(7, $this->publicDir, '/public/'))->getcss();
        self::assertIsString($css);
        self::assertStringContainsString('/public/my_php_1.png', $css);
        self::assertSame([], $this->loggedEvents());
    }

    public function testSaveIgnoresCsrfTokenInSettings(): void
    {
        $style = new Ccsd_Website_Style(7, $this->publicDir, '/public/');
        $style->save([
            'navigation' => 'tabs',
            'type' => 'template',
            'template' => 'tpl1',
            'csrf_token' => 'session-token-value',
        ]);

        $settingNames = array_column(array_column($this->insertedRows, 'bind'), 'SETTING');
        self::assertNotContains('csrf_token', $settingNames);
    }

    public function testSaveKeepsStoredBackgroundImageWhenNothingIsUploaded(): void
    {
        $saved = $this->styleWithUploadedFile([])->save([
            'navigation' => 'tabs',
            'type' => 'form',
            'link_color' => '#123456',
            'bg_img' => '1',
            'bg_img_file' => 'banner.png',
        ]);

        self::assertTrue($saved);
        $settings = array_column(array_column($this->insertedRows, 'bind'), 'VALUE', 'SETTING');
        self::assertSame('banner.png', $settings['bg_img_file'] ?? null);
        self::assertSame('#123456', $settings['link_color'] ?? null);
        self::assertSame([], $this->loggedEvents());
    }

    public function testSaveDropsOnlyAStoredBackgroundImageWithAnExtensionNoLongerAllowed(): void
    {
        $saved = $this->styleWithUploadedFile([])->save([
            'navigation' => 'tabs',
            'type' => 'form',
            'link_color' => '#123456',
            'bg_img' => '1',
            'bg_img_file' => 'legacy.svg',
        ]);

        self::assertTrue($saved);
        $settings = array_column(array_column($this->insertedRows, 'bind'), 'VALUE', 'SETTING');
        self::assertArrayNotHasKey('bg_img_file', $settings);
        self::assertSame('#123456', $settings['link_color'] ?? null);
    }

    public function testSaveRefusesSeveralUploadedFilesAndReportsIt(): void
    {
        $this->db->expects(self::never())->method('insert');
        $tmpPath = $this->uploadDir . 'multi_' . bin2hex(random_bytes(4));
        file_put_contents($tmpPath, $this->validPngBytes());

        $saved = $this->styleWithUploadedFile(['a' => $tmpPath, 'b' => $tmpPath . '_2'])->save([
            'navigation' => 'tabs',
            'type' => 'form',
            'bg_img' => '1',
            'bg_img_file' => 'a.png',
        ]);

        self::assertFalse($saved);
        self::assertFileDoesNotExist($tmpPath);
        self::assertSame([[AccessLog::UNSAFE_PATH, 'style_image_not_allowed']], $this->loggedEvents());
    }
}
