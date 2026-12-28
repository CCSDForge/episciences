<?php

declare(strict_types=1);

namespace Episciences\Search\Solr;

/**
 * Format of the answers of Solr to the queries sent without Solarium.
 */
final class JsonResponse
{
    /**
     * Query parameters asking for this format. json.nl=map: the facets are given as value => count,
     * not as a flat list of values and counts.
     */
    public const string QUERY_PARAMETERS = 'wt=json&json.nl=map';

    /**
     * @return array<mixed> empty when there is no valid answer
     */
    public static function decode(string|bool|null $response): array
    {
        $decoded = is_string($response) ? json_decode($response, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
