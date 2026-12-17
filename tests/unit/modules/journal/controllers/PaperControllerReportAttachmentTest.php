<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Acl;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;

/**
 * Behavioral tests for PaperController::deleteattachmentreportAction():
 * POST + CSRF request guard and file-name validation against path traversal.
 */
final class PaperControllerReportAttachmentTest extends ControllerTestCase
{
    private const DOCID = 42;
    private const REVIEWER_UID = 77;

    protected function setUp(): void
    {
        self::loadController('journal', 'PaperController');
        Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();
        $this->logInAs([Episciences_Acl::ROLE_REVIEWER], self::REVIEWER_UID);
    }

    public function testGetRequestIsRejectedWithMethodNotAllowed(): void
    {
        $request = $this->getRequest([], [
            'docid' => (string)self::DOCID,
            'uid' => (string)self::REVIEWER_UID,
            'cid' => 'item_1',
            'file' => 'report.pdf',
        ]);

        $result = $this->dispatch(\PaperController::class, 'deleteattachmentreport', $request);

        self::assertSame(405, $result->statusCode());
        self::assertSame([], $this->db->selects());
    }

    public function testPostWithoutTokenIsRejectedWithForbidden(): void
    {
        $this->requestToken();

        $request = $this->postRequest([], false, [
            'docid' => (string)self::DOCID,
            'uid' => (string)self::REVIEWER_UID,
            'cid' => 'item_1',
            'file' => 'report.pdf',
        ]);

        $result = $this->dispatch(\PaperController::class, 'deleteattachmentreport', $request);

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->selects());
    }

    public function testPostWithInvalidTokenIsRejectedWithForbidden(): void
    {
        $this->requestToken();

        $request = $this->postRequest(['csrf_token' => 'invalid-token'], false, [
            'docid' => (string)self::DOCID,
            'uid' => (string)self::REVIEWER_UID,
            'cid' => 'item_1',
            'file' => 'report.pdf',
        ]);

        $result = $this->dispatch(\PaperController::class, 'deleteattachmentreport', $request);

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->selects());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedFileNames(): iterable
    {
        yield 'parent traversal with forward slash' => ['../report.pdf'];
        yield 'subdirectory with forward slash' => ['sub/report.pdf'];
        yield 'parent traversal with backslash' => ['..\\report.pdf'];
        yield 'embedded newline' => ["a\nb.pdf"];
        yield 'empty file name' => [''];
        yield 'file name with space' => ['report .pdf'];
    }

    #[DataProvider('rejectedFileNames')]
    public function testInvalidFileNameShortCircuitsBeforeLoadingPaper(string $fileName): void
    {
        $request = $this->postRequest([], true, [
            'docid' => (string)self::DOCID,
            'uid' => (string)self::REVIEWER_UID,
            'cid' => 'item_1',
            'file' => $fileName,
        ]);

        $result = $this->dispatch(\PaperController::class, 'deleteattachmentreport', $request);

        self::assertSame(302, $result->statusCode());
        self::assertSame([], $this->db->selects(), 'Invalid file name must return before querying PAPERS');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedFileNames(): iterable
    {
        yield 'plain pdf' => ['report.pdf'];
        yield 'underscores and dashes' => ['criterion_1-final.txt'];
        yield 'multiple dots' => ['a.b.c'];
        yield 'mixed case' => ['Rapport-2024_v2.PDF'];
    }

    #[DataProvider('acceptedFileNames')]
    public function testValidFileNamePassesValidationAndLoadsPaper(string $fileName): void
    {
        $request = $this->postRequest([], true, [
            'docid' => (string)self::DOCID,
            'uid' => (string)self::REVIEWER_UID,
            'cid' => 'item_1',
            'file' => $fileName,
        ]);

        $result = $this->dispatch(\PaperController::class, 'deleteattachmentreport', $request);

        self::assertSame(302, $result->statusCode());
        self::assertNotEmpty($this->db->selects(), 'Valid file name must reach paper lookup');
    }
}
