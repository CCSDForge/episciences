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
use Zend_View;

/**
 * A licence comes from a repository (or from the stored paper licence) and is
 * printed as a link: it becomes an href only when it is an http(s) URL, on
 * every page that shows it.
 */
final class PaperLicenceLinkTest extends TestCase
{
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

        Zend_Registry::set('lang', 'fr');
        Zend_Registry::set('Zend_Translate', new Zend_Translate([
            'adapter' => 'array',
            'content' => ['' => ''],
            'locale' => 'fr',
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
     * @return array<string, array{string, string, bool}>
     */
    public static function stylesheetLicenceProvider(): array
    {
        $cases = [];

        foreach (['full_paper.xsl', 'admin_paper.xsl', 'partial_paper.xsl'] as $stylesheet) {
            $cases[$stylesheet . ' https licence'] = [$stylesheet, 'https://creativecommons.org/licenses/by/4.0', true];
            $cases[$stylesheet . ' javascript licence'] = [$stylesheet, 'javascript:alert(1)', false];
            $cases[$stylesheet . ' data licence'] = [$stylesheet, 'data:text/html,x', false];
            $cases[$stylesheet . ' upper case scheme'] = [$stylesheet, 'HTTPS://creativecommons.org/licenses/by/4.0', true];
            $cases[$stylesheet . ' free text after the scheme'] = [$stylesheet, 'https://example.org/a b', false];
        }

        return $cases;
    }

    /**
     * @dataProvider stylesheetLicenceProvider
     */
    public function testStoredPaperLicenceIsLinkedOnlyWhenHttp(string $stylesheet, string $licence, bool $linked): void
    {
        $html = $this->renderStylesheet(
            $stylesheet,
            '<paperLicence>' . htmlspecialchars($licence) . '</paperLicence>',
            ''
        );

        self::assertSame($linked ? [$licence] : [], $this->hrefs($html, $licence));
    }

    /**
     * @dataProvider stylesheetLicenceProvider
     */
    public function testRecordRightsAreLinkedOnlyWhenHttp(string $stylesheet, string $licence, bool $linked): void
    {
        $html = $this->renderStylesheet(
            $stylesheet,
            '',
            '<dc:rights>' . htmlspecialchars($licence) . '</dc:rights>'
        );

        self::assertSame($linked ? [$licence] : [], $this->hrefs($html, $licence));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function nonLicenseRightsProvider(): array
    {
        $cases = [];

        foreach (['full_paper.xsl', 'admin_paper.xsl', 'partial_paper.xsl'] as $stylesheet) {
            // as stored in the HAL OAI-DC record: http, final slash
            $cases[$stylesheet . ' hal.archives-ouvertes.fr'] = [$stylesheet, 'http://hal.archives-ouvertes.fr/licences/copyright/'];
            $cases[$stylesheet . ' hal.science'] = [$stylesheet, 'https://hal.science/licences/copyright'];
        }

        return $cases;
    }

    /**
     * The HAL copyright notice grants no license: it is not shown in place of a missing license,
     * unlike a license of the record
     *
     * @dataProvider nonLicenseRightsProvider
     */
    public function testRecordRightsThatAreNoLicenseAreNotShown(string $stylesheet, string $rights): void
    {
        $license = 'https://creativecommons.org/licenses/by/4.0';

        $html = $this->renderStylesheet(
            $stylesheet,
            '',
            '<dc:rights>' . $rights . '</dc:rights><dc:rights>' . $license . '</dc:rights>'
        );

        self::assertStringNotContainsString('licences/copyright', $html);
        self::assertSame([$license], $this->hrefs($html, $license));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function viewLicenceProvider(): array
    {
        return [
            'https licence' => ['https://creativecommons.org/licenses/by/4.0', true],
            'javascript licence' => ['javascript:alert(1)', false],
            'upper case scheme' => ['HTTPS://creativecommons.org/licenses/by/4.0', true],
            'free text after the scheme' => ['https://example.org/a b', false],
        ];
    }

    /**
     * @dataProvider viewLicenceProvider
     */
    public function testLicenceLinkViewIsLinkedOnlyWhenHttp(string $licence, bool $linked): void
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getLicence')->willReturn($licence);
        $paper->method('getDocid')->willReturn(42);

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
        $html = $view->partial('paper/license-link.phtml', ['paper' => $paper]);

        $document = $this->load($html);
        $link = (new DOMXPath($document))->query('//a[@id="paper-license-link"]')->item(0);

        self::assertInstanceOf(DOMElement::class, $link);
        self::assertSame($linked ? $licence : '', $link->getAttribute('href'));
    }

    private function renderStylesheet(string $stylesheet, string $episciences, string $dcElements): string
    {
        $record = new DOMDocument();
        $record->loadXML(
            '<record><episciences><id>42</id>' . $episciences . '</episciences><metadata>'
            . '<oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . '<dc:title xml:lang="fr">Titre</dc:title>' . $dcElements
            . '</oai_dc:dc></metadata></record>'
        );

        $xsl = new DOMDocument();
        $xsl->load(APPLICATION_PATH . '/../public/xsl/' . $stylesheet);

        $processor = new XSLTProcessor();
        $processor->registerPHPFunctions();
        $processor->importStylesheet($xsl);

        return (string)$processor->transformToXml($record);
    }

    /**
     * @return string[] hrefs equal to the licence value
     */
    private function hrefs(string $html, string $licence): array
    {
        $hrefs = [];

        foreach ((new DOMXPath($this->load($html)))->query('//a[@href]') as $link) {
            if ($link instanceof DOMElement && $link->getAttribute('href') === $licence) {
                $hrefs[] = $link->getAttribute('href');
            }
        }

        return $hrefs;
    }

    private function load(string $html): DOMDocument
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);

        return $document;
    }
}
