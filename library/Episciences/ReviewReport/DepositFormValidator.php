<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use DateTimeImmutable;
use Episciences\ReviewReport\Hal\Language;
use Normalizer;

/**
 * Checks the answers of the deposit form. An error is tied to a field: "authors", "author-0-family",
 * "author-0-consent", "domains", "language", "licence", "report_date", "anonymity".
 */
final readonly class DepositFormValidator
{
    private const int MAX_AUTHORS = 100;
    private const int MAX_DOMAINS = 10;
    private const int MAX_JSON_LENGTH = 500000;

    /**
     * @param list<string> $reviewerNames full names of the reviewers of the paper: naming one of them needs their
     *                                    consent, whatever the role chosen in the form
     */
    public function __construct(
        private array $reviewerNames,
        private DateTimeImmutable $today,
    ) {
    }

    /**
     * @param array<array-key, mixed> $post
     * @return DepositForm|array<string, string> the answers, or the errors: field => message (translation key)
     */
    public function validate(array $post): DepositForm|array
    {
        $rows = $this->rows($post['authors'] ?? null);
        $authors = array_map(ReportAuthor::tryFrom(...), $rows);
        $domains = $this->domains($post['domains'] ?? null);
        $language = is_string($post['language'] ?? null) ? $post['language'] : '';
        $licence = is_string($post['licence'] ?? null) ? Licence::tryFrom($post['licence']) : null;
        $date = $this->date($post['report_date'] ?? null);

        $errors = $this->authorErrors($rows, $authors) + array_filter([
            'domains' => $domains === [] ? 'Choisissez au moins un domaine HAL.' : '',
            'language' => Language::isValid($language) ? '' : 'Choisissez la langue du rapport.',
            'licence' => $licence === null ? 'Choisissez une licence.' : '',
            'report_date' => $date === null ? "Indiquez la date du rapport : elle ne peut pas être postérieure à aujourd'hui." : '',
            'anonymity' => ($post['anonymity'] ?? null) === '1' ? '' : "Confirmez que le PDF ne révèle l'identité d'aucun relecteur sans son accord.",
        ]);

        if ($errors !== [] || $licence === null || $date === null) {
            return $errors;
        }

        $valid = array_values(array_filter($authors));

        return new DepositForm($valid, $domains, $language, $licence, $date, $this->reviewers($valid));
    }

    /**
     * The people of a report, and the consents they need
     *
     * @param list<mixed> $rows
     * @return array{authors: list<ReportAuthor>, reviewers: list<string>, errors: array<string, string>}
     */
    public function validateAuthors(array $rows): array
    {
        $authors = array_map(ReportAuthor::tryFrom(...), $rows);
        $valid = array_values(array_filter($authors));

        return ['authors' => $valid, 'reviewers' => $this->reviewers($valid), 'errors' => $this->authorErrors($rows, $authors)];
    }

    /**
     * @param list<mixed> $rows
     * @param list<ReportAuthor|null> $authors
     * @return array<string, string>
     */
    private function authorErrors(array $rows, array $authors): array
    {
        if ($authors === [] || count($authors) > self::MAX_AUTHORS) {
            return ['authors' => $authors === [] ? 'Ajoutez au moins un auteur.' : 'Le rapport a trop d’auteurs.'];
        }

        $errors = [];

        foreach ($authors as $index => $author) {
            $row = $rows[$index] ?? null;

            if ($author === null) {
                $errors["author-$index-family"] = 'Indiquez le nom de famille de cette personne.';
            } elseif ($this->needsConsent($author) && (!is_array($row) || ($row['consent'] ?? null) !== true)) {
                $errors["author-$index-consent"] = "Cette personne a relu l'article : confirmez qu'elle accepte la publication de son nom.";
            }
        }

        return $errors;
    }

    /**
     * @param list<ReportAuthor> $authors
     * @return list<string>
     */
    private function reviewers(array $authors): array
    {
        return array_map(
            static fn(ReportAuthor $author): string => $author->fullName(),
            array_values(array_filter($authors, $this->needsConsent(...)))
        );
    }

    private function needsConsent(ReportAuthor $author): bool
    {
        return $author->role === AuthorRole::Reviewer
            || in_array(self::comparable($author->fullName()), array_map(self::comparable(...), $this->reviewerNames), true);
    }

    /**
     * The words of a name whatever their order, case, accents and punctuation
     */
    private static function comparable(string $name): string
    {
        $decomposed = Normalizer::normalize($name, Normalizer::FORM_KD);
        $letters = (string)preg_replace('/\p{M}+/u', '', $decomposed === false ? $name : $decomposed);
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($letters), -1, PREG_SPLIT_NO_EMPTY);
        $words = $words === false ? [$name] : $words;
        sort($words);

        return implode(' ', $words);
    }

    /**
     * @return list<mixed>
     */
    private function rows(mixed $json): array
    {
        if (!is_string($json) || strlen($json) > self::MAX_JSON_LENGTH) {
            return [];
        }

        $rows = json_decode($json, true);

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @return list<string>
     */
    private function domains(mixed $domains): array
    {
        $valid = array_filter(
            is_array($domains) ? $domains : [],
            static fn(mixed $domain): bool => is_string($domain) && HalDomain::isValid($domain)
        );

        return array_slice(array_values(array_unique($valid)), 0, self::MAX_DOMAINS);
    }

    private function date(mixed $value): ?string
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        // A day out of the calendar (2026-02-31) is moved to the next month by PHP
        return $date !== false && $date->format('Y-m-d') === $value && $date <= $this->today && $value >= '1900-01-01'
            ? $value
            : null;
    }
}
