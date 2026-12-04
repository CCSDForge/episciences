<?php

declare(strict_types=1);

namespace unit\library\Episciences;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences_Paper;
use PHPUnit\Framework\TestCase;
use XSLTProcessor;
use Zend_Registry;
use Zend_Translate;

/**
 * The DOI is reserved at acceptance but only registered at publication: the
 * paper pages link it to https://doi.org/ once the paper is published, and
 * show it as text with a note before that.
 */
final class PaperXslDoiTest extends TestCase
{
    private const DOI = '10.46298/dev.42';
    private const NOTE = 'Reserved DOI, it will be activated upon publication';

    /** @var array<string, mixed> registry entries present before the test */
    private array $previousRegistry = [];

    protected function setUp(): void
    {
        $this->previousRegistry = [];

        foreach (['Zend_Translate', 'lang'] as $key) {
            if (Zend_Registry::isRegistered($key)) {
                $this->previousRegistry[$key] = Zend_Registry::get($key);
            }
        }

        Zend_Registry::set('lang', 'en');
        Zend_Registry::set('Zend_Translate', new Zend_Translate([
            'adapter' => 'array',
            'content' => ['DOI réservé, il sera activé lors de la publication' => self::NOTE],
            'locale' => 'en',
            'disableNotices' => true,
        ]));
    }

    protected function tearDown(): void
    {
        foreach (['Zend_Translate', 'lang'] as $key) {
            if (array_key_exists($key, $this->previousRegistry)) {
                Zend_Registry::set($key, $this->previousRegistry[$key]);
            } elseif (Zend_Registry::isRegistered($key)) {
                Zend_Registry::getInstance()->offsetUnset($key);
            }
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function stylesheetProvider(): array
    {
        return [
            'public paper page' => ['full_paper.xsl'],
            'paper management page' => ['admin_paper.xsl'],
        ];
    }

    /**
     * @dataProvider stylesheetProvider
     */
    public function testPublishedPaperDoiIsLinked(string $stylesheet): void
    {
        $xpath = $this->render($stylesheet, Episciences_Paper::STATUS_PUBLISHED, self::DOI);

        self::assertSame(2, $this->doiLinks($xpath));
        self::assertSame(0, $xpath->query('//*[@class="paper-doi-reserved"]')->length);
        self::assertStringNotContainsString(self::NOTE, $this->text($xpath));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function unpublishedProvider(): array
    {
        $cases = [];

        foreach (self::stylesheetProvider() as $label => [$stylesheet]) {
            $cases[$label . ', accepted'] = [$stylesheet, Episciences_Paper::STATUS_ACCEPTED];
            $cases[$label . ', ready to publish'] = [$stylesheet, Episciences_Paper::STATUS_CE_READY_TO_PUBLISH];
        }

        return $cases;
    }

    /**
     * @dataProvider unpublishedProvider
     */
    public function testUnpublishedPaperDoiIsTextWithNote(string $stylesheet, int $status): void
    {
        $xpath = $this->render($stylesheet, $status, self::DOI);

        self::assertSame(0, $this->doiLinks($xpath));

        $reserved = $xpath->query('//*[@class="paper-doi-reserved"]');
        self::assertSame(2, $reserved->length);
        self::assertSame('https://doi.org/' . self::DOI, trim((string)$reserved->item(0)?->textContent));

        $notes = $xpath->query('//*[@class="paper-doi-reserved-note"]');
        self::assertSame(2, $notes->length);
        self::assertSame('(' . self::NOTE . ')', trim((string)$notes->item(0)?->textContent));
    }

    /**
     * @dataProvider stylesheetProvider
     */
    public function testNoDoiRendersNothing(string $stylesheet): void
    {
        $xpath = $this->render($stylesheet, Episciences_Paper::STATUS_ACCEPTED, '');

        self::assertSame(0, $this->doiLinks($xpath));
        self::assertSame(0, $xpath->query('//*[@class="paper-doi-reserved"]')->length);
        self::assertStringNotContainsString(self::NOTE, $this->text($xpath));
    }

    private function render(string $stylesheet, int $status, string $doi): DOMXPath
    {
        $record = new DOMDocument();
        $record->loadXML(
            '<record><episciences><id>42</id><status>' . $status . '</status>'
            . '<doi>' . htmlspecialchars($doi) . '</doi></episciences><metadata>'
            . '<oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . '<dc:title xml:lang="en">Title</dc:title>'
            . '</oai_dc:dc></metadata></record>'
        );

        $xsl = new DOMDocument();
        $xsl->load(APPLICATION_PATH . '/../public/xsl/' . $stylesheet);

        $processor = new XSLTProcessor();
        $processor->registerPHPFunctions();
        $processor->importStylesheet($xsl);

        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $processor->transformToXml($record));

        return new DOMXPath($document);
    }

    private function doiLinks(DOMXPath $xpath): int
    {
        $count = 0;

        foreach ($xpath->query('//a[@href]') as $link) {
            if ($link instanceof DOMElement && $link->getAttribute('href') === 'https://doi.org/' . self::DOI) {
                $count++;
            }
        }

        return $count;
    }

    private function text(DOMXPath $xpath): string
    {
        return (string)$xpath->document->documentElement?->textContent;
    }
}
