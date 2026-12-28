<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Acl;
use PHPUnit\Framework\Attributes\DataProvider;
use ReviewersstatsController;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_View;

/**
 * reviewersstats/detail for a reviewer the viewer may see: identity of the reviewer and rows given to the page.
 */
final class ReviewersstatsControllerDetailTest extends ControllerTestCase
{
    private const int REVIEWER_UID = 777771;
    private const int TMP_ID = 777772;
    private const string EMAIL = 'ada.lovelace@example.org';

    protected function setUp(): void
    {
        self::loadController('journal', 'ReviewersstatsController');
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    /**
     * @return array<string, string|null>
     */
    private static function row(int $uid, bool $isTmpUser): array
    {
        return [
            'assignment_id' => (string)$uid, 'docid' => '1', 'uid' => (string)$uid, 'tmp_user' => $isTmpUser ? '1' : '0',
            'assignment_status' => 'active', 'assignment_date' => '2026-01-01 00:00:00', 'deadline' => null,
            'invitation_status' => null, 'sending_date' => null, 'answer' => null, 'answer_date' => null,
            'review_status' => null, 'review_update_date' => null,
        ];
    }

    /**
     * @param list<array<string, string|null>> $rows
     * @param array<string, string> $query
     */
    private function detail(array $rows, array $query = ['assignment' => '31']): DispatchResult
    {
        $this->db->respondTo('/AS reviewer_email/', [['uid' => $rows[0]['uid'], 'tmp_user' => $rows[0]['tmp_user'], 'reviewer_email' => self::EMAIL]]);
        $this->db->respondTo('/AS assignment_status/', $rows);

        return $this->dispatch(ReviewersstatsController::class, 'detail', $this->getRequest($query));
    }

    private function givenRegisteredAccount(): void
    {
        $this->db->respondTo('/FROM `' . T_USERS . '`.*' . self::REVIEWER_UID . '/s', [[
            'UID' => (string)self::REVIEWER_UID, 'uuid' => '00000000-0000-4000-8000-000000777771', 'SCREEN_NAME' => 'Ada Lovelace', 'EMAIL' => self::EMAIL,
            'FIRSTNAME' => 'Ada', 'LASTNAME' => 'Lovelace', 'LANGUEID' => 'en',
            'REGISTRATION_DATE' => '2020-01-01 00:00:00', 'MODIFICATION_DATE' => '2020-01-01 00:00:00',
        ]]);
    }

    private function givenTemporaryAccount(): void
    {
        $this->db->respondTo('/FROM `' . T_TMP_USER . '`/', [[
            'ID' => (string)self::TMP_ID, 'EMAIL' => self::EMAIL, 'FIRSTNAME' => 'Augusta', 'LASTNAME' => 'King', 'LANG' => 'en',
        ]]);
    }

    public function testTheRegisteredAccountGivesTheIdentity(): void
    {
        // The same person, first invited without account
        $this->givenRegisteredAccount();
        $this->givenTemporaryAccount();

        $result = $this->detail([self::row(self::TMP_ID, true), self::row(self::REVIEWER_UID, false)]);

        self::assertSame(200, $result->statusCode());
        self::assertInstanceOf(Zend_View::class, $result->view);
        self::assertSame('Ada Lovelace', $result->view->reviewerName);
        self::assertCount(2, $result->view->rows);
    }

    public function testAReviewerInvitedWithoutAccountIsNamedAfterTheInvitation(): void
    {
        $this->givenTemporaryAccount();

        $view = $this->detail([self::row(self::TMP_ID, true)])->view;

        self::assertInstanceOf(Zend_View::class, $view);
        self::assertSame('Augusta King', $view->reviewerName);
    }

    public function testADeletedAccountHasNoProfile(): void
    {
        $result = $this->detail([self::row(self::REVIEWER_UID + 10, false)]);

        self::assertSame(200, $result->statusCode());
        self::assertInstanceOf(Zend_View::class, $result->view);
        self::assertNull($result->view->reviewerProfile);
        self::assertNotSame('', $result->view->reviewerName);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function missingIdentities(): iterable
    {
        yield 'nothing' => [[]];
        yield 'zero' => [['assignment' => '0']];
        yield 'negative' => [['assignment' => '-5']];
        yield 'array' => [['assignment' => ['5']]];
        yield 'e-mail' => [['email' => self::EMAIL]];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('missingIdentities')]
    public function testWithoutReviewerTheListIsShown(array $query): void
    {
        $result = $this->dispatch(ReviewersstatsController::class, 'detail', $this->getRequest($query));

        self::assertSame(PREFIX_URL . 'reviewersstats/', $result->redirectUrl());
    }
}
