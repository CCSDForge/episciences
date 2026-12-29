<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Zend_View;

/**
 * Rendering tests for reviewer/invitation_version_files.phtml (files of the temporary version, on the invitation page)
 */
final class InvitationVersionFilesPartialTest extends TestCase
{
    public function testEachFileIsLinkedWithItsEscapedName(): void
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8"?>' . $this->render([
            ['name' => 'main <b>é</b>.pdf', 'url' => '/reviewer/invitationfile/file/1/id/7?a=1&b="2"'],
            ['name' => 'answer.pdf', 'url' => '/reviewer/invitationfile/file/2/id/7'],
        ]));

        $links = (new DOMXPath($document))->query('//*[@id="invitation-version-files"]//li/a');
        self::assertNotFalse($links);
        self::assertCount(2, $links);

        $first = $links->item(0);
        self::assertInstanceOf(DOMElement::class, $first);
        self::assertSame('main <b>é</b>.pdf', $first->textContent);
        self::assertSame('/reviewer/invitationfile/file/1/id/7?a=1&b="2"', $first->getAttribute('href'));

        $second = $links->item(1);
        self::assertInstanceOf(DOMElement::class, $second);
        self::assertSame('answer.pdf', $second->textContent);
        self::assertSame('/reviewer/invitationfile/file/2/id/7', $second->getAttribute('href'));
    }

    public function testNothingIsShownWithoutFile(): void
    {
        self::assertSame('', trim($this->render([])));
    }

    /**
     * @param list<array{name: string, url: string}> $files
     */
    private function render(array $files): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');

        return (string)$view->partial('reviewer/invitation_version_files.phtml', ['files' => $files]);
    }
}
