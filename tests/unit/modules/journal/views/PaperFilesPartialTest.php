<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use DOMDocument;
use DOMXPath;
use Episciences_Paper;
use Episciences_Paper_File;
use PHPUnit\Framework\TestCase;
use unit\modules\support\RecordingDbAdapter;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;
use Zend_View;

/**
 * Rendering tests for paper/paper_files.phtml
 */
final class PaperFilesPartialTest extends TestCase
{
    private const string TWO_FILES = '12/["main.pdf","a <b> & \"c\".docx"]';
    private const array CHOICE = ['withChoice' => true];

    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;
    private RecordingDbAdapter $db;

    protected function setUp(): void
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->db = new RecordingDbAdapter();
        Zend_Db_Table_Abstract::setDefaultAdapter($this->db);
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
    }

    public function testNothingIsShownWithoutFiles(): void
    {
        self::assertSame('', trim($this->render($this->temporaryVersion('12/'))));
        self::assertSame('', trim($this->render($this->temporaryVersion('12/[]'))));
    }

    public function testAReaderSeesTheFilesWithoutAnyButton(): void
    {
        $xpath = $this->xpath($this->render($this->temporaryVersion(self::TWO_FILES)));

        self::assertSame(2, $this->countNodes($xpath, '//tr[@class="paper-file"]'));
        self::assertSame(0, $this->countNodes($xpath, '//button'));
        self::assertSame(0, $this->countNodes($xpath, '//*[@role="status"]'));
        self::assertSame(1, $this->countNodes($xpath, '//p[contains(@class, "main-file-missing")]'));
    }

    public function testOnlyTheNamesAreShownToAUserWhoMayNotReadTheFiles(): void
    {
        $xpath = $this->xpath($this->render($this->temporaryVersion(self::TWO_FILES), ['isReadable' => false]));

        self::assertSame(2, $this->countNodes($xpath, '//tr[@class="paper-file"]'));
        self::assertStringContainsString('a <b> & "c".docx', $xpath->evaluate('string(//tbody)'));
        self::assertSame(0, $this->countNodes($xpath, '//a'));
    }

    public function testTheFilesAreNotLinkedForAVisitorWhoIsNotLoggedIn(): void
    {
        $xpath = $this->xpath($this->render($this->temporaryVersion(self::TWO_FILES), ['isReadable' => null]));

        self::assertSame(2, $this->countNodes($xpath, '//tr[@class="paper-file"]'));
        self::assertSame(0, $this->countNodes($xpath, '//a'));
    }

    public function testTheGivenLinksReplaceTheUsualOnesWithoutLookingUpTheAccess(): void
    {
        $xpath = $this->xpath($this->render(
            $this->temporaryVersion(self::TWO_FILES),
            ['isReadable' => null, 'fileUrls' => ['main.pdf' => '/reviewer/invitationfile/file/1/id/7?a=1&b="2"']]
        ));

        // Link on the name and download button; no link is made up for the file without one
        self::assertSame(2, $this->countNodes($xpath, '//a'));
        self::assertSame(2, $this->countNodes($xpath, '//a[@href=\'/reviewer/invitationfile/file/1/id/7?a=1&b="2"\']'));
        self::assertSame(2, $this->countNodes($xpath, '//tr[@class="paper-file"]'));
    }

    public function testTheNamesAreEscapedAndTheLinksEncoded(): void
    {
        $xpath = $this->xpath($this->render($this->temporaryVersion(self::TWO_FILES), self::CHOICE));

        self::assertSame(1, $this->countNodes($xpath, '//button[@data-file=\'a <b> & "c".docx\']'));
        self::assertSame(2, $this->countNodes($xpath, '//a[@href="/tmp_files/12/a%20%3Cb%3E%20%26%20%22c%22.docx"]'));
        self::assertSame(0, $this->countNodes($xpath, '//td//b'));
    }

    public function testTheButtonsNameTheirFile(): void
    {
        $xpath = $this->xpath($this->render($this->temporaryVersion(self::TWO_FILES), self::CHOICE));

        self::assertSame('Définir comme manuscrit : main.pdf', $xpath->evaluate('normalize-space(//button[1])'));
        self::assertSame(2, $this->countNodes($xpath, '//button[not(contains(@class, "hidden"))]'));
        self::assertSame(1, $this->countNodes($xpath, '//p[@role="status"]'));
        self::assertSame(1, $this->countNodes($xpath, '//p[@role="alert"]'));
    }

    public function testTheChosenManuscriptIsLabelledInsteadOfOfferingItsButton(): void
    {
        $this->db->respondTo('/' . preg_quote(T_PAPER_FILES, '/') . '/', [['id' => 1, 'doc_id' => 34, 'file_name' => 'main.pdf', 'is_main' => 1]]);
        $xpath = $this->xpath($this->render($this->temporaryVersion(self::TWO_FILES), self::CHOICE));

        self::assertSame('Manuscrit', $xpath->evaluate('normalize-space(//span[contains(@class, "main-file-label") and not(contains(@class, "hidden"))])'));
        self::assertSame(1, $this->countNodes($xpath, '//button[@data-file="main.pdf" and contains(@class, "hidden")]'));
        self::assertSame(0, $this->countNodes($xpath, '//p[contains(@class, "main-file-missing")]'));
    }

    public function testTheOnlyFileOfATemporaryVersionIsTheManuscript(): void
    {
        $xpath = $this->xpath($this->render($this->temporaryVersion('12/["main.pdf"]'), self::CHOICE));

        self::assertSame(1, $this->countNodes($xpath, '//span[contains(@class, "main-file-label")]'));
        self::assertSame(0, $this->countNodes($xpath, '//button'));
    }

    public function testOnlyThePdfFilesOfARepositoryMayBeChosen(): void
    {
        $xpath = $this->xpath($this->render($this->repositoryPaper(), ['withChoice' => true]));

        self::assertSame(3, $this->countNodes($xpath, '//tr[@class="paper-file"]'));
        self::assertSame(2, $this->countNodes($xpath, '//button'));
        // No file designated: the largest PDF is the main one, even without a checksum
        self::assertSame(1, $this->countNodes($xpath, '//button[@data-file="2" and contains(@class, "hidden")]'));
        self::assertSame('Fichier principal', $xpath->evaluate('normalize-space(//span[contains(@class, "main-file-label") and not(contains(@class, "hidden"))])'));
        self::assertSame(0, $this->countNodes($xpath, '//p[contains(@class, "main-file-missing")]'));
    }

    public function testAPdfWithAnUppercaseExtensionIsAPdf(): void
    {
        $xpath = $this->xpath($this->render($this->repositoryPaper(pdfType: 'PDF'), ['withChoice' => true]));

        self::assertSame(1, $this->countNodes($xpath, '//button[@data-file="1" and not(contains(@class, "hidden"))]'));
        self::assertSame(1, $this->countNodes($xpath, '//button[@data-file="2" and contains(@class, "hidden")]'));
        self::assertSame(0, $this->countNodes($xpath, '//button[@data-file="3"]'));
    }

    public function testTheDesignatedFileOfARepositoryIsTheMainOne(): void
    {
        $xpath = $this->xpath($this->render($this->repositoryPaper(mainId: 1), ['withChoice' => true]));

        self::assertSame(1, $this->countNodes($xpath, '//button[@data-file="1" and contains(@class, "hidden")]'));
        self::assertSame(1, $this->countNodes($xpath, '//button[@data-file="2" and not(contains(@class, "hidden"))]'));
    }

    private function temporaryVersion(string $identifier): Episciences_Paper
    {
        // Owner of the paper: nobody is logged in, uid 0
        $paper = new Episciences_Paper();
        $paper->setDocid(34);
        $paper->setUid(0);
        $paper->setRepoid(0);
        $paper->setIdentifier($identifier);

        return $paper;
    }

    private function repositoryPaper(?int $mainId = null, string $pdfType = 'pdf'): Episciences_Paper
    {
        $files = [];
        foreach ([[1, $pdfType, 100], [2, $pdfType, 200], [3, 'zip', 900]] as [$id, $type, $size]) {
            $files[$id] = new Episciences_Paper_File([
                'id' => $id, 'doc_id' => 34, 'source' => 4, 'file_name' => "file-$id.$type", 'checksum' => '',
                'checksum_type' => 'md5', 'self_link' => "https://example.org/$id", 'file_size' => $size,
                'file_type' => $type, 'is_main' => $id === $mainId,
            ]);
        }
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(34);
        $paper->method('isTmp')->willReturn(false);
        $paper->method('hasFilesEnrichment')->willReturn(true);
        $paper->method('isEligibleForMasterFileChoice')->willReturn(true);
        $paper->method('getFiles')->willReturn($files);

        return $paper;
    }

    /**
     * @param array<string, bool|array<string, string>|null> $options
     */
    private function render(Episciences_Paper $paper, array $options = []): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');

        return (string)$view->partial('paper/paper_files.phtml', ['paper' => $paper] + $options + ['isReadable' => true]);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR);

        return new DOMXPath($document);
    }

    private function countNodes(DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }
}
