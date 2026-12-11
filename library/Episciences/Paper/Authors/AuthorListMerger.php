<?php

declare(strict_types=1);

namespace Episciences\Paper\Authors;

use Episciences_Paper_Authors_AffiliationHelper;
use Episciences_Paper_AuthorsManager;
use Episciences_Tools;

/**
 * Merges the author list of a repository into the author records stored for a paper.
 *
 * The repository list wins: the authors, their order and their names come from it. The ORCID and the
 * affiliations stored for an author (added by hand or by a former enrichment) are kept: a stored ORCID
 * wins over another ORCID given by the repository at the same position (reported as a conflict).
 *
 * A stored author is recognised, only to know which author an ORCID or an affiliation belongs to:
 * - first by its ORCID, over the whole list;
 * - then by its identity at the same position;
 * - then by its identity elsewhere in the list (homonyms are taken in order, two different ORCID are
 *   two persons).
 * The identity is the family name (case, accent and punctuation insensitive) with compatible given
 * names: "J." matches "Jean", "Wei" does not match "Li", a missing given name matches any.
 * The stored ORCID and affiliations of an author that is not found are reported.
 */
final class AuthorListMerger
{
    private const KEY_FULLNAME = 'fullname';
    private const KEY_FAMILY = 'family';
    private const KEY_GIVEN = 'given';
    private const KEY_ORCID = 'orcid';
    private const KEY_AFFILIATION = 'affiliation';
    private const KEY_NAME = 'name';
    private const KEY_ID = 'id';
    private const KEY_ID_TYPE = 'id-type';

    /**
     * @param array<int|string, array<string, mixed>> $storedAuthors authors stored for the paper
     * @param array<int|string, array<string, mixed>> $repositoryAuthors authors given by the repository
     * @param list<string>|null $orcidConflicts receives, for the logs, the authors whose stored ORCID was kept
     *                                          instead of another one given by the repository
     * @param list<string>|null $droppedData receives, for the logs, the stored authors not found in the
     *                                       repository list whose ORCID or affiliations are not kept
     * @param-out list<string> $orcidConflicts
     * @param-out list<string> $droppedData
     * @return list<array<string, mixed>> the repository authors, with the stored ORCID and affiliations
     */
    public static function merge(
        array $storedAuthors,
        array $repositoryAuthors,
        ?array &$orcidConflicts = null,
        ?array &$droppedData = null
    ): array {
        $storedAuthors = array_values($storedAuthors);
        $repositoryAuthors = array_values($repositoryAuthors);
        $orcidConflicts = [];
        $matches = self::matchAuthors($storedAuthors, $repositoryAuthors);
        $merged = [];

        foreach ($repositoryAuthors as $position => $author) {
            if (isset($matches[$position])) {
                $author = self::keepStoredData($author, $storedAuthors[$matches[$position]], $orcidConflicts);
            }

            $merged[] = $author;
        }

        $droppedData = self::describeDroppedData($storedAuthors, $matches);

        return $merged;
    }

    /**
     * Same authors in the same order (same family names, compatible given names, no different ORCID at the
     * same position: two homonyms that exchange their places are not the same authors): when it is not the
     * case, the author list of the former versions has to be kept apart
     *
     * @param array<int|string, array<string, mixed>> $authors
     * @param array<int|string, array<string, mixed>> $otherAuthors
     */
    public static function haveSameIdentities(array $authors, array $otherAuthors): bool
    {
        $authors = array_values($authors);
        $otherAuthors = array_values($otherAuthors);

        if (count($authors) !== count($otherAuthors)) {
            return false;
        }

        foreach ($authors as $position => $author) {
            $orcid = self::orcidOf($author);
            $otherOrcid = self::orcidOf($otherAuthors[$position]);
            $isOtherPerson = $orcid !== '' && $otherOrcid !== '' && $orcid !== $otherOrcid;

            if ($isOtherPerson || !self::isSameIdentity($author, $otherAuthors[$position])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Full names of the authors, for the logs
     *
     * @param array<int|string, array<string, mixed>> $authors
     */
    public static function describe(array $authors): string
    {
        return implode(', ', array_map(
            static fn(array $author): string => (string)($author[self::KEY_FULLNAME] ?? ''),
            array_values($authors)
        ));
    }

    /**
     * @param list<array<string, mixed>> $storedAuthors
     * @param list<array<string, mixed>> $repositoryAuthors
     * @return array<int, int> stored author index, by repository position
     */
    private static function matchAuthors(array $storedAuthors, array $repositoryAuthors): array
    {
        $matches = [];

        // An exact ORCID first, so that it cannot be taken by another author matched on the name
        foreach ($repositoryAuthors as $position => $author) {
            $storedIndex = self::findByOrcid(self::orcidOf($author), $storedAuthors, $matches);

            if ($storedIndex !== null) {
                $matches[$position] = $storedIndex;
            }
        }

        foreach ($repositoryAuthors as $position => $author) {
            if (isset($matches[$position])) {
                continue;
            }

            $storedIndex = self::findAtSamePosition($author, $position, $storedAuthors, $matches)
                ?? self::findByIdentity($author, $storedAuthors, $matches);

            if ($storedIndex !== null) {
                $matches[$position] = $storedIndex;
            }
        }

        return $matches;
    }

    /**
     * @param list<array<string, mixed>> $storedAuthors
     * @param array<int, int> $matches
     */
    private static function findByOrcid(string $orcid, array $storedAuthors, array $matches): ?int
    {
        if ($orcid === '') {
            return null;
        }

        foreach ($storedAuthors as $index => $storedAuthor) {
            if (!in_array($index, $matches, true) && self::orcidOf($storedAuthor) === $orcid) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Same identity at the same position: the same author, even when the ORCID differ
     *
     * @param array<string, mixed> $author
     * @param list<array<string, mixed>> $storedAuthors
     * @param array<int, int> $matches
     */
    private static function findAtSamePosition(array $author, int $position, array $storedAuthors, array $matches): ?int
    {
        if (!isset($storedAuthors[$position]) || in_array($position, $matches, true)) {
            return null;
        }

        return self::isSameIdentity($author, $storedAuthors[$position]) ? $position : null;
    }

    /**
     * Same identity, unless both authors have an ORCID and they differ (two persons)
     *
     * @param array<string, mixed> $author
     * @param list<array<string, mixed>> $storedAuthors
     * @param array<int, int> $matches
     */
    private static function findByIdentity(array $author, array $storedAuthors, array $matches): ?int
    {
        $orcid = self::orcidOf($author);

        foreach ($storedAuthors as $index => $storedAuthor) {
            $storedOrcid = self::orcidOf($storedAuthor);
            $isOtherPerson = $orcid !== '' && $storedOrcid !== '' && $storedOrcid !== $orcid;

            if (!$isOtherPerson && !in_array($index, $matches, true) && self::isSameIdentity($author, $storedAuthor)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $author
     * @param array<string, mixed> $otherAuthor
     */
    private static function isSameIdentity(array $author, array $otherAuthor): bool
    {
        foreach (self::identitiesOf($author) as [$family, $given]) {
            foreach (self::identitiesOf($otherAuthor) as [$otherFamily, $otherGiven]) {
                if ($family !== '' && $family === $otherFamily && self::areCompatibleGivenNames($given, $otherGiven)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Family name key and given name of an author; a name written without comma ("Jane Doe", no given
     * name) is also read as given name(s) followed by the family name
     *
     * @param array<string, mixed> $author
     * @return list<array{0: string, 1: string}>
     */
    private static function identitiesOf(array $author): array
    {
        $family = trim((string)($author[self::KEY_FAMILY] ?? ''));
        $given = self::givenNameOf($author, $family);

        if ($family === '') {
            return [[self::nameKey((string)($author[self::KEY_FULLNAME] ?? '')), '']];
        }

        $identities = [[self::nameKey($family), $given]];
        $words = preg_split('/\s+/u', $family) ?: [];

        if ($given === '' && count($words) > 1) {
            $lastWord = (string)array_pop($words);
            $identities[] = [self::nameKey($lastWord), implode(' ', $words)];
        }

        return $identities;
    }

    /**
     * The given name, or the full name without the family name when the given name is unknown
     *
     * @param array<string, mixed> $author
     */
    private static function givenNameOf(array $author, string $family): string
    {
        $given = trim((string)($author[self::KEY_GIVEN] ?? ''));
        $fullname = trim((string)($author[self::KEY_FULLNAME] ?? ''));

        if ($given !== '' || $family === '' || $fullname === '') {
            return $given;
        }

        $withoutFamily = str_ireplace($family, '', $fullname);

        return $withoutFamily === $fullname ? '' : trim($withoutFamily, " \t,");
    }

    /**
     * A missing given name matches any; otherwise the same given names (punctuation insensitive:
     * "Jean-Pierre" and "Jean Pierre"), or each given name supplied by both is the same or the initial of
     * the other: "Marie C." matches "Marie Claire", not "Marie Anne"; "Wei" matches "Wei M."
     */
    private static function areCompatibleGivenNames(string $given, string $otherGiven): bool
    {
        $words = self::nameWords($given);
        $otherWords = self::nameWords($otherGiven);

        if ($words === [] || $otherWords === [] || implode('', $words) === implode('', $otherWords)) {
            return true;
        }

        foreach (array_slice($words, 0, count($otherWords)) as $index => $word) {
            if (!self::isSameOrInitial($word, $otherWords[$index])) {
                return false;
            }
        }

        return true;
    }

    private static function isSameOrInitial(string $word, string $otherWord): bool
    {
        return $word === $otherWord
            || (mb_strlen($word) === 1 && str_starts_with($otherWord, $word))
            || (mb_strlen($otherWord) === 1 && str_starts_with($word, $otherWord));
    }

    /**
     * @param list<array<string, mixed>> $storedAuthors
     * @param array<int, int> $matches
     * @return list<string>
     */
    private static function describeDroppedData(array $storedAuthors, array $matches): array
    {
        $dropped = [];

        foreach ($storedAuthors as $index => $storedAuthor) {
            if (in_array($index, $matches, true)) {
                continue;
            }

            $data = [];
            $orcid = self::orcidOf($storedAuthor);

            if ($orcid !== '') {
                $data[] = 'ORCID ' . $orcid;
            }

            $affiliationNames = array_map(
                static fn(array $affiliation): string => (string)($affiliation[self::KEY_NAME] ?? ''),
                self::affiliationsOf($storedAuthor)
            );

            if ($affiliationNames !== []) {
                $data[] = 'affiliations ' . implode('; ', $affiliationNames);
            }

            if ($data !== []) {
                $dropped[] = sprintf('%s: %s', (string)($storedAuthor[self::KEY_FULLNAME] ?? ''), implode(', ', $data));
            }
        }

        return $dropped;
    }

    /**
     * @param array<string, mixed> $author repository author
     * @param array<string, mixed> $storedAuthor the same author, as stored
     * @param list<string> $orcidConflicts
     * @return array<string, mixed>
     */
    private static function keepStoredData(array $author, array $storedAuthor, array &$orcidConflicts): array
    {
        $orcid = self::orcidOf($author);
        $storedOrcid = self::orcidOf($storedAuthor);

        if ($storedOrcid !== '') {
            if ($orcid !== '' && $orcid !== $storedOrcid) {
                $orcidConflicts[] = sprintf(
                    '%s: stored ORCID %s kept, the repository gives %s',
                    (string)($author[self::KEY_FULLNAME] ?? ''),
                    $storedOrcid,
                    $orcid
                );
            }

            $author[self::KEY_ORCID] = $storedAuthor[self::KEY_ORCID];
        }

        $affiliations = self::mergeAffiliations(
            self::affiliationsOf($author),
            self::affiliationsOf($storedAuthor)
        );

        if ($affiliations !== []) {
            $author[self::KEY_AFFILIATION] = $affiliations;
        }

        return $author;
    }

    /**
     * Stored affiliations missing from the repository are added; a repository affiliation without ROR
     * is replaced by the stored one of the same name that has a ROR
     *
     * @param list<array<string, mixed>> $affiliations repository affiliations
     * @param list<array<string, mixed>> $storedAffiliations
     * @return list<array<string, mixed>>
     */
    private static function mergeAffiliations(array $affiliations, array $storedAffiliations): array
    {
        foreach ($storedAffiliations as $storedAffiliation) {
            $index = self::findAffiliation($storedAffiliation, $affiliations);

            if ($index === null) {
                $affiliations[] = $storedAffiliation;
            } elseif (self::rorOf($affiliations[$index]) === '' && self::rorOf($storedAffiliation) !== '') {
                $affiliations[$index] = $storedAffiliation;
            }
        }

        return $affiliations;
    }

    /**
     * Same ROR first, otherwise same name (case and accent insensitive) unless both have a different ROR
     *
     * @param array<string, mixed> $affiliation
     * @param list<array<string, mixed>> $affiliations
     */
    private static function findAffiliation(array $affiliation, array $affiliations): ?int
    {
        $ror = self::rorOf($affiliation);

        if ($ror !== '') {
            foreach ($affiliations as $index => $candidate) {
                if (self::rorOf($candidate) === $ror) {
                    return $index;
                }
            }
        }

        $nameKey = self::normalize((string)($affiliation[self::KEY_NAME] ?? ''));

        foreach ($affiliations as $index => $candidate) {
            $candidateRor = self::rorOf($candidate);
            $otherRor = $ror !== '' && $candidateRor !== '' && $candidateRor !== $ror;
            $sameName = $nameKey !== '' && self::normalize((string)($candidate[self::KEY_NAME] ?? '')) === $nameKey;

            if ($sameName && !$otherRor) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $author
     * @return list<array<string, mixed>>
     */
    private static function affiliationsOf(array $author): array
    {
        $affiliations = $author[self::KEY_AFFILIATION] ?? [];

        return is_array($affiliations) ? array_values(array_filter($affiliations, 'is_array')) : [];
    }

    /**
     * @param array<string, mixed> $affiliation
     */
    private static function rorOf(array $affiliation): string
    {
        foreach ((array)($affiliation[self::KEY_ID] ?? []) as $identifier) {
            if (is_array($identifier) && ($identifier[self::KEY_ID_TYPE] ?? null) === Episciences_Paper_Authors_AffiliationHelper::ID_TYPE_ROR) {
                return strtolower(trim((string)($identifier[self::KEY_ID] ?? '')));
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $author
     */
    private static function orcidOf(array $author): string
    {
        $orcid = trim((string)($author[self::KEY_ORCID] ?? ''));

        return $orcid === '' ? '' : Episciences_Paper_AuthorsManager::normalizeOrcid($orcid);
    }

    /**
     * Name without case, accents, spaces nor punctuation: "Martin-Durand" and "martin durand" are the same
     */
    private static function nameKey(string $name): string
    {
        return implode('', self::nameWords($name));
    }

    /**
     * @return list<string> lower case words of a name, without accents nor punctuation
     */
    private static function nameWords(string $name): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', self::normalize($name), -1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? [] : $words;
    }

    private static function normalize(string $value): string
    {
        $value = mb_strtolower(Episciences_Tools::replaceAccents(trim($value)));

        return trim((string)preg_replace('/\s+/u', ' ', $value));
    }
}
