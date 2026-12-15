<?php
declare(strict_types=1);

namespace unit\library\Episciences\Paper\Citations;

use Episciences\Paper\Citations\CitingWorkType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CitingWorkTypeTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function works(): array
    {
        $conference = ['source' => ['type' => 'conference']];
        $journal    = ['source' => ['type' => 'journal']];

        return [
            'type_crossref of cached metadata wins' => [['type_crossref' => 'proceedings-article', 'type' => 'article'], 'proceedings-article'],
            'article in a conference source'        => [['type' => 'article', 'primary_location' => $conference], 'proceedings-article'],
            'article in a journal'                  => [['type' => 'article', 'primary_location' => $journal], 'journal-article'],
            'article without source'                => [['type' => 'article', 'primary_location' => ['source' => null]], 'journal-article'],
            'book chapter'                          => [['type' => 'book-chapter', 'primary_location' => $conference], 'book-chapter'],
            'preprint'                              => [['type' => 'preprint'], 'posted-content'],
            'unknown OpenAlex type'                 => [['type' => 'paratext'], ''],
            'no type'                               => [['title' => 'T'], ''],
            'type that is not a string'             => [['type' => ['article']], ''],
        ];
    }

    /**
     * @param array<string, mixed> $openAlex
     */
    #[DataProvider('works')]
    public function testFromOpenAlex(array $openAlex, string $expected): void
    {
        $this->assertSame($expected, CitingWorkType::fromOpenAlex($openAlex));
    }
}
