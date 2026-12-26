<?php

declare(strict_types=1);

namespace unit\library\Episciences;

use DOMDocument;
use DOMXPath;
use Episciences_Paper;
use PHPUnit\Framework\TestCase;

/**
 * The title of the paper is the main heading of its page, except in the pages which have their own.
 */
final class PaperXslHeadingTest extends TestCase
{
    private const string TITLE = 'Notes on the Analytical Engine';

    public function testTheTitleIsTheMainHeadingOfThePaperPage(): void
    {
        $xpath = $this->render([]);

        self::assertSame(1.0, $xpath->evaluate('count(//h1)'));
        self::assertStringContainsString(self::TITLE, $xpath->evaluate('string(//h1)'));
        self::assertStringContainsString('Lovelace', $xpath->evaluate('string(//h1)'));
        // the styles and the collapse button of the panel depend on this class
        self::assertSame('panel-title', $xpath->evaluate('string(//h1/@class)'));
    }

    public function testTheTitleIsASubheadingInAPageWithItsOwnMainHeading(): void
    {
        $xpath = $this->render(['titleTag' => 'h2']);

        self::assertSame(0.0, $xpath->evaluate('count(//h1)'));
        self::assertStringContainsString(self::TITLE, $xpath->evaluate('string(//h2[@class="panel-title"])'));
    }

    /**
     * @param array<string, string> $params
     */
    private function render(array $params): DOMXPath
    {
        $record = '<record><metadata>'
            . '<oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . '<dc:title>' . self::TITLE . '</dc:title><dc:creator>Lovelace, Ada</dc:creator>'
            . '</oai_dc:dc></metadata></record>';
        $html = (new Episciences_Paper())->setXslt($record, 'full_paper', $params)->getXslt();
        self::assertIsString($html);

        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);

        return new DOMXPath($document);
    }
}
