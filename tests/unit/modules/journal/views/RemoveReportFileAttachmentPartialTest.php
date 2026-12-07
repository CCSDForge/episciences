<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences_Auth;
use Episciences_Rating_Criterion;
use Episciences_Rating_Report;
use Episciences_User;
use PHPUnit\Framework\TestCase;
use Zend_Auth_Storage_NonPersistent;
use Zend_Controller_Front;
use Zend_Controller_Request_Http;
use Zend_Controller_Router_Rewrite;
use Zend_View;

/**
 * Delete button of a rating report attachment (partials/remove_report_file_attachment.phtml).
 */
final class RemoveReportFileAttachmentPartialTest extends TestCase
{
    private const DOCID = 42;
    private const REVIEWER_UID = 77;
    private const CRITERION_ID = 12;

    protected function setUp(): void
    {
        // the partial builds the delete URL with the router (url() view helper)
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if ($router instanceof Zend_Controller_Router_Rewrite && !$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        Zend_Controller_Front::getInstance()->setRequest(new Zend_Controller_Request_Http());

        Episciences_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
        $user = new Episciences_User();
        $user->setUid(self::REVIEWER_UID);
        $user->setRoles(['reviewer']);
        Episciences_Auth::setIdentity($user);
    }

    protected function tearDown(): void
    {
        Episciences_Auth::getInstance()->clearIdentity();
    }

    private function render(int $reportStatus): string
    {
        $report = new Episciences_Rating_Report();
        $report->setDocid(self::DOCID);
        $report->setUid(self::REVIEWER_UID);
        $report->setStatus($reportStatus);

        $criterion = new Episciences_Rating_Criterion();
        $criterion->setId(self::CRITERION_ID);
        $criterion->setAttachment('my report.pdf');

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->report = $report;
        $view->criterion = $criterion;
        $view->paper = null;

        return $view->render('partials/remove_report_file_attachment.phtml');
    }

    public function testDeleteUrlCarriesTheCriterionTheActionNeeds(): void
    {
        $html = html_entity_decode($this->render(Episciences_Rating_Report::STATUS_WIP), ENT_QUOTES);

        // URL given to submitPostWithCsrf(), as the browser reads it
        self::assertSame(1, preg_match('/submitPostWithCsrf\(("[^"]*")\)/', $html, $matches));
        self::assertSame(
            '/paper/deleteattachmentreport/docid/' . self::DOCID
            . '/uid/' . self::REVIEWER_UID
            . '/cid/' . self::CRITERION_ID
            . '/file/my+report.pdf', // router encoding (urlencode), decoded back to a space by the router
            json_decode($matches[1])
        );
    }

    public function testNoDeleteButtonOnceTheReportIsCompleted(): void
    {
        self::assertStringNotContainsString(
            'deleteattachmentreport',
            $this->render(Episciences_Rating_Report::STATUS_COMPLETED)
        );
    }
}
