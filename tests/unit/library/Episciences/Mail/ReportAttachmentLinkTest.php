<?php

declare(strict_types=1);

namespace unit\library\Episciences\Mail;

use DOMDocument;
use Episciences_Rating_Criterion;
use Episciences_Rating_Report;
use PHPUnit\Framework\TestCase;
use Zend_View;

/**
 * Link to the file of a review report, in the view that renders the report for the mails
 */
final class ReportAttachmentLinkTest extends TestCase
{
    /**
     * The link does not depend on the Host header of the request that sends the mail
     */
    public function testTheAttachmentLinkOfAReportUsesTheUrlOfTheJournal(): void
    {
        $criterion = new Episciences_Rating_Criterion([
            'id' => 1,
            'type' => Episciences_Rating_Criterion::TYPE_CRITERION,
            'labels' => ['en' => 'Opinion'],
            'attachment_setting' => true,
        ]);
        $criterion->setAttachment('a"b&c.pdf');
        $report = new Episciences_Rating_Report();
        $report->setId(7);
        $report->setDocid(42);
        $report->setCriteria([$criterion]);

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
        $view->assign(['report' => $report, 'locale' => 'en']);

        $server = $_SERVER;
        $_SERVER['HTTP_HOST'] = 'other-host.example.org';
        try {
            $rendered = $view->render('partials/paper_report_mail_version.phtml');
        } finally {
            $_SERVER = $server;
        }

        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8"><body>' . $rendered . '</body>', LIBXML_NOERROR);
        $links = $dom->getElementsByTagName('a');

        self::assertCount(1, $links);
        self::assertSame(
            rtrim(APPLICATION_URL, '/') . '/42/report/7/a"b&c.pdf',
            $links->item(0)?->getAttribute('href')
        );
    }
}
