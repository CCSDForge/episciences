<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use DOMDocument;
use DOMXPath;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_User;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_View;

/**
 * The contributor panel is part of the paper management page, whose main heading is the title of the paper.
 */
final class PaperContributorHeadingTest extends ControllerTestCase
{
    public function testTheCoAuthorsAreASubsectionOfTheContributorPanel(): void
    {
        $xpath = $this->render([9 => new Episciences_User(['UID' => 9, 'SCREEN_NAME' => 'Charles Babbage'])]);

        self::assertSame(0.0, $xpath->evaluate('count(//h1)'));
        self::assertSame('Contributeur', $xpath->evaluate('string(//h2)'));
        self::assertSame('Co-auteur', $xpath->evaluate('string(//h3)'));
    }

    public function testThereIsNoCoAuthorHeadingWithoutCoAuthor(): void
    {
        self::assertSame(0.0, $this->render([])->evaluate('count(//h1 | //h3)'));
    }

    /**
     * @param array<int, Episciences_User> $coAuthors
     */
    private function render(array $coAuthors): DOMXPath
    {
        Zend_Controller_Front::getInstance()->setRequest($this->getRequest()->setControllerName('administratepaper')->setActionName('view'));
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);

        $paper = $this->createStub(Episciences_Paper::class);
        $paper->method('getUid')->willReturn(7);
        $paper->method('getSubmitter')->willReturn(new Episciences_User(['UID' => 7, 'SCREEN_NAME' => 'Ada Lovelace']));

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences\View\Helper\\');
        $view->assign(['article' => $paper, 'id' => 'contributor', 'socialMedia' => '', 'coAuthorsList' => $coAuthors]);

        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8"><body>' . $view->render('partials/paper_contributor.phtml') . '</body>');

        return new DOMXPath($document);
    }
}
