<?php

declare(strict_types=1);

namespace unit\library\Ccsd\Search\Solr;

use Ccsd_Search_Solr_Search;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SearchController;
use Solarium\QueryType\Select\Query\Query;

require_once APPLICATION_PATH . '/modules/journal/controllers/SearchController.php';

/**
 * Sorting fields and pagination bounds for Solr search queries.
 */
final class Ccsd_Search_Solr_SearchSortTest extends TestCase
{
    /**
     * @param list<string>|null $allowedFields
     * @return array{sorts: array<string, string>, parsed: ?string}
     */
    private function runSort(mixed $rawSort, ?array $allowedFields = null): array
    {
        $query = new Query();
        $search = new Ccsd_Search_Solr_Search();
        $search->setQuery($query);
        $search->setAllowedSortFields($allowedFields);
        $search->setRawSearchParams($rawSort === null ? [] : ['sort' => $rawSort]);
        $search->queryAddSort();

        return [
            'sorts' => $query->getSorts(),
            'parsed' => $search->getParsedSearchParamsbyKey('sort'),
        ];
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function allowedSortProvider(): iterable
    {
        yield 'score desc' => ['score desc', 'score', 'desc', 'score desc'];
        yield 'aut asc' => ['aut asc', 'aut', 'asc', 'aut asc'];
        yield 'aut desc' => ['aut desc', 'aut', 'desc', 'aut desc'];
        yield 'tit asc' => ['tit asc', 'tit', 'asc', 'tit asc'];
        yield 'date desc' => ['date desc', 'date', 'desc', 'date desc'];
        yield 'date defaults to asc' => ['date', 'date', 'asc', 'date asc'];
    }

    #[DataProvider('allowedSortProvider')]
    public function testQueryAddSortAcceptsAllowedFieldAndDirection(
        string $rawSort,
        string $expectedField,
        string $expectedDir,
        string $expectedParsed
    ): void {
        $result = $this->runSort($rawSort, SearchController::ALLOWED_SORT_FIELDS);

        self::assertSame([$expectedField => $expectedDir], $result['sorts']);
        self::assertSame($expectedParsed, $result['parsed']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function nonStringSortProvider(): iterable
    {
        yield 'array' => [['score desc']];
        yield 'empty array' => [[]];
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'whitespace' => ['   '];
        yield 'integer' => [123];
    }

    #[DataProvider('nonStringSortProvider')]
    public function testQueryAddSortIgnoresArrayAndNonStringValues(mixed $rawSort): void
    {
        $result = $this->runSort($rawSort, SearchController::ALLOWED_SORT_FIELDS);

        self::assertSame([], $result['sorts']);
        self::assertNull($result['parsed']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function disallowedSortProvider(): iterable
    {
        yield 'solr function expression' => ['docfreq(abstract_t,term) desc'];
        yield 'field outside allow-list' => ['other_field asc'];
        yield 'multiple clauses' => ['score desc, docid asc'];
        yield 'unknown direction' => ['score invalid'];
        yield 'punctuation in field' => ['score;drop asc'];
    }

    #[DataProvider('disallowedSortProvider')]
    public function testQueryAddSortRejectsSolrExpressionsAndFieldsOutsideAllowList(string $rawSort): void
    {
        $result = $this->runSort($rawSort, SearchController::ALLOWED_SORT_FIELDS);

        self::assertSame([], $result['sorts']);
        self::assertNull($result['parsed']);
    }

    public function testQueryAddSortWithoutAllowListStillRejectsNonIdentifierExpressions(): void
    {
        $disallowed = $this->runSort('docfreq(abstract_t,term) desc');
        self::assertSame([], $disallowed['sorts']);
        self::assertNull($disallowed['parsed']);

        $allowed = $this->runSort('docid desc');
        self::assertSame(['docid' => 'desc'], $allowed['sorts']);
        self::assertSame('docid desc', $allowed['parsed']);
    }

    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function clampPageProvider(): iterable
    {
        yield 'first page' => [1, 1];
        yield 'valid page' => [50, 50];
        yield 'zero' => [0, 1];
        yield 'negative' => [-5, 1];
        yield 'non-numeric' => ['abc', 1];
        yield 'array' => [['5'], 1];
        yield 'object' => [new \stdClass(), 1];
        yield 'far above limit' => [99999999, SearchController::MAX_PAGE];
        yield 'exact limit' => [SearchController::MAX_PAGE, SearchController::MAX_PAGE];
    }

    #[DataProvider('clampPageProvider')]
    public function testSearchControllerClampPageBoundsDeepPaginationAndNonScalars(mixed $rawPage, int $expected): void
    {
        self::assertSame($expected, SearchController::clampPage($rawPage));
    }
}
