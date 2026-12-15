<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences_Acl;
use Episciences_Paper_DoiQueue;
use unit\modules\ControllerTestCase;
use Zend_View;

/**
 * Rendering tests for partials/paper_doi.phtml (DOI panel of the paper management page).
 *
 * A DOI is not limited to safe characters: the values of the panel must reach the
 * "Cancel DOI" button through escaped attributes, never inside the JavaScript of onclick.
 */
final class PaperDoiPartialTest extends ControllerTestCase
{
    private const string PARTIAL = 'partials/paper_doi.phtml';

    private const string DOI = "10.1234/a'b\"<x>";

    private function render(): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');

        return $view->partial(self::PARTIAL, [
            'doiAssignMode' => 'automatic',
            'canBeAssignedDOI' => true,
            'paperid' => 321,
            'docid' => 654,
            'paperDoi' => self::DOI,
            'doiQueueStatus' => Episciences_Paper_DoiQueue::STATUS_ASSIGNED,
            'doiQueueStatusHtml' => '<span class="label label-primary">%s</span>',
        ]);
    }

    public function testCancelButtonCarriesTheDoiInAnEscapedAttribute(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $html = $this->render();

        self::assertStringContainsString(
            'data-doi="10.1234/a\'b&quot;&lt;x&gt;"',
            $html
        );
        self::assertStringContainsString(
            'onclick="removeDoi(this, this.dataset.paperid, this.dataset.docid, this.dataset.doi)"',
            $html
        );
        self::assertStringNotContainsString('<x>', $html, 'the raw DOI never reaches the markup');
        self::assertStringContainsString('href="https://doi.org/10.1234/a&#039;b&quot;&lt;x&gt;"', $html);
    }

    public function testCancelButtonIsHiddenFromUsersWhoCannotManageDois(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_AUTHOR]);

        self::assertStringNotContainsString('id="removeDoi"', $this->render());
    }
}
