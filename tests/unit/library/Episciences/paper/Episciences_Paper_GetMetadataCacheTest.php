<?php

namespace unit\library\Episciences\paper;

use Episciences_Paper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Episciences_Paper::get() caches the export of each version; a failed export is not cached.
 */
final class Episciences_Paper_GetMetadataCacheTest extends TestCase
{
    private const PAPER_ID = 999999901;

    protected function setUp(): void
    {
        Episciences_Paper::deleteAllMetadataCache(self::PAPER_ID);
    }

    protected function tearDown(): void
    {
        Episciences_Paper::deleteAllMetadataCache(self::PAPER_ID);
    }

    public function testFailedJsonExportIsNotCached(): void
    {
        self::assertNull($this->paperReturning(null)->get('json', 2));

        // Once the export is repaired, the next call generates and caches the document
        $json = '{"paper":"ok"}';
        self::assertSame($json, $this->paperReturning($json)->get('json', 2));
        self::assertSame($json, $this->paperNotExporting()->get('json', 2), 'served from the cache');
    }

    public function testSuccessfulJsonExportIsServedFromCache(): void
    {
        $json = '{"paper":"cached"}';
        $this->paperReturning($json)->get('json', 2);

        self::assertSame($json, $this->paperNotExporting()->get('json', 2));
    }

    public function testEachVersionIsServedItsOwnExport(): void
    {
        $this->paperReturning('{"version":1}', 11)->get('json', 2);

        self::assertSame('{"version":2}', $this->paperReturning('{"version":2}', 12)->get('json', 2));
        self::assertSame('{"version":1}', $this->paperNotExporting(11)->get('json', 2));
    }

    public function testDeletingAMethodDropsItForEveryVersion(): void
    {
        $this->paperReturning('{"version":1}', 11)->get('json', 2);
        $this->paperReturning('{"version":2}', 12)->get('json', 2);

        Episciences_Paper::deleteMetadataCache(self::PAPER_ID, 'getCrossref');
        self::assertSame('{"version":1}', $this->paperNotExporting(11)->get('json', 2), 'another method is dropped only');

        Episciences_Paper::deleteMetadataCache(self::PAPER_ID, 'getJsonV2');
        self::assertSame('{"fresh":1}', $this->paperReturning('{"fresh":1}', 11)->get('json', 2));
        self::assertSame('{"fresh":2}', $this->paperReturning('{"fresh":2}', 12)->get('json', 2));
    }

    public function testDeletingAllTheMetadataOfAPaperDropsEveryMethod(): void
    {
        $this->paperReturning('{"version":1}', 11)->get('json', 2);

        Episciences_Paper::deleteAllMetadataCache(self::PAPER_ID);

        self::assertSame('{"fresh":1}', $this->paperReturning('{"fresh":1}', 11)->get('json', 2));
    }

    private function paperReturning(?string $output, int $docId = 10, string $method = 'toJson'): Episciences_Paper&MockObject
    {
        $paper = $this->paperMock($docId, $method);
        $paper->method($method)->willReturn($output);

        return $paper;
    }

    /**
     * A version whose export must come from the cache
     */
    private function paperNotExporting(int $docId = 10, string $method = 'toJson'): Episciences_Paper&MockObject
    {
        $paper = $this->paperMock($docId, $method);
        $paper->expects(self::never())->method($method);

        return $paper;
    }

    private function paperMock(int $docId, string $method): Episciences_Paper&MockObject
    {
        $paper = $this->getMockBuilder(Episciences_Paper::class)
            ->disableOriginalConstructor()
            ->onlyMethods([$method, 'getPaperid', 'getDocid', 'isPublished'])
            ->getMock();
        $paper->method('getPaperid')->willReturn(self::PAPER_ID);
        $paper->method('getDocid')->willReturn($docId);
        $paper->method('isPublished')->willReturn(false);

        return $paper;
    }
}
