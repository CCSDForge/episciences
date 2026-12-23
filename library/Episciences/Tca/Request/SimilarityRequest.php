<?php

declare(strict_types=1);

namespace Episciences\Tca\Request;

use InvalidArgumentException;

/**
 * Body of PUT /submissions/{id}/similarity (spec §4.5.1).
 *
 * - search_repositories: every licensed repository is sent (certification question 8); the list is filtered at run
 *   time against features-enabled by FeatureDiscovery::adapt().
 * - submission_auto_excludes: the submissions of the previous versions of the same paper (same PAPERID, lower DOCID).
 * - auto_exclude_self_matching_scope NONE: GROUP_CONTEXT would hide a real overlap with another paper of the same
 *   journal; the previous versions are excluded precisely through submission_auto_excludes instead.
 */
final readonly class SimilarityRequest
{
    /** @var list<string> */
    public const array ALL_REPOSITORIES = ['INTERNET', 'PUBLICATION', 'CROSSREF', 'CROSSREF_POSTED_CONTENT', 'SUBMITTED_WORK'];
    public const int MAX_AUTO_EXCLUDES = 10_000;
    public const string SELF_MATCHING_SCOPE = 'NONE';
    public const string PRIORITY = 'HIGH';

    /**
     * @param list<string> $searchRepositories
     * @param list<string> $submissionAutoExcludes Turnitin submission ids to exclude from the matches
     * @param bool $addToIndex journal setting (Lot 2), false by default during peer review
     */
    public function __construct(
        public array $searchRepositories = self::ALL_REPOSITORIES,
        public array $submissionAutoExcludes = [],
        public bool $addToIndex = false,
        public ViewSettings $viewSettings = new ViewSettings()
    ) {
        if ($searchRepositories === []) {
            throw new InvalidArgumentException('At least one search repository is required.');
        }

        if (count($submissionAutoExcludes) > self::MAX_AUTO_EXCLUDES) {
            throw new InvalidArgumentException(sprintf('At most %d submissions can be auto-excluded.', self::MAX_AUTO_EXCLUDES));
        }
    }

    /** @param list<string> $searchRepositories */
    public function withRepositories(array $searchRepositories): self
    {
        return new self($searchRepositories, $this->submissionAutoExcludes, $this->addToIndex, $this->viewSettings);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $generationSettings = [
            'search_repositories' => $this->searchRepositories,
            'auto_exclude_self_matching_scope' => self::SELF_MATCHING_SCOPE,
            'priority' => self::PRIORITY,
        ];

        if ($this->submissionAutoExcludes !== []) {
            $generationSettings['submission_auto_excludes'] = array_values(array_unique($this->submissionAutoExcludes));
        }

        return [
            'indexing_settings' => ['add_to_index' => $this->addToIndex],
            'generation_settings' => $generationSettings,
            'view_settings' => $this->viewSettings->toArray(),
        ];
    }
}
