<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Episciences\Crossref\DoiDepositGuard;
use Episciences\Hal\Sword\HalId;
use Episciences\ReviewReport\DoiStatus;
use Episciences\ReviewReport\EligibilityPolicy;
use Episciences\ReviewReport\HalStatus;
use Episciences\ReviewReport\Ineligibility;
use Episciences\ReviewReport\ReviewReport;
use Episciences_Paper;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EligibilityPolicyTest extends TestCase
{
    public function testAPublishedPaperWithARegisteredDoiIsEligible(): void
    {
        foreach (['public', 'update-pending', 'update-failed'] as $status) {
            self::assertNull($this->policy()->check($this->journal(), $this->paper(), $status, null));
        }
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('refusedJournals')]
    public function testRefusedJournals(array $settings, Ineligibility $expected): void
    {
        self::assertSame($expected, $this->policy()->check($this->journal($settings), $this->paper(), 'public', null));
    }

    /**
     * @return iterable<string, array{array<string, string>, Ineligibility}>
     */
    public static function refusedJournals(): iterable
    {
        yield 'setting disabled' => [['halReviewReportEnabled' => '0'], Ineligibility::Disabled];
        yield 'DOIs disabled' => [['doiAssignMode' => 'disabled'], Ineligibility::DoiNotAvailable];
        yield 'another agency' => [['doiRegistrationAgency' => 'datacite'], Ineligibility::DoiNotAvailable];
        yield 'no prefix' => [['doiPrefix' => ''], Ineligibility::DoiNotAvailable];
    }

    public function testASettingNeverSavedIsDisabled(): void
    {
        $journal = new Episciences_Review(['rvid' => 7]);
        $journal->applySettingsFromRows([]);

        self::assertFalse(EligibilityPolicy::isEnabled($journal));
    }

    public function testPlatformRequirements(): void
    {
        $journal = $this->journal();

        self::assertSame(Ineligibility::HalNotConfigured, $this->policy(hasHalAccount: false)->checkJournal($journal));
        self::assertSame(Ineligibility::DoiNotAvailable, $this->policy(hasCredentials: false)->checkJournal($journal));
        self::assertSame(Ineligibility::PageNotAvailable, $this->policy(newFront: true)->checkJournal($journal));
        self::assertNull($this->policy()->checkJournal($journal));
    }

    public function testRefusedPapers(): void
    {
        $policy = $this->policy();

        self::assertSame(
            Ineligibility::PaperNotPublished,
            $policy->check($this->journal(), $this->paper(Episciences_Paper::STATUS_ACCEPTED), 'public', null)
        );
        self::assertSame(
            Ineligibility::PaperDoiNotRegistered,
            $policy->check($this->journal(), $this->paper(), 'requested', null)
        );
        self::assertSame(
            Ineligibility::DoiNotAvailable,
            $policy->check($this->journal(), $this->paper(doi: ''), 'public', null)
        );
    }

    public function testOnlyAReportToSendAgainMayBeDeposited(): void
    {
        foreach (HalStatus::cases() as $status) {
            $expected = in_array($status, [HalStatus::ChangesRequested, HalStatus::Refused, HalStatus::Failed], true)
                ? null
                : Ineligibility::ReportInProgress;

            self::assertSame($expected, $this->policy()->check($this->journal(), $this->paper(), 'public', $this->report($status)), $status->value);
        }
    }

    private function policy(bool $hasCredentials = true, bool $hasHalAccount = true, bool $newFront = false): EligibilityPolicy
    {
        return new EligibilityPolicy(new DoiDepositGuard(), $hasCredentials, $hasHalAccount, static fn(int $rvid): bool => $newFront);
    }

    /**
     * @param array<string, string> $settings
     */
    private function journal(array $settings = []): Episciences_Review
    {
        $settings += [
            'halReviewReportEnabled' => '1',
            'doiPrefix' => '10.12345',
            'doiRegistrationAgency' => 'crossref',
            'doiAssignMode' => 'manual',
        ];
        $journal = new Episciences_Review(['rvid' => 7]);
        $journal->applySettingsFromRows(array_map(
            static fn(string $name, string $value): array => ['SETTING' => $name, 'VALUE' => $value],
            array_keys($settings),
            $settings
        ));

        return $journal;
    }

    private function paper(int $status = Episciences_Paper::STATUS_PUBLISHED, string $doi = '10.12345/test.1'): Episciences_Paper
    {
        return new Episciences_Paper(['docid' => 2, 'paperid' => 1, 'rvid' => 7, 'status' => $status, 'doi' => $doi]);
    }

    private function report(HalStatus $status): ReviewReport
    {
        return new ReviewReport(1, 1, 2, 7, 3, new HalId('hal-01234567', 1), $status, '', '10.12345/test.1.review', DoiStatus::Assigned, '', [], [], 'r.pdf', '2026-01-02');
    }
}
