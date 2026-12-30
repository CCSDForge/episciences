<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper\TemporaryVersion;

use DOMDocument;
use DOMElement;
use Episciences\Paper\TemporaryVersion\ManuscriptDesignation;
use Episciences\Paper\TemporaryVersion\ManuscriptDownloadButton;
use Episciences_Paper;
use Episciences_Paper_File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ManuscriptDownloadButtonTest extends TestCase
{
    public function testLeadsToTheManuscript(): void
    {
        $link = $this->link($this->render('12/["a.pdf","b \"<i>\" #1.pdf"]', 'b "<i>" #1.pdf'));

        self::assertSame('/tmp_files/12/b%20%22%3Ci%3E%22%20%231.pdf', $link->getAttribute('href'));
        self::assertStringNotContainsString('hidden', $link->getAttribute('class'));
        self::assertSame('Télécharger le manuscrit', trim($link->textContent));
    }

    public function testLeadsToTheOnlyFile(): void
    {
        self::assertSame('/tmp_files/12/a.pdf', $this->link($this->render('12/a.pdf', null))->getAttribute('href'));
    }

    public function testIsHiddenWithoutADesignatedManuscript(): void
    {
        $link = $this->link($this->render('12/["a.pdf","b.pdf"]', null));

        self::assertStringContainsString('hidden', $link->getAttribute('class'));
        self::assertFalse($link->hasAttribute('href'));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function withoutButtonProvider(): iterable
    {
        yield 'no file' => ['12/[]', 0];
        yield 'malformed identifier' => ['12/', 0];
        yield 'not a temporary version' => ['12/a.pdf', 1];
    }

    #[DataProvider('withoutButtonProvider')]
    public function testNoButton(string $identifier, int $repoId): void
    {
        self::assertSame('', $this->render($identifier, null, $repoId));
    }

    public function testNoButtonForAUserWhoMayNotReadTheFile(): void
    {
        self::assertSame('', $this->render('12/["a.pdf"]', null, isReadable: false));
    }

    public function testLeadsToTheGivenLinkOfTheManuscript(): void
    {
        $html = $this->button('b.pdf')->renderWithUrls(
            $this->paper('12/["a.pdf","b.pdf"]'),
            ['a.pdf' => '/invitation/1', 'b.pdf' => '/invitation/2?x="1"&y=2']
        );

        self::assertSame('/invitation/2?x="1"&y=2', $this->link($html)->getAttribute('href'));
    }

    /**
     * @return iterable<string, array{string, ?string, array<string, string>, int}>
     */
    public static function withoutGivenLinkProvider(): iterable
    {
        $urls = ['a.pdf' => '/invitation/1', 'b.pdf' => '/invitation/2'];
        yield 'no manuscript designated' => ['12/["a.pdf","b.pdf"]', null, $urls, 0];
        yield 'manuscript without a link' => ['12/["a.pdf","b.pdf"]', 'b.pdf', [], 0];
        yield 'not a temporary version' => ['12/a.pdf', null, $urls, 1];
    }

    /**
     * @param array<string, string> $urls
     */
    #[DataProvider('withoutGivenLinkProvider')]
    public function testNoButtonWithoutALinkToTheManuscript(string $identifier, ?string $chosen, array $urls, int $repoId): void
    {
        self::assertSame('', $this->button($chosen)->renderWithUrls($this->paper($identifier, $repoId), $urls));
    }

    private function render(string $identifier, ?string $chosen, int $repoId = 0, bool $isReadable = true): string
    {
        return $this->button($chosen)->render($this->paper($identifier, $repoId), $isReadable);
    }

    private function button(?string $chosen): ManuscriptDownloadButton
    {
        $file = $chosen === null ? null : new Episciences_Paper_File(['file_name' => $chosen]);

        return new ManuscriptDownloadButton(
            new ManuscriptDesignation(static fn(int $docId): ?Episciences_Paper_File => $file)
        );
    }

    private function paper(string $identifier, int $repoId = 0): Episciences_Paper
    {
        $paper = new Episciences_Paper();
        $paper->setDocid(34);
        $paper->setRepoid($repoId);
        $paper->setIdentifier($identifier);

        return $paper;
    }

    private function link(string $html): DOMElement
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR);
        $link = $document->getElementsByTagName('a')->item(0);
        self::assertInstanceOf(DOMElement::class, $link);

        return $link;
    }
}
