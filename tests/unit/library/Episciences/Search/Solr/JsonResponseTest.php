<?php

declare(strict_types=1);

namespace unit\library\Episciences\Search\Solr;

use Episciences\Search\Solr\JsonResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonResponseTest extends TestCase
{
    public function testAnAnswerIsDecodedAsArrays(): void
    {
        $response = '{"response":{"numFound":1,"docs":[{"docid":42}]},"facet_counts":{"facet_fields":{"list":{"Lovelace, Ada":2}}}}';

        self::assertSame(
            [
                'response' => ['numFound' => 1, 'docs' => [['docid' => 42]]],
                'facet_counts' => ['facet_fields' => ['list' => ['Lovelace, Ada' => 2]]],
            ],
            JsonResponse::decode($response)
        );
    }

    /**
     * @return array<string, array{string|bool|null}>
     */
    public static function invalidResponseProvider(): array
    {
        return [
            'no answer' => [false],
            'null' => [null],
            'empty' => [''],
            'HTML error page' => ['<html><body>Error</body></html>'],
            'not an array' => ['"text"'],
            'former format' => [serialize(['response' => []])],
        ];
    }

    #[DataProvider('invalidResponseProvider')]
    public function testAnInvalidAnswerIsEmpty(string|bool|null $response): void
    {
        self::assertSame([], JsonResponse::decode($response));
    }

    /**
     * Solr gives the facets as a flat list by default.
     */
    public function testTheFacetsAreRequestedAsAMap(): void
    {
        parse_str(strtr(JsonResponse::QUERY_PARAMETERS, '.', '-'), $parameters);

        self::assertSame(['wt' => 'json', 'json-nl' => 'map'], $parameters);
    }
}
