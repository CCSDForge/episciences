<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Request;

use DateTimeImmutable;
use Episciences\Tca\Request\JournalOwner;
use Episciences\Tca\Request\SimilarityRequest;
use Episciences\Tca\Request\SubmissionRequest;
use Episciences\Tca\Request\ViewerLaunchRequest;
use Episciences\Tca\Request\ViewSettings;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Bodies sent to Turnitin, compared field by field with spec §4.4.1, §4.5.1 and §4.5.2.
 *
 * @covers \Episciences\Tca\Request\SubmissionRequest
 * @covers \Episciences\Tca\Request\JournalOwner
 * @covers \Episciences\Tca\Request\SimilarityRequest
 * @covers \Episciences\Tca\Request\ViewSettings
 * @covers \Episciences\Tca\Request\ViewerLaunchRequest
 */
final class RequestBodyTest extends TestCase
{
    public function testBuildsTheSubmissionBody(): void
    {
        $body = $this->submissionRequest()->toArray();

        self::assertSame([
            'owner' => '42',
            'title' => 'A study',
            'owner_default_permission_set' => 'EDITOR',
            'metadata' => [
                'group' => ['id' => 'jtcam-vol-12', 'name' => 'Volume 4', 'type' => 'FOLDER'],
                'original_submitted_time' => '2026-11-20T09:30:00.000+00:00',
                'custom' => '{"paperid":1234,"docid":5678,"rvcode":"jtcam"}',
                'group_context' => [
                    'id' => 'jtcam',
                    'name' => 'Journal of Theoretical, Computational and Applied Mechanics',
                    'owners' => [['id' => '3', 'given_name' => 'Ada', 'family_name' => 'Lovelace', 'email' => 'ada@example.org']],
                ],
            ],
            'submitter' => '7',
            'submitter_default_permission_set' => 'EDITOR',
        ], $body);
    }

    public function testAnErasedEditorIsNoLongerSentAsSubmitter(): void
    {
        $body = (new SubmissionRequest(42, null, 't', 1, 2, 'jtcam', 'J', [], new DateTimeImmutable()))->toArray();

        self::assertArrayNotHasKey('submitter', $body);
        self::assertArrayNotHasKey('submitter_default_permission_set', $body);
    }

    public function testNoPersonalDataOfTheAuthorsIsSent(): void
    {
        $body = $this->submissionRequest()->toArray();

        self::assertArrayNotHasKey('owners', $body['metadata']);
        self::assertArrayNotHasKey('submitter', $body['metadata']);
    }

    public function testAPaperOutsideAnyVolumeGoesToTheJournalFolder(): void
    {
        $body = $this->submissionRequest(volumeId: null)->toArray();

        // Turnitin only saves group_context when a group comes with it
        self::assertSame([
            'id' => 'jtcam-no-volume',
            'name' => 'Journal of Theoretical, Computational and Applied Mechanics (no volume)',
            'type' => 'FOLDER',
        ], $body['metadata']['group']);
        self::assertArrayHasKey('group_context', $body['metadata']);
    }

    public function testAJournalWithoutChiefEditorSendsNoGroupContext(): void
    {
        $request = new SubmissionRequest(42, 7, 't', 1, 2, 'jtcam', '', [], new DateTimeImmutable());

        $body = $request->toArray();

        self::assertArrayNotHasKey('group_context', $body['metadata']);
        self::assertSame('jtcam (no volume)', $body['metadata']['group']['name']);
        self::assertArrayNotHasKey('group_context', $request->toLogArray()['metadata']);
    }

    public function testCropsTheTitleTo500UnicodeCharacters(): void
    {
        $title = str_repeat('é', 600);

        $sent = $this->submissionRequest(title: $title)->sentTitle();

        self::assertSame(500, mb_strlen($sent, 'UTF-8'));
        self::assertSame(1000, strlen($sent));
    }

    public function testInvalidUtf8OfLegacyDataIsReplacedSoTheBodyCanBeEncoded(): void
    {
        $body = (new SubmissionRequest(42, 7, "R\xE9sum\xE9 d'une \xC3 \xE9tude", 1, 2, 'jtcam', "Revue \xFF", [], new DateTimeImmutable()))->toArray();

        self::assertSame("R?sum? d'une ? ?tude", $body['title']);
        self::assertSame('Revue ? (no volume)', $body['metadata']['group']['name']);
        self::assertJson(json_encode($body, JSON_THROW_ON_ERROR));
    }

    public function testAnEmptyTitleIsReplaced(): void
    {
        self::assertSame('jtcam 5678', $this->submissionRequest(title: '   ')->sentTitle());
    }

    public function testTheLogBodyHasNoNamesNorEmails(): void
    {
        $log = $this->submissionRequest()->toLogArray();

        self::assertSame([['id' => '3']], $log['metadata']['group_context']['owners']);
        self::assertStringNotContainsString('ada@example.org', json_encode($log, JSON_THROW_ON_ERROR));
    }

    public function testRejectsInvalidIdentifiers(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SubmissionRequest(0, 7, 't', 1, 1, 'jtcam', 'J', [], new DateTimeImmutable());
    }

    public function testBuildsTheSimilarityBodyWithTheSpecDefaults(): void
    {
        $body = (new SimilarityRequest(submissionAutoExcludes: ['prev-1', 'prev-2', 'prev-1']))->toArray();

        self::assertSame([
            'indexing_settings' => ['add_to_index' => false],
            'generation_settings' => [
                'search_repositories' => ['INTERNET', 'PUBLICATION', 'CROSSREF', 'CROSSREF_POSTED_CONTENT', 'SUBMITTED_WORK'],
                'auto_exclude_self_matching_scope' => 'NONE',
                'priority' => 'HIGH',
                'submission_auto_excludes' => ['prev-1', 'prev-2'],
            ],
            'view_settings' => [
                'exclude_preprints' => true,
                'exclude_bibliography' => true,
                'exclude_quotes' => true,
                'exclude_small_matches' => 8,
            ],
        ], $body);
    }

    public function testOmitsAnEmptyAutoExcludeList(): void
    {
        self::assertArrayNotHasKey('submission_auto_excludes', (new SimilarityRequest())->toArray()['generation_settings']);
    }

    public function testLimitsTheAutoExcludeList(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SimilarityRequest(submissionAutoExcludes: array_map(strval(...), range(1, 10_001)));
    }

    public function testRequiresARepository(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SimilarityRequest([]);
    }

    public function testListsTheRequestedExclusions(): void
    {
        self::assertSame(
            ['exclude_bibliography', 'exclude_small_matches'],
            (new ViewSettings(excludePreprints: false, excludeQuotes: false))->requestedOptions()
        );
        self::assertSame(['exclude_preprints'], (new ViewSettings(true, false, false, 0))->requestedOptions());
    }

    public function testBuildsTheViewerBodyWithTheIsolationOverrides(): void
    {
        self::assertSame([
            'viewer_user_id' => '7',
            'locale' => 'fr',
            'viewer_default_permission_set' => 'EDITOR',
            'viewer_permissions' => [
                'may_view_match_submission_info' => false,
                'may_view_submission_full_source' => false,
            ],
            'similarity' => ['view_settings' => ['save_changes' => false]],
        ], (new ViewerLaunchRequest(7, 'fr'))->toArray());
    }

    /**
     * @dataProvider localeProvider
     */
    public function testSendsShortLocales(string $locale, string $expected): void
    {
        self::assertSame($expected, (new ViewerLaunchRequest(7, $locale))->sentLocale());
    }

    /** @return array<string, array{string, string}> */
    public static function localeProvider(): array
    {
        return [
            'fr' => ['fr', 'fr'],
            'full french' => ['fr_FR', 'fr'],
            'upper case' => ['EN', 'en'],
            'unsupported' => ['de', 'en'],
            'empty' => ['', 'en'],
        ];
    }

    private function submissionRequest(string $title = 'A study', ?int $volumeId = 12): SubmissionRequest
    {
        return new SubmissionRequest(
            42,
            7,
            $title,
            1234,
            5678,
            'jtcam',
            'Journal of Theoretical, Computational and Applied Mechanics',
            [new JournalOwner(3, 'Ada', 'Lovelace', 'ada@example.org')],
            new DateTimeImmutable('2026-11-20T10:30:00+01:00'),
            $volumeId,
            'Volume 4'
        );
    }
}
