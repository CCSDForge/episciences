<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Episciences_Acl;
use Episciences_Website_Header;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use WebsiteDefaultController;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Registry;

/**
 * Files accepted as logos of the header of the site.
 *
 * The header of the journal is read from and written to a directory under build/
 * (see Ccsd_Website_HeaderSaveTest for the saved values).
 */
final class WebsiteDefaultControllerHeaderSaveTest extends ControllerTestCase
{
    /** 1x1 PNG image */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** 1x1 WebP image */
    private const string WEBP = 'UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==';

    private string $uploadDir = '';

    private string $reviewDir = '';

    /** @var class-string<WebsiteDefaultController> */
    private string $controllerClass = WebsiteDefaultController::class;

    /** @var array<array-key, mixed> */
    private array $previousFiles = [];

    protected function setUp(): void
    {
        self::loadController('common', 'WebsiteDefaultController');
        $this->logInAs([Episciences_Acl::ROLE_WEBMASTER]);
        Zend_Registry::set('languages', ['en', 'fr']);

        $workDir = dirname(__DIR__, 5) . '/build/header-upload-' . bin2hex(random_bytes(6)) . '/';
        $this->uploadDir = $workDir . 'upload/';
        $this->reviewDir = $workDir . 'review/';
        mkdir($this->uploadDir, 0777, true);
        $this->controllerClass = $this->controllerWritingTo($this->reviewDir);
        $this->previousFiles = $_FILES;
        $_FILES = [];
    }

    protected function tearDown(): void
    {
        $_FILES = $this->previousFiles;
        $this->removeDirectory(dirname($this->uploadDir));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function filesOtherThanImagesProvider(): iterable
    {
        yield 'text file' => ['notes.txt', 'plain text'];
        yield 'text named as an image' => ['notes.png', 'plain text'];
        yield 'vector drawing' => ['drawing.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>'];
        yield 'pdf document' => ['document.pdf', "%PDF-1.4\n%%EOF\n"];
    }

    #[DataProvider('filesOtherThanImagesProvider')]
    public function testLogoFileMustBeAnImage(string $name, string $content): void
    {
        $path = $this->sendLogoFile($name, $content);

        $result = $this->postImageLogo();

        self::assertSame(['logo_0' => 'img'], $result->view?->errors);
        self::assertSame([], $this->db->deletes(), 'the header in place is kept');
        self::assertSame([], $this->db->inserts());
        self::assertFileExists($path, 'the file is not moved');
        self::assertDirectoryDoesNotExist($this->reviewDir . 'public');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function imagesProvider(): iterable
    {
        yield 'png image' => ['logo.png', self::PNG];
        yield 'webp image' => ['logo.webp', self::WEBP];
    }

    #[DataProvider('imagesProvider')]
    public function testLogoImageIsStoredInThePublicDirectory(string $name, string $base64Content): void
    {
        $this->sendLogoFile($name, (string)base64_decode($base64Content));

        $this->postImageLogo();

        self::assertFileExists($this->reviewDir . 'public/' . $name);
        self::assertSame($name, $this->db->inserts()[0]['values']['IMG'] ?? null);
    }

    public function testTextLogoSentAsAListIsRefused(): void
    {
        $logo = ['type' => 'text', 'text' => ['en' => ['Journal'], 'fr' => 'Revue'], 'align' => 'left'];

        $result = $this->dispatch(
            $this->controllerClass,
            'header',
            $this->postRequest(['header' => '', 'logo_0' => $logo], true)
        );

        self::assertSame(['logo_0' => 'text'], $result->view?->errors);
        self::assertSame([], $this->db->inserts());
    }

    /**
     * Logo file sent by the browser, stored where PHP puts uploads
     */
    private function sendLogoFile(string $name, string $content): string
    {
        $path = $this->uploadDir . 'upload';
        file_put_contents($path, $content);
        $_FILES = ['logo_0' => [
            'name' => ['img' => $name],
            'type' => ['img' => ''],
            'tmp_name' => ['img' => $path],
            'error' => ['img' => UPLOAD_ERR_OK],
            'size' => ['img' => strlen($content)],
        ]];

        return $path;
    }

    private function postImageLogo(): DispatchResult
    {
        $logo = [
            'type' => 'img',
            'img_tmp' => '',
            'img_width' => '',
            'img_height' => '',
            'img_href' => '',
            'img_alt' => 'Journal',
            'align' => 'left',
        ];

        return $this->dispatch(
            $this->controllerClass,
            'header',
            $this->postRequest(['header' => '', 'logo_0' => $logo], true)
        );
    }

    /**
     * Controller whose header uses $reviewDir as the directory of the journal
     *
     * @return class-string<WebsiteDefaultController>
     */
    private function controllerWritingTo(string $reviewDir): string
    {
        $controller = new class (new Zend_Controller_Request_HttpTestCase(), new Zend_Controller_Response_HttpTestCase()) extends WebsiteDefaultController {
            public static string $reviewDir = '';

            #[\Override]
            protected function newHeader(): Episciences_Website_Header
            {
                return new Episciences_Website_Header(self::$reviewDir);
            }
        };
        $controller::$reviewDir = $reviewDir;

        return $controller::class;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
