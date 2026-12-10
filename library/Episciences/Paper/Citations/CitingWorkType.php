<?php
declare(strict_types=1);

namespace Episciences\Paper\Citations;

/**
 * Crossref type ("journal-article", "proceedings-article", "book-chapter"...) of a citing work,
 * from its OpenAlex metadata. No I/O.
 *
 * OpenAlex no longer returns "type_crossref": the type is derived from the OpenAlex "type" and,
 * for articles, from the type of the source of the primary location (a conference source means
 * a proceedings article). "type_crossref" is still read first, for metadata cached before.
 */
final class CitingWorkType
{
    public const string JOURNAL_ARTICLE = 'journal-article';
    public const string PROCEEDINGS_ARTICLE = 'proceedings-article';
    public const string BOOK_CHAPTER = 'book-chapter';
    public const string POSTED_CONTENT = 'posted-content';

    /** OpenAlex type => Crossref type, for the types that need no source to be told apart. */
    private const array CROSSREF_TYPE_BY_OPENALEX_TYPE = [
        'book-chapter' => self::BOOK_CHAPTER,
        'preprint'     => self::POSTED_CONTENT,
        'book'         => 'book',
        'dissertation' => 'dissertation',
        'dataset'      => 'dataset',
        'report'       => 'report',
        'standard'     => 'standard',
        'peer-review'  => 'peer-review',
    ];

    /** OpenAlex types of articles: the source type tells a journal article from a proceedings one. */
    private const array ARTICLE_OPENALEX_TYPES = ['article', 'review', 'letter', 'editorial', 'erratum'];

    /**
     * @param array<mixed> $openAlex decoded OpenAlex metadata of a work
     * @return string Crossref type, '' when unknown
     */
    public static function fromOpenAlex(array $openAlex): string
    {
        $typeCrossref = $openAlex['type_crossref'] ?? null;
        if (is_string($typeCrossref) && $typeCrossref !== '') {
            return $typeCrossref;
        }

        $type = $openAlex['type'] ?? null;
        if (!is_string($type)) {
            return '';
        }

        if (in_array($type, self::ARTICLE_OPENALEX_TYPES, true)) {
            return self::sourceType($openAlex) === 'conference' ? self::PROCEEDINGS_ARTICLE : self::JOURNAL_ARTICLE;
        }

        return self::CROSSREF_TYPE_BY_OPENALEX_TYPE[$type] ?? '';
    }

    /**
     * @param array<mixed> $openAlex
     */
    private static function sourceType(array $openAlex): string
    {
        $location = $openAlex['primary_location'] ?? null;
        $source   = is_array($location) ? ($location['source'] ?? null) : null;
        $type     = is_array($source) ? ($source['type'] ?? null) : null;

        return is_string($type) ? $type : '';
    }
}
