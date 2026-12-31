<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_PapersManager;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_View;

/**
 * The status icon of the management list gives the status of the paper to screen readers, like its tooltip.
 */
final class PaperListStatusIconTest extends ControllerTestCase
{
    public static function setUpBeforeClass(): void
    {
        // PaperDefaultController, read by the view
        self::loadController('journal', 'AdministratepaperController');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function statuses(): iterable
    {
        yield 'submitted' => [Episciences_Paper::STATUS_SUBMITTED];
        yield 'label with an apostrophe' => [Episciences_Paper::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION];
    }

    #[DataProvider('statuses')]
    public function testTheIconIsNamedAfterTheStatus(int $status): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $icon = $this->statusIcon($this->renderList($status));
        $tooltip = $icon->parentNode;
        self::assertInstanceOf(DOMElement::class, $tooltip);

        $label = mb_ucfirst((new Zend_View())->translate(Episciences_PapersManager::getStatusLabel($status)));
        self::assertSame($label, $icon->getAttribute('alt'));
        self::assertSame($label, $tooltip->getAttribute('title'));
    }

    private function renderList(int $status): string
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(12);
        $paper->method('getPaperid')->willReturn(12);
        $paper->method('getUid')->willReturn(5);
        $paper->method('getStatus')->willReturn($status);
        $paper->method('getTitle')->willReturn('Title');
        $paper->method('getVersion')->willReturn(1.0);
        $paper->method('getVid')->willReturn(0);
        $paper->method('getSid')->willReturn(0);
        $paper->method('getWhen')->willReturn('2026-10-01 10:00:00');
        $paper->method('getReviewers')->willReturn([]);

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences\\View\\Helper\\');
        $view->list = [$paper];
        $view->review = $this->createMock(Episciences_Review::class);
        $view->volumes = [];
        $view->sections = [];
        $view->coAuthoredDocIds = [];

        $request = $this->getRequest();
        $request->setControllerName('administratepaper')->setActionName('list');
        Zend_Controller_Front::getInstance()->setRequest($request);

        return $view->render('administratepaper/datatable_list.phtml');
    }

    private function statusIcon(string $html): DOMElement
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><table>' . $html . '</table>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $icons = (new DOMXPath($document))->query('//img[contains(@src, "paper-status/")]');
        self::assertNotFalse($icons);
        self::assertCount(1, $icons);
        $icon = $icons->item(0);
        self::assertInstanceOf(DOMElement::class, $icon);

        return $icon;
    }
}
