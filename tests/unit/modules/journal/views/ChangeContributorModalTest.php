<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use DOMDocument;
use DOMXPath;
use Episciences_Paper;
use Episciences_User;
use unit\modules\ControllerTestCase;
use Zend_View;

/**
 * The option keeping the former contributor as a co-author tells what it changes for them.
 */
final class ChangeContributorModalTest extends ControllerTestCase
{
    public function testTheCoAuthorOptionIsDescribedByItsConsequences(): void
    {
        $contributor = $this->createMock(Episciences_User::class);
        $contributor->method('getFullName')->willReturn('Ada Lovelace');
        $contributor->method('getEmail')->willReturn('ada@example.org');
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(12);

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
        $view->assign(['paper' => $paper, 'contributor' => $contributor]);
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $view->render('partials/change_contributor_modal.phtml'), LIBXML_NOERROR);
        $xpath = new DOMXPath($document);

        $describedBy = $xpath->evaluate('string(//input[@id="addAsCoauthorCheckbox"]/@aria-describedby)');
        self::assertIsString($describedBy);
        $help = $xpath->evaluate('normalize-space(//*[@id="' . $describedBy . '"])');
        self::assertIsString($help);
        self::assertStringContainsString('ne pourra plus gérer cet article', $help);
    }
}
