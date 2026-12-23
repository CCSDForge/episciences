<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Episciences_Repositories;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use ReflectionProperty;

/**
 * Declares HAL and arXiv whatever the metadata_sources table holds: it is empty on CI
 */
trait WithHalRepository
{
    private mixed $previousRepositories = [];

    #[Before]
    protected function declareHalRepository(): void
    {
        $property = new ReflectionProperty(Episciences_Repositories::class, '_repositories');
        $this->previousRepositories = $property->getValue();
        $property->setValue(null, [
            (int)Episciences_Repositories::HAL_REPO_ID => self::repository('HAL', [
                'id' => Episciences_Repositories::HAL_REPO_ID,
                'identifier' => 'oai:HAL:%%IDv%%VERSION',
                'base_url' => 'https://api.archives-ouvertes.fr/oai/hal/',
                'doc_url' => 'https://hal.science/%%IDv%%VERSION',
                'paper_url' => 'https://hal.science/%%IDv%%VERSION/document',
            ]),
            (int)Episciences_Repositories::ARXIV_REPO_ID => self::repository('arXiv', ['id' => Episciences_Repositories::ARXIV_REPO_ID]),
        ]);
    }

    #[After]
    protected function restoreRepositories(): void
    {
        (new ReflectionProperty(Episciences_Repositories::class, '_repositories'))->setValue(null, $this->previousRepositories);
    }

    /**
     * @param array<string, string> $values
     * @return array<string, string>
     */
    private static function repository(string $name, array $values): array
    {
        return $values + [
            'name' => $name, 'type' => Episciences_Repositories::TYPE_PAPERS_REPOSITORY, 'status' => '1', 'identifier' => '',
            'base_url' => '', 'doi_prefix' => '', 'api_url' => '', 'doc_url' => '', 'paper_url' => '',
        ];
    }
}
