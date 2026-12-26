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
 * reviewersstats/detail takes a reviewer (one of their assignments) from the URL: the assignment of another
 * journal, or of a reviewer the viewer may not see, must look exactly like an unknown one.
 */
final class ReviewersstatsControllerJournalScopeTest extends ControllerTestCase
{
    private const int FOREIGN_RVID = RVID + 1;
    private const int UNKNOWN_ID = 999991;
    private const int FOREIGN_ID = 888881;
    private const int HIDDEN_ID = 888882;
    private const string EMAIL = 'hidden.reviewer@example.org';

    protected function setUp(): void
    {
        self::loadController('journal', 'ReviewersstatsController');
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        // The foreign assignment is found only when its own journal is asked for; the hidden one belongs to this
        // journal, but no row of the reviewer is visible (period, assigned papers, conflicts of interest)
        $this->db->respondTo('/AS reviewer_email/', static function (string $sql, array $bind): array {
            $isScopedToThisJournal = str_contains($sql, 'ua.RVID = :rvid') && $bind['rvid'] !== self::FOREIGN_RVID;
            $isFound = $bind['assignment_id'] === self::HIDDEN_ID
                || ($bind['assignment_id'] === self::FOREIGN_ID && !$isScopedToThisJournal);

            return $isFound ? [['uid' => '5', 'tmp_user' => '0', 'reviewer_email' => self::EMAIL]] : [];
        });
    }

    /**
     * @param array<string, string> $query
     */
    private function detail(array $query): DispatchResult
    {
        return $this->dispatch(ReviewersstatsController::class, 'detail', $this->getRequest($query));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function assignmentsNotToReveal(): iterable
    {
        yield 'another journal' => [self::FOREIGN_ID];
        yield 'reviewer the viewer may not see' => [self::HIDDEN_ID];
    }

    #[DataProvider('assignmentsNotToReveal')]
    public function testAReviewerNotVisibleLooksLikeAnUnknownOne(int $assignmentId): void
    {
        $unknownResult = $this->detail(['assignment' => (string)self::UNKNOWN_ID]);
        $result = $this->detail(['assignment' => (string)$assignmentId]);

        self::assertSame(404, $unknownResult->statusCode());
        self::assertSame(404, $result->statusCode());
        $view = $result->view;
        self::assertInstanceOf(Zend_View::class, $view);
        self::assertSame([], $view->rows);
        self::assertNull($view->reviewerProfile);
        self::assertSame($unknownResult->view?->reviewerName, $view->reviewerName);
        self::assertNotSame('', $view->reviewerName);
        self::assertStringNotContainsString('@', $view->reviewerName);
    }

    public function testDetailQueriesAreBoundToTheCurrentJournal(): void
    {
        $this->detail(['assignment' => (string)self::HIDDEN_ID, 'rvid' => (string)self::FOREIGN_RVID]);

        $queries = array_values(array_filter(
            $this->db->queries(),
            static fn(array $query): bool => preg_match('/AS (assignment_status|reviewer_email)/', $query['sql']) === 1
        ));

        self::assertCount(2, $queries);
        foreach ($queries as $query) {
            self::assertStringContainsString('ua.RVID = :rvid', $query['sql']);
            self::assertSame((int)RVID, $query['bind']['rvid']);
            self::assertSame(self::UID, $query['bind']['viewer_uid'], 'both apply the scope of the viewer');
        }
    }
}
