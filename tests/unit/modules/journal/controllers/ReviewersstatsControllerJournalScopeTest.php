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
 * reviewersstats/detail takes a reviewer (uid or e-mail) from the URL: a reviewer who only works
 * for another journal must look exactly like an unknown one.
 */
final class ReviewersstatsControllerJournalScopeTest extends ControllerTestCase
{
    private const int FOREIGN_RVID = RVID + 1;
    private const int UNKNOWN_UID = 999991;
    private const int FOREIGN_UID = 888881;
    private const string FOREIGN_EMAIL = 'foreign.reviewer@example.org';

    protected function setUp(): void
    {
        self::loadController('journal', 'ReviewersstatsController');
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        // The assignments of the foreign reviewer, answered only when their own journal is asked for
        $this->db->respondTo('/AS assignment_status/', static function (string $sql, array $bind): array {
            $isForeignReviewer = ($bind['uid'] ?? null) === self::FOREIGN_UID
                || ($bind['email'] ?? null) === self::FOREIGN_EMAIL;
            $isScopedToThisJournal = str_contains($sql, 'ua.RVID = :rvid') && $bind['rvid'] !== self::FOREIGN_RVID;

            return $isForeignReviewer && !$isScopedToThisJournal ? [[
                'docid' => '1', 'uid' => (string)self::FOREIGN_UID, 'tmp_user' => '0',
                'assignment_status' => 'active', 'assignment_date' => '2026-01-01 00:00:00', 'deadline' => null,
                'invitation_status' => null, 'sending_date' => null, 'answer' => null, 'answer_date' => null,
                'review_status' => null, 'review_update_date' => null,
            ]] : [];
        });
    }

    /**
     * @param array<string, string> $identity
     */
    private function detail(array $identity): DispatchResult
    {
        return $this->dispatch(ReviewersstatsController::class, 'detail', $this->getRequest($identity));
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     */
    public static function identities(): iterable
    {
        yield 'by uid' => [['uid' => (string)self::UNKNOWN_UID], ['uid' => (string)self::FOREIGN_UID]];
        yield 'by e-mail' => [['email' => 'unknown@example.org'], ['email' => self::FOREIGN_EMAIL]];
    }

    /**
     * @param array<string, string> $unknown
     * @param array<string, string> $foreign
     */
    #[DataProvider('identities')]
    public function testReviewerOfAnotherJournalLooksLikeAnUnknownOne(array $unknown, array $foreign): void
    {
        $unknownResult = $this->detail($unknown);
        $foreignResult = $this->detail($foreign);

        self::assertSame(404, $unknownResult->statusCode());
        self::assertSame(404, $foreignResult->statusCode());
        self::assertSame($unknownResult->redirectUrl(), $foreignResult->redirectUrl());
        $view = $foreignResult->view;
        self::assertInstanceOf(Zend_View::class, $view);
        self::assertSame([], $view->rows);
        self::assertNull($view->reviewerProfile);
        self::assertSame($unknownResult->view?->reviewerName, $view->reviewerName);
        self::assertNotSame('', $view->reviewerName);
        self::assertStringNotContainsString('@', $view->reviewerName);
    }

    public function testDetailQueryIsBoundToTheCurrentJournal(): void
    {
        $this->detail(['uid' => (string)self::FOREIGN_UID, 'rvid' => (string)self::FOREIGN_RVID]);

        $detailQueries = array_values(array_filter(
            $this->db->queries(),
            static fn(array $query): bool => str_contains($query['sql'], 'AS assignment_status')
        ));

        self::assertCount(1, $detailQueries);
        self::assertStringContainsString('ua.RVID = :rvid', $detailQueries[0]['sql']);
        self::assertSame((int)RVID, $detailQueries[0]['bind']['rvid']);
    }
}
