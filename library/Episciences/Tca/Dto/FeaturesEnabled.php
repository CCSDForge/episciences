<?php

declare(strict_types=1);

namespace Episciences\Tca\Dto;

use Episciences\Tca\Request\SimilarityRequest;

/**
 * What the license of the tenant covers: response of GET /features-enabled (spec §4.3).
 *
 * Turnitin silently ignores the repositories and exclusions a license does not cover instead of rejecting the request,
 * so the integration checks its settings against this list and warns about anything unsupported.
 */
final readonly class FeaturesEnabled
{
    /**
     * @param list<string> $searchRepositories licensed repositories, e.g. INTERNET, CROSSREF
     * @param array<string, bool> $viewSettings licensed exclusion options, e.g. ['exclude_preprints' => true]
     * @param list<string> $accessOptions e.g. CORE_API, NATIVE
     * @param array<array-key, mixed> $raw decoded body, kept for the cache and the health command
     */
    public function __construct(
        public array $searchRepositories,
        public array $viewSettings,
        public bool $requireEula,
        public ?string $productName,
        public array $accessOptions,
        public array $raw
    ) {
    }

    public static function fromPayload(Payload $payload): self
    {
        $similarity = $payload->object('similarity');
        $viewSettings = [];

        foreach ($similarity->object('view_settings')->toArray() as $name => $enabled) {
            if (is_string($name) && is_bool($enabled)) {
                $viewSettings[$name] = $enabled;
            }
        }

        return new self(
            $similarity->object('generation_settings')->stringList('search_repositories'),
            $viewSettings,
            // A missing flag is read as "EULA required": the safe answer, reported by the health command
            $payload->object('tenant')->optionalBool('require_eula') ?? true,
            $payload->optionalString('product_name'),
            $payload->stringList('access_options'),
            $payload->toArray()
        );
    }

    public function supportsRepository(string $repository): bool
    {
        return in_array($repository, $this->searchRepositories, true);
    }

    /** True when the license covers the exclusion option, e.g. "exclude_preprints". */
    public function supportsViewSetting(string $name): bool
    {
        return $this->viewSettings[$name] ?? false;
    }

    /**
     * Options of the request that the license does not cover, e.g. ["repository CROSSREF", "exclude_preprints"].
     *
     * @return list<string>
     */
    public function unsupportedOptions(SimilarityRequest $request): array
    {
        $unsupported = [];

        foreach ($request->searchRepositories as $repository) {
            if (!$this->supportsRepository($repository)) {
                $unsupported[] = 'repository ' . $repository;
            }
        }

        foreach ($request->viewSettings->requestedOptions() as $option) {
            if (!$this->supportsViewSetting($option)) {
                $unsupported[] = $option;
            }
        }

        return $unsupported;
    }
}
