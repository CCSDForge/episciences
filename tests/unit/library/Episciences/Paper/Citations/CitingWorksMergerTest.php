<?php
declare(strict_types=1);

namespace unit\library\Episciences\Paper\Citations;

use Episciences\Paper\Citations\CitingWorksMerger;
use PHPUnit\Framework\TestCase;

final class CitingWorksMergerTest extends TestCase
{
    private const CITED_DOI = '10.46298/lmcs-1';
    private const CITED_ID = 'W1';

    /**
     * @param list<string> $openCitations
     * @param list<array<string, mixed>> $openAlex
     * @return list<array{doi: string, openalex: array<string, mixed>|null}>
     */
    private function merge(array $openCitations, array $openAlex): array
    {
        return (new CitingWorksMerger())->merge(self::CITED_DOI, self::CITED_ID, $openCitations, $openAlex);
    }

    /**
     * @return array<string, mixed>
     */
    private static function work(string $id, ?string $doi, string $title, string $type = 'journal-article'): array
    {
        return ['id' => 'https://openalex.org/' . $id, 'doi' => $doi, 'title' => $title, 'type_crossref' => $type];
    }

    public function testSameDoiInBothSources_DifferentSpellings_OneEntryWithOpenAlexMetadata(): void
    {
        $work = self::work('W10', 'https://doi.org/10.1234/abc', 'A long enough citing title');

        $merged = $this->merge(['doi:10.1234/ABC', 'https://doi.org/10.1234/abc', '10.1234/Abc'], [$work]);

        $this->assertCount(1, $merged);
        $this->assertSame('10.1234/abc', $merged[0]['doi']);
        $this->assertSame($work, $merged[0]['openalex']);
    }

    public function testOpenCitationsOnly_EntryWithoutMetadata(): void
    {
        $merged = $this->merge(['10.1234/only-oc'], []);

        $this->assertSame([['doi' => '10.1234/only-oc', 'openalex' => null]], $merged);
    }

    public function testOpenAlexWithoutDoi_Kept(): void
    {
        $merged = $this->merge([], [self::work('W20', null, 'A citing work that has no DOI at all')]);

        $this->assertCount(1, $merged);
        $this->assertSame('', $merged[0]['doi']);
    }

    public function testOpenAlexWithoutDoi_DroppedWhenTitleMatchesAnEntryWithDoi(): void
    {
        $merged = $this->merge([], [
            self::work('W20', null, 'Same Title, of a citing work!'),
            self::work('W21', 'https://doi.org/10.1234/x', 'same title of a citing work'),
        ]);

        $this->assertCount(1, $merged);
        $this->assertSame('10.1234/x', $merged[0]['doi']);
    }

    public function testPreprintAndPublishedVersion_OneEntryWithPublishedDoi_InBothOrders(): void
    {
        $preprint  = self::work('W30', 'https://doi.org/10.48550/arxiv.2212.03146', 'Strong Normalization for the Calculus', 'posted-content');
        $published = self::work('W31', 'https://doi.org/10.4230/lipics.types.2022.15', 'Strong normalization for the calculus', 'proceedings-article');

        foreach ([[$preprint, $published], [$published, $preprint]] as $works) {
            $merged = $this->merge([], $works);
            $this->assertCount(1, $merged);
            $this->assertSame('10.4230/lipics.types.2022.15', $merged[0]['doi']);
        }
    }

    public function testPreprintTypedByOpenAlex_PublishedVersionKept(): void
    {
        $preprint  = ['id' => 'https://openalex.org/W60', 'doi' => 'https://doi.org/10.5281/zenodo.1', 'title' => 'A work deposited then published', 'type' => 'preprint'];
        $published = ['id' => 'https://openalex.org/W61', 'doi' => 'https://doi.org/10.1234/pub', 'title' => 'A work deposited then published', 'type' => 'article'];

        $merged = $this->merge([], [$preprint, $published]);

        $this->assertSame(['10.1234/pub'], array_column($merged, 'doi'));
    }

    public function testTwoPublishedVersionsWithSameTitle_BothKept_PreprintStillCollapsed(): void
    {
        $conference = self::work('W70', 'https://doi.org/10.4230/lipics.x.1', 'A Theorem About Rewriting Systems', 'proceedings-article');
        $journal    = self::work('W71', 'https://doi.org/10.46298/lmcs-2', 'A theorem about rewriting systems', 'journal-article');
        $preprint   = self::work('W72', 'https://doi.org/10.48550/arxiv.2301.1', 'A theorem about rewriting systems', 'posted-content');

        foreach ([[$preprint, $conference, $journal], [$conference, $journal, $preprint]] as $works) {
            $merged = $this->merge([], $works);
            $this->assertSame(['10.4230/lipics.x.1', '10.46298/lmcs-2'], array_column($merged, 'doi'));
        }
    }

    public function testCollapseByTitle_EntryWithoutMetadata_NotCollapsed(): void
    {
        $merger  = new CitingWorksMerger();
        $entries = $merger->mergeByIdentifier(self::CITED_DOI, self::CITED_ID, ['10.1234/oc-only'], [
            self::work('W80', 'https://doi.org/10.48550/arxiv.2401.1', 'A preprint with a long title', 'posted-content'),
        ]);

        $this->assertCount(2, $merger->collapseByTitle($entries));
    }

    public function testShortGenericTitles_NotMerged(): void
    {
        $merged = $this->merge([], [
            self::work('W40', 'https://doi.org/10.1234/ed1', 'Editorial'),
            self::work('W41', 'https://doi.org/10.1234/ed2', 'Editorial'),
        ]);

        $this->assertCount(2, $merged);
    }

    public function testCitedPaperItself_Dropped(): void
    {
        $merged = $this->merge(['10.46298/LMCS-1'], [
            self::work('W50', 'https://doi.org/10.46298/lmcs-1', 'The cited paper as a citing work'),
            self::work(self::CITED_ID, null, 'The cited paper under its work ID'),
        ]);

        $this->assertSame([], $merged);
    }

    public function testNormalizeTitle_KeepsLettersAndDigitsInLowercase(): void
    {
        $this->assertSame('écoleδ2024', CitingWorksMerger::normalizeTitle(' École — δ: 2024! '));
    }
}
