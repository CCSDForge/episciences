<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Valid answers of the deposit form
 */
final readonly class DepositForm
{
    /**
     * @param list<ReportAuthor> $authors
     * @param list<string> $domains
     * @param string $reportDate Y-m-d
     * @param list<string> $reviewers full names of the reviewers who agreed to the publication of their name
     */
    public function __construct(
        public array $authors,
        public array $domains,
        public string $language,
        public Licence $licence,
        public string $reportDate,
        public array $reviewers,
    ) {
    }

    /**
     * Proof of the consents, kept with the report and in the history of the paper
     *
     * @return list<array{name: string, confirmedBy: int, date: string}>
     */
    public function consents(int $uid, \DateTimeImmutable $now): array
    {
        return self::consentsOf($this->reviewers, $uid, $now);
    }

    /**
     * @param list<string> $reviewers full names
     * @return list<array{name: string, confirmedBy: int, date: string}>
     */
    public static function consentsOf(array $reviewers, int $uid, \DateTimeImmutable $now): array
    {
        return array_map(static fn(string $name): array => [
            'name' => $name,
            'confirmedBy' => $uid,
            'date' => $now->format(DATE_ATOM),
        ], $reviewers);
    }
}
