<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences_Acl;
use Episciences_Paper;
use Episciences_Rating_Criterion;
use Episciences_Rating_Report;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;

/**
 * Criteria of the rating reports read by a secretary (Episciences_Paper::filterReportsByUserRole()): a co-author of
 * the paper only reads the public ones, whatever their roles.
 */
final class CoAuthorReportVisibilityTest extends ControllerTestCase
{
    private const int REVIEWER_UID = 7;

    /**
     * @return iterable<string, array{bool, list<string>}>
     */
    public static function readers(): iterable
    {
        yield 'secretary' => [false, [
            Episciences_Rating_Criterion::VISIBILITY_PUBLIC,
            Episciences_Rating_Criterion::VISIBILITY_CONTRIBUTOR,
            Episciences_Rating_Criterion::VISIBILITY_EDITORS,
        ]];
        yield 'secretary who is a co-author' => [true, [Episciences_Rating_Criterion::VISIBILITY_PUBLIC]];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('readers')]
    public function testVisibleCriteria(bool $isCoAuthor, array $expected): void
    {
        $this->givenJournal();
        $user = $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $paper = $this->getMockBuilder(Episciences_Paper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isCoAuthorOfAnyVersion', 'getUid'])
            ->getMock();
        $paper->method('isCoAuthorOfAnyVersion')->willReturn($isCoAuthor);
        $paper->method('getUid')->willReturn(99);

        $reports = $paper->filterReportsByUserRole([self::REVIEWER_UID => $this->report()], $user);

        $visibilities = array_map(
            static fn(Episciences_Rating_Criterion $criterion): string => (string)$criterion->getVisibility(),
            array_values((array)$reports[self::REVIEWER_UID]->getCriteria())
        );
        self::assertSame($expected, $visibilities);
    }

    private function report(): Episciences_Rating_Report
    {
        $criteria = [];
        foreach ([
            Episciences_Rating_Criterion::VISIBILITY_PUBLIC,
            Episciences_Rating_Criterion::VISIBILITY_CONTRIBUTOR,
            Episciences_Rating_Criterion::VISIBILITY_EDITORS,
        ] as $id => $visibility) {
            $criterion = $this->createMock(Episciences_Rating_Criterion::class);
            $criterion->method('getId')->willReturn($id);
            $criterion->method('isEmpty')->willReturn(false);
            $criterion->method('getVisibility')->willReturn($visibility);
            $criteria[$id] = $criterion;
        }

        $report = new Episciences_Rating_Report();
        $report->setUid(self::REVIEWER_UID);
        $report->setCriteria($criteria);

        return $report;
    }
}
