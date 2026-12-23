<?php

declare(strict_types=1);

namespace Episciences\Crossref;

use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use Episciences_Review;
use Episciences_Review_DoiSettings;
use TypeError;

/**
 * Deposit rules checked right before any POST to Crossref.
 *
 * A DOI registered at Crossref is billed and cannot be deleted: a deposit is only
 * allowed for a published paper of the journal, with the DOI the operator expects,
 * built from the journal prefix, and from a doi_queue status compatible with the
 * operation. Each check returns the reason of the refusal, or null when it passes.
 *
 * The DOI of a proceedings volume (no paper, no doi_queue entry) goes through the
 * journal and DOI rules of a registration: see checkProceedingsDoi(). So does the DOI
 * of a review report: see checkReviewReportDoi().
 *
 * A journal that changed its DOI prefix keeps DOIs registered with the former one:
 * the former prefixes listed for the journal are accepted for a metadata update only,
 * never for a registration (which would create a new, billed DOI).
 */
final class DoiDepositGuard
{
    /** DOI syntax accepted for a deposit: prefix "10.NNNN" then a printable ASCII suffix. */
    private const string DOI_PATTERN = '~^10\.\d{4,9}/[\x21-\x7E]+$~';
    private const string PREFIX_PATTERN = '~^10\.\d{4,9}$~';

    /** @var array<string, list<string>> valid former prefixes, by journal code */
    private readonly array $legacyPrefixes;

    /**
     * @param array<array-key, mixed> $legacyPrefixesByJournal former DOI prefixes by journal code
     *        (DOI.LEGACY_PREFIXES in config/pwd.json); invalid entries are ignored
     */
    public function __construct(array $legacyPrefixesByJournal = [])
    {
        $this->legacyPrefixes = self::validLegacyPrefixes($legacyPrefixesByJournal);
    }

    /**
     * @param array<array-key, mixed> $legacyPrefixesByJournal
     * @return array<string, list<string>>
     */
    private static function validLegacyPrefixes(array $legacyPrefixesByJournal): array
    {
        $valid = [];
        foreach ($legacyPrefixesByJournal as $rvcode => $prefixes) {
            if (!is_string($rvcode) || !is_array($prefixes)) {
                continue;
            }
            $valid[$rvcode] = array_values(array_filter(
                $prefixes,
                static fn(mixed $prefix): bool => is_string($prefix) && preg_match(self::PREFIX_PATTERN, $prefix) === 1
            ));
        }

        return $valid;
    }

    /**
     * Rules that do not need the XML: journal, queue status, published version, DOI.
     */
    public function checkBeforeXml(
        Episciences_Review $journal,
        int $paperId,
        string $expectedDoi,
        DoiDepositOperation $operation,
        ?Episciences_Paper_DoiQueue $doiQueue,
        ?Episciences_Paper $publishedVersion,
        bool $hasCredentials
    ): ?string {
        return $this->checkJournal($journal, $hasCredentials)
            ?? $this->checkQueueStatus($operation, $doiQueue)
            ?? $this->checkPublishedVersion($journal, $paperId, $publishedVersion)
            ?? $this->checkDoi($journal, $expectedDoi, $operation, $publishedVersion);
    }

    /**
     * Rules for the registration of a proceedings volume DOI: the journal registers its DOIs with
     * Crossref and the DOI is built from its current prefix. A volume DOI is never updated, so the
     * former prefixes of the journal are not accepted.
     */
    public function checkProceedingsDoi(Episciences_Review $journal, string $doi, bool $hasCredentials): ?string
    {
        return $this->checkJournal($journal, $hasCredentials)
            ?? $this->checkDoiPrefix($journal, $doi, DoiDepositOperation::Registration);
    }

    /**
     * Rules for the registration of the DOI of a review report: as for a proceedings volume, it is a new DOI,
     * refused with a former prefix of the journal.
     */
    public function checkReviewReportDoi(Episciences_Review $journal, string $doi, bool $hasCredentials): ?string
    {
        return $this->checkJournal($journal, $hasCredentials)
            ?? $this->checkDoiPrefix($journal, $doi, DoiDepositOperation::Registration);
    }

    /**
     * Rules on the journal alone: whether it may register new DOIs with Crossref.
     */
    public function checkJournalRegistersDois(Episciences_Review $journal, bool $hasCredentials): ?string
    {
        return $this->checkJournal($journal, $hasCredentials);
    }

    /**
     * Rules on the generated XML: exactly one article, with the expected DOI and landing page.
     */
    public function checkXml(CrossrefXmlInspection $inspection, string $expectedDoi, string $expectedResource): ?string
    {
        if (!$inspection->isWellFormed()) {
            return (string) $inspection->error;
        }

        if ($inspection->articleCount !== 1) {
            return sprintf('the XML holds %d journal articles instead of 1', $inspection->articleCount);
        }

        if ($inspection->articleDois !== [$expectedDoi]) {
            return sprintf(
                'the article DOI in the XML (%s) differs from the expected DOI %s',
                implode(', ', $inspection->articleDois) ?: 'none',
                $expectedDoi
            );
        }

        if ($inspection->articleResources !== [$expectedResource]) {
            return sprintf(
                'the article landing page in the XML (%s) differs from %s',
                implode(', ', $inspection->articleResources) ?: 'none',
                $expectedResource
            );
        }

        return null;
    }

    private function checkJournal(Episciences_Review $journal, bool $hasCredentials): ?string
    {
        if (!$hasCredentials) {
            return 'the Crossref credentials are not configured';
        }

        $settings = $this->doiSettings($journal);
        if ($settings === null) {
            return 'the DOI settings of the journal are not loaded';
        }

        if (strtolower($settings->getDoiRegistrationAgency()) !== Episciences_Review_DoiSettings::SETTING_DOI_DEFAULT_REGISTRATION_AGENCY) {
            return sprintf('the journal registers its DOIs with "%s", not Crossref', $settings->getDoiRegistrationAgency());
        }

        if ($settings->getDoiAssignMode() === Episciences_Review_DoiSettings::DOI_ASSIGN_MODE_DISABLED) {
            return 'DOI assignment is disabled for the journal';
        }

        if (preg_match(self::PREFIX_PATTERN, $settings->getDoiPrefix()) !== 1) {
            return sprintf('the DOI prefix of the journal ("%s") is not valid', $settings->getDoiPrefix());
        }

        return null;
    }

    private function checkQueueStatus(DoiDepositOperation $operation, ?Episciences_Paper_DoiQueue $doiQueue): ?string
    {
        if ($doiQueue === null) {
            return 'the paper has no doi_queue entry';
        }

        $status = $doiQueue->getDoi_status();
        if (!in_array($status, $operation->allowedQueueStatuses(), true)) {
            return sprintf(
                'a %s cannot be sent from the DOI status "%s" (allowed: %s)',
                $operation->value,
                $status,
                implode(', ', $operation->allowedQueueStatuses())
            );
        }

        return null;
    }

    private function checkPublishedVersion(Episciences_Review $journal, int $paperId, ?Episciences_Paper $publishedVersion): ?string
    {
        if ($publishedVersion === null) {
            return 'the paper has no published version';
        }

        if ($publishedVersion->getStatus() !== Episciences_Paper::STATUS_PUBLISHED) {
            return sprintf('the version #%d is not published', (int) $publishedVersion->getDocid());
        }

        if ($publishedVersion->getPaperid() !== $paperId || $publishedVersion->getRvid() !== $journal->getRvid()) {
            return sprintf(
                'the published version #%d belongs to paper #%d of journal #%d, not to paper #%d of journal #%d',
                (int) $publishedVersion->getDocid(),
                $publishedVersion->getPaperid(),
                $publishedVersion->getRvid(),
                $paperId,
                $journal->getRvid()
            );
        }

        if (trim((string) $publishedVersion->getPublication_date()) === '') {
            return 'the published version has no publication date';
        }

        return null;
    }

    private function checkDoi(
        Episciences_Review $journal,
        string $expectedDoi,
        DoiDepositOperation $operation,
        ?Episciences_Paper $publishedVersion
    ): ?string {
        if ($expectedDoi === '') {
            return 'the paper has no DOI';
        }

        $prefixRefusal = $this->checkDoiPrefix($journal, $expectedDoi, $operation);
        if ($prefixRefusal !== null) {
            return $prefixRefusal;
        }

        $publishedDoi = (string) $publishedVersion?->getDoi();
        if ($publishedDoi !== $expectedDoi) {
            return sprintf('the published version holds the DOI "%s", not %s', $publishedDoi, $expectedDoi);
        }

        return null;
    }

    private function checkDoiPrefix(Episciences_Review $journal, string $doi, DoiDepositOperation $operation): ?string
    {
        if (preg_match(self::DOI_PATTERN, $doi) !== 1) {
            return sprintf('the DOI "%s" is not a valid DOI', $doi);
        }

        $prefixes = $this->acceptedPrefixes($journal, $operation);
        $matchesPrefix = array_filter($prefixes, static fn(string $prefix): bool => str_starts_with($doi, $prefix . '/'));
        if ($matchesPrefix === []) {
            return sprintf(
                'the DOI %s does not start with a prefix accepted for a %s (%s)',
                $doi,
                $operation->value,
                implode(', ', $prefixes)
            );
        }

        return null;
    }

    /** @return list<string> */
    private function acceptedPrefixes(Episciences_Review $journal, DoiDepositOperation $operation): array
    {
        $prefixes = [$this->doiSettings($journal)?->getDoiPrefix() ?? ''];
        if ($operation === DoiDepositOperation::Update) {
            $prefixes = array_merge($prefixes, $this->legacyPrefixes[$journal->getCode()] ?? []);
        }

        return $prefixes;
    }

    private function doiSettings(Episciences_Review $journal): ?Episciences_Review_DoiSettings
    {
        try {
            return $journal->getDoiSettings();
        } catch (TypeError) {
            // Episciences_Review::$_doiSettings is untyped and null until loadSettings() runs.
            return null;
        }
    }
}
