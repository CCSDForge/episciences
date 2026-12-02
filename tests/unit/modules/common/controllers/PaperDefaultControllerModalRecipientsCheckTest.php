<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Episciences\Mail\RecipientListValidator;
use Episciences_Paper;
use Episciences_User;
use PaperDefaultController;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\support\RecordingDbAdapter;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

require_once APPLICATION_PATH . '/modules/common/controllers/PaperDefaultController.php';

/**
 * PaperDefaultController::otherRecipientsErrors(): the mails of the paper status modals get the checks of the
 * mailing form (number of recipients, anonymity of the reviewers).
 */
final class PaperDefaultControllerModalRecipientsCheckTest extends TestCase
{
    use SecurityLogCaptureTrait;

    private const RVID = 3;
    private const PAPERID = 90;

    private PaperDefaultController $controller;
    private RecordingDbAdapter $db;
    private ?Zend_Db_Adapter_Abstract $previousAdapter;

    protected function setUp(): void
    {
        $this->controller = (new ReflectionClass(PaperDefaultController::class))->newInstanceWithoutConstructor();
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->db = new RecordingDbAdapter();
        Zend_Db_Table_Abstract::setDefaultAdapter($this->db);
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
    }

    /**
     * @param list<string> $cc
     * @param list<string> $bcc
     */
    private function isRefused(string $to, array $cc, array $bcc = []): bool
    {
        return $this->errors($to, $cc, $bcc) !== [];
    }

    /**
     * @param list<string> $cc
     * @param list<string> $bcc
     * @return list<array{message: string, argument: string|int|null}>
     */
    private function errors(string $to, array $cc, array $bcc = [], ?PaperDefaultController $controller = null): array
    {
        $user = new Episciences_User();
        $user->setEmail($to);
        $paper = new Episciences_Paper();
        $paper->setRvid(self::RVID);
        $paper->setPaperid(self::PAPERID);
        $paper->setDocid(12);

        $method = new ReflectionMethod(PaperDefaultController::class, 'otherRecipientsErrors');

        return $method->invoke($controller ?? $this->controller, $user, $paper, $cc, $bcc);
    }

    private function givenAuthorAndReviewer(): void
    {
        $this->db
            ->respondTo('/u\.EMAIL IN/', [
                ['UID' => 1, 'EMAIL' => 'author@example.org'],
                ['UID' => 2, 'EMAIL' => 'reviewer@example.org'],
            ])
            ->respondTo('/SELECT `PAPERS`\.`UID` FROM `PAPERS`/', [['UID' => 1]])
            ->respondTo('/`a`\.`STATUS` FROM `USER_ASSIGNMENT`/', [['UID' => 2, 'ROLEID' => 'reviewer', 'STATUS' => 'active']]);
    }

    public function testNoOtherRecipientIsNotChecked(): void
    {
        self::assertFalse($this->isRefused('author@example.org', []));
        self::assertSame([], $this->db->selects());
    }

    public function testReviewerVisibleToTheAuthorIsRefused(): void
    {
        $this->givenAuthorAndReviewer();

        self::assertTrue($this->isRefused('author@example.org', ['Reviewer <reviewer@example.org>']));
    }

    public function testRefusalGivesTheReasonShownToTheSender(): void
    {
        $this->givenAuthorAndReviewer();

        $errors = $this->errors('author@example.org', ['Reviewer <reviewer@example.org>']);

        self::assertSame([RecipientListValidator::ERROR_ANONYMITY], array_column($errors, 'message'));
    }

    public function testReviewerInBccIsAccepted(): void
    {
        $this->givenAuthorAndReviewer();

        self::assertFalse($this->isRefused('author@example.org', [], ['reviewer@example.org']));
    }

    public function testAuthorInBccOfAMailToTheReviewerIsRefused(): void
    {
        $this->givenAuthorAndReviewer();

        self::assertTrue($this->isRefused('reviewer@example.org', [], ['author@example.org']));
    }

    public function testAnonymityRefusalIsLoggedWithoutTheAddresses(): void
    {
        $this->givenAuthorAndReviewer();

        $this->errors('author@example.org', ['reviewer@example.org']);

        self::assertSame(
            [['mail_recipients_refused', 'reviewer_anonymity', 12, self::PAPERID, true]],
            $this->loggedEvents('reason', 'docid', 'paperid', 'reviewers_named')
        );
        self::assertStringNotContainsString('example.org', json_encode($this->securityLogRecords()[0]->context, JSON_THROW_ON_ERROR));
    }

    public function testOtherRefusalsAreNotLoggedAsAnonymityRefusals(): void
    {
        $bcc = array_map(static fn(int $i): string => 'user' . $i . '@example.org', range(1, RecipientListValidator::MAX_TOTAL));

        $this->errors('author@example.org', [], $bcc);

        self::assertSame([], $this->loggedEvents());
    }

    public function testTooManyRecipientsAreRefused(): void
    {
        $bcc = array_map(static fn(int $i): string => 'user' . $i . '@example.org', range(1, RecipientListValidator::MAX_TOTAL));

        self::assertTrue($this->isRefused('author@example.org', [], $bcc));
    }

    public function testInvalidAddressesAreSkippedNotRefused(): void
    {
        self::assertFalse($this->isRefused('author@example.org', ['not an address', 'editor@example.org']));
    }

    public function testRefusalDoesNotNameTheReviewersToACopyEditor(): void
    {
        $this->givenAuthorAndReviewer();
        $copyEditorController = (new ReflectionClass(CopyEditorPaperDefaultController::class))->newInstanceWithoutConstructor();

        $errors = $this->errors('author@example.org', ['reviewer@example.org'], [], $copyEditorController);

        self::assertSame([RecipientListValidator::ERROR_ANONYMITY_UNDISCLOSED], array_column($errors, 'message'));
        self::assertSame([['mail_recipients_refused', false]], $this->loggedEvents('reviewers_named'));
    }
}

/**
 * Sender who may not know the reviewers of the paper (copy editor)
 */
final class CopyEditorPaperDefaultController extends PaperDefaultController
{
    protected function senderMayKnowReviewers(Episciences_Paper $paper): bool
    {
        return false;
    }
}
