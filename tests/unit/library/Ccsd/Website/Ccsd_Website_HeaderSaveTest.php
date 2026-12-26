<?php

declare(strict_types=1);

namespace unit\library\Ccsd\Website;

use Ccsd_Website_Header;
use Episciences\Journal\Provisioning\ClonableWebsiteHeader;
use PHPUnit\Framework\TestCase;
use unit\modules\support\RecordingDbAdapter;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * Values stored by Ccsd_Website_Header::save() and logo files moved to the public directory.
 */
final class Ccsd_Website_HeaderSaveTest extends TestCase
{
    /** 1x1 transparent PNG */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private const int SID = 5;

    private string $workDir = '';
    private RecordingDbAdapter $db;
    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;

    protected function setUp(): void
    {
        $this->workDir = dirname(__DIR__, 5) . '/build/header-save-' . bin2hex(random_bytes(6)) . '/';
        mkdir($this->workDir, 0777, true);
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->db = new RecordingDbAdapter();
        Zend_Db_Table_Abstract::setDefaultAdapter($this->db);
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
        $this->removeDirectory($this->workDir);
    }

    public function testOnlyTheLogoFieldsAreStoredWithTheSiteIdentifier(): void
    {
        $this->header()->save(['logo_0' => $this->textLogo() + ['sid' => '9', 'logoid' => '3', 'unknown_field' => 'x']], []);

        self::assertSame([[
            'TYPE' => 'text',
            'TEXT' => serialize(['en' => 'Journal']),
            'TEXT_CLASS' => '',
            'TEXT_STYLE' => '',
            'ALIGN' => 'left',
            'SID' => self::SID,
        ]], $this->insertedRows());
    }

    public function testLoadedLogosAreStoredWithTheSiteIdentifierOfTheHeader(): void
    {
        $header = $this->header();
        $header->_logos = ['logo_0' => ['logoid' => '3', 'sid' => '9'] + $this->textLogo()];

        $header->save([], []);

        $rows = $this->insertedRows();
        self::assertCount(1, $rows);
        self::assertSame(self::SID, $rows[0]['SID']);
        self::assertArrayNotHasKey('LOGOID', $rows[0]);
    }

    public function testLoadedLogosAreStoredWithTheJournalIdentifierOfTheHeader(): void
    {
        $header = new ClonableWebsiteHeader(self::SID, $this->workDir . 'public/', '/public/', $this->workDir . 'layout/');
        $header->setLanguages(['en']);
        $header->_logos = ['logo_0' => ['logoid' => '3', 'rvid' => '9'] + $this->textLogo()];

        $header->save([], []);

        $rows = $this->insertedRows();
        self::assertCount(1, $rows);
        self::assertSame(self::SID, $rows[0]['RVID']);
        self::assertArrayNotHasKey('LOGOID', $rows[0]);
        self::assertArrayNotHasKey('SID', $rows[0]);
    }

    public function testImageLogoAlreadyInPlaceIsSavedAgainWithoutItsFile(): void
    {
        $this->header()->save(['logo_0' => $this->imageLogo('logo.png')], []);

        $rows = $this->insertedRows();
        self::assertCount(1, $rows);
        self::assertSame('logo.png', $rows[0]['IMG']);
    }

    public function testUploadedImageIsStoredInThePublicDirectory(): void
    {
        $files = $this->uploadedPng('banner.png');

        $this->header()->save(['logo_0' => $this->imageLogo('')], $files);

        self::assertSame('banner.png', $this->insertedRows()[0]['IMG']);
        self::assertFileExists($this->workDir . 'public/banner.png');
    }

    public function testFileSentWithATextLogoIsNotStored(): void
    {
        $files = $this->uploadedPng('banner.png');

        $this->header()->save(['logo_0' => $this->textLogo() + ['img_tmp' => 'kept.png']], $files);

        self::assertCount(1, $this->insertedRows());
        self::assertSame([], glob($this->workDir . 'public/*') ?: []);
        self::assertFileExists($files['logo_0']['tmp_name']['img']);
    }

    public function testImageLogoKeptInPlaceLeavesAnUnnamedFileWhereItIs(): void
    {
        $files = $this->uploadedPng('');

        $this->header()->save(['logo_0' => $this->imageLogo('kept.png')], $files);

        self::assertSame('kept.png', $this->insertedRows()[0]['IMG']);
        self::assertSame([], glob($this->workDir . 'public/*') ?: []);
        self::assertFileExists($files['logo_0']['tmp_name']['img']);
    }

    private function header(): Ccsd_Website_Header
    {
        $header = new Ccsd_Website_Header(self::SID, $this->workDir . 'public/', '/public/', $this->workDir . 'layout/');
        $header->setLanguages(['en']);

        return $header;
    }

    /**
     * @return array<string, mixed>
     */
    private function textLogo(): array
    {
        return [
            'type' => 'text',
            'text' => ['en' => 'Journal'],
            'text_class' => '',
            'text_style' => '',
            'align' => 'left',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function imageLogo(string $inPlace): array
    {
        return [
            'type' => 'img',
            'img_tmp' => $inPlace,
            'img_width' => '',
            'img_height' => '',
            'img_href' => '',
            'img_alt' => 'Journal',
            'align' => 'left',
        ];
    }

    /**
     * @return array{logo_0: array{name: array{img: string}, tmp_name: array{img: string}, error: array{img: int}}}
     */
    private function uploadedPng(string $name): array
    {
        $path = $this->workDir . 'upload';
        file_put_contents($path, (string)base64_decode(self::PNG));

        return ['logo_0' => [
            'name' => ['img' => $name],
            'tmp_name' => ['img' => $path],
            'error' => ['img' => UPLOAD_ERR_OK],
        ]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function insertedRows(): array
    {
        $rows = [];
        foreach ($this->db->inserts() as $insert) {
            if ($insert['table'] === Ccsd_Website_Header::TABLE) {
                $rows[] = $insert['values'];
            }
        }

        return $rows;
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
