<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences\AppRegistry;
use Episciences\Hal\HalTeiSource;
use Episciences\Http\PositiveId;
use Episciences\ReviewReport\Hal\ArticleTeiReader;
use Episciences\ReviewReport\Hal\Language;
use Episciences_Hal_TeiCacheManager;
use Episciences_Paper;
use Episciences_Paper_Authors_Repository;
use Episciences_Repositories;
use JsonException;
use Psr\Cache\InvalidArgumentException;

/**
 * Metadata of a paper, to start those of its review report: read from HAL for a HAL paper, from Episciences for
 * the other repositories or when HAL does not answer
 */
final class PaperMetadataProvider
{
    private const int MAX_TEXT_LENGTH = 20000;

    /**
     * @param string $defaultDomain HAL domain chosen by the journal, used when the paper has none
     */
    public function forPaper(Episciences_Paper $paper, string $defaultDomain): ReportMetadata
    {
        $metadata = $this->fromHal($paper) ?? $this->fromEpisciences($paper);

        if ($metadata->domains === [] && HalDomain::isValid($defaultDomain)) {
            return $metadata->with($metadata->authors, [$defaultDomain], $metadata->language, $metadata->licence);
        }

        return $metadata;
    }

    private function fromHal(Episciences_Paper $paper): ?ReportMetadata
    {
        if (!Episciences_Repositories::isFromHalRepository((int)$paper->getRepoid())) {
            return null;
        }

        $source = HalTeiSource::ofPaper($paper);

        try {
            Episciences_Hal_TeiCacheManager::refresh($source);

            return ArticleTeiReader::read(Episciences_Hal_TeiCacheManager::getFromCache($source));
        } catch (InvalidArgumentException $e) {
            AppRegistry::getMonoLogger()?->warning('Review report: HAL record not read', ['exception' => $e]);

            return null;
        }
    }

    private function fromEpisciences(Episciences_Paper $paper): ReportMetadata
    {
        $languages = $paper->getMetadata('language');
        $language = Language::normalize(is_array($languages) ? reset($languages) : $languages);
        $title = $paper->getTitle($language, true);

        return new ReportMetadata(
            Text::clean($title, self::MAX_TEXT_LENGTH),
            $language,
            $language,
            $this->authors((int)$paper->getPaperid(), PositiveId::from($paper->getDocid())),
            [],
            abstracts: $this->abstracts($paper, $language)
        );
    }

    /**
     * @return list<array{language: string, text: string}>
     */
    private function abstracts(Episciences_Paper $paper, string $language): array
    {
        $text = Text::clean(strip_tags($paper->getAbstract($language, true)), self::MAX_TEXT_LENGTH);

        return $text === '' ? [] : [['language' => $language, 'text' => $text]];
    }

    /**
     * @return list<ReportAuthor>
     */
    private function authors(int $paperId, ?int $docId): array
    {
        try {
            $rows = Episciences_Paper_Authors_Repository::getDecodedAuthors($paperId, $docId);
        } catch (JsonException $e) {
            AppRegistry::getMonoLogger()?->warning('Review report: authors not read', ['paperid' => $paperId, 'exception' => $e]);
            $rows = [];
        }

        $authors = array_map(self::author(...), array_values($rows));

        return array_values(array_filter($authors));
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function author(array $row): ?ReportAuthor
    {
        $affiliations = is_array($row['affiliation'] ?? null) ? $row['affiliation'] : [];

        return ReportAuthor::tryFrom([
            'given' => $row['given'] ?? '',
            'family' => $row['family'] ?? $row['fullname'] ?? '',
            'role' => AuthorRole::Author->value,
            'orcid' => $row['orcid'] ?? null,
            'affiliations' => array_map(self::affiliation(...), array_values($affiliations)),
        ]);
    }

    /**
     * @return array{name: mixed, ror: mixed}|null
     */
    private static function affiliation(mixed $affiliation): ?array
    {
        if (!is_array($affiliation)) {
            return null;
        }

        $ror = null;

        foreach (is_array($affiliation['id'] ?? null) ? $affiliation['id'] : [] as $identifier) {
            if (is_array($identifier) && ($identifier['id-type'] ?? null) === 'ROR') {
                $ror = $identifier['id'] ?? null;
            }
        }

        return ['name' => $affiliation['name'] ?? '', 'ror' => $ror];
    }
}
