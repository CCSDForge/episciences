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
 * wins over another ORCID given by the repository (reported as a conflict). A stored author is recognised
 * by its ORCID, otherwise by its family name at the same position, otherwise by its family name
 * (homonyms are taken in order, two different ORCID are two persons): only to know which author an ORCID
 * or an affiliation belongs to.
 */
final class AuthorListMerger
{
    private const KEY_FULLNAME = 'fullname';
    private const KEY_FAMILY = 'family';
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
     * @param-out list<string> $orcidConflicts
     * @return list<array<string, mixed>> the repository authors, with the stored ORCID and affiliations
     */
    public static function merge(array $storedAuthors, array $repositoryAuthors, ?array &$orcidConflicts = null): array
    {
        $storedAuthors = array_values($storedAuthors);
        $orcidConflicts = [];
        $matched = [];
        $merged = [];

        foreach (array_values($repositoryAuthors) as $position => $author) {
            $storedIndex = self::findStoredAuthor($author, $position, $storedAuthors, $matched);

            if ($storedIndex !== null) {
                $matched[$storedIndex] = true;
                $author = self::keepStoredData($author, $storedAuthors[$storedIndex], $orcidConflicts);
            }

            $merged[] = $author;
        }

        return $merged;
    }

    /**
     * Same authors in the same order, compared on their family names (case and accent insensitive):
     * when it is not the case, the author list of the former versions has to be kept apart
     *
     * @param array<int|string, array<string, mixed>> $authors
     * @param array<int|string, array<string, mixed>> $otherAuthors
     */
    public static function haveSameFamilyNames(array $authors, array $otherAuthors): bool
    {
        $familyKeys = static fn(array $list): array => array_map(self::familyKey(...), array_values($list));

        return $familyKeys($authors) === $familyKeys($otherAuthors);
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
     * @param array<string, mixed> $author
     * @param int $position position of the author in the repository list
     * @param list<array<string, mixed>> $storedAuthors
     * @param array<int, true> $matched stored authors already given to a repository author
     */
    private static function findStoredAuthor(array $author, int $position, array $storedAuthors, array $matched): ?int
    {
        return self::findByOrcid(self::orcidOf($author), $storedAuthors, $matched)
            ?? self::findAtSamePosition($author, $position, $storedAuthors, $matched)
            ?? self::findByFamilyName($author, $storedAuthors, $matched);
    }

    /**
     * Same family name at the same position: the same author, even when the ORCID differ
     *
     * @param array<string, mixed> $author
     * @param list<array<string, mixed>> $storedAuthors
     * @param array<int, true> $matched
     */
    private static function findAtSamePosition(array $author, int $position, array $storedAuthors, array $matched): ?int
    {
        $familyKey = self::familyKey($author);

        if ($familyKey === '' || isset($matched[$position]) || !isset($storedAuthors[$position])) {
            return null;
        }

        return self::familyKey($storedAuthors[$position]) === $familyKey ? $position : null;
    }

    /**
     * @param list<array<string, mixed>> $storedAuthors
     * @param array<int, true> $matched
     */
    private static function findByOrcid(string $orcid, array $storedAuthors, array $matched): ?int
    {
        if ($orcid === '') {
            return null;
        }

        foreach ($storedAuthors as $index => $storedAuthor) {
            if (!isset($matched[$index]) && self::orcidOf($storedAuthor) === $orcid) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Same family name, unless both authors have an ORCID and they differ (two persons)
     *
     * @param array<string, mixed> $author
     * @param list<array<string, mixed>> $storedAuthors
     * @param array<int, true> $matched
     */
    private static function findByFamilyName(array $author, array $storedAuthors, array $matched): ?int
    {
        $familyKey = self::familyKey($author);
        $orcid = self::orcidOf($author);

        if ($familyKey === '') {
            return null;
        }

        foreach ($storedAuthors as $index => $storedAuthor) {
            $storedOrcid = self::orcidOf($storedAuthor);
            $isOtherPerson = $orcid !== '' && $storedOrcid !== '' && $storedOrcid !== $orcid;

            if (!isset($matched[$index]) && !$isOtherPerson && self::familyKey($storedAuthor) === $familyKey) {
                return $index;
            }
        }

        return null;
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
     * Same ROR, or same name (case and accent insensitive)
     *
     * @param array<string, mixed> $affiliation
     * @param list<array<string, mixed>> $affiliations
     */
    private static function findAffiliation(array $affiliation, array $affiliations): ?int
    {
        $ror = self::rorOf($affiliation);
        $nameKey = self::normalize((string)($affiliation[self::KEY_NAME] ?? ''));

        foreach ($affiliations as $index => $candidate) {
            $sameRor = $ror !== '' && self::rorOf($candidate) === $ror;
            $sameName = $nameKey !== '' && self::normalize((string)($candidate[self::KEY_NAME] ?? '')) === $nameKey;

            if ($sameRor || $sameName) {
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
     * Family name, or the full name when the family name is unknown
     *
     * @param array<string, mixed> $author
     */
    private static function familyKey(array $author): string
    {
        $family = trim((string)($author[self::KEY_FAMILY] ?? ''));

        return self::normalize($family !== '' ? $family : (string)($author[self::KEY_FULLNAME] ?? ''));
    }

    private static function normalize(string $value): string
    {
        $value = mb_strtolower(Episciences_Tools::replaceAccents(trim($value)));

        return trim((string)preg_replace('/\s+/u', ' ', $value));
    }
}
