<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Paper;
use Episciences_Submit;
use PaperController;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionClass;
use ReflectionMethod;
use unit\modules\ControllerTestCase;

/**
 * Saving a temporary version (PaperController::saveTmpPaper()): its JSON document, first built before the insertion
 * from a clone of the previous version, is rebuilt from the stored one.
 */
final class PaperControllerSaveTmpPaperTest extends ControllerTestCase
{
    private const PREVIOUS_DOCID = 999010;
    private const DOCID = 999011;

    /** @var list<string> */
    private array $steps = [];

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'PaperController');
    }

    protected function setUp(): void
    {
        $this->steps = [];
        Episciences_Submit::setJsonDocumentRefresher(function (int $docId): bool {
            $this->steps[] = 'refresh ' . $docId;
            return true;
        });
    }

    protected function tearDown(): void
    {
        Episciences_Submit::setJsonDocumentRefresher(null);
    }

    public function testDocumentIsRebuiltAfterTheSaveAndTheSecondaryVolumes(): void
    {
        self::assertTrue($this->saveTmpPaper($this->tmpPaper(true)));

        self::assertSame(['save', 'volumes', 'refresh ' . self::DOCID], $this->steps);
    }

    public function testNothingIsRebuiltWhenTheSaveFails(): void
    {
        self::assertFalse($this->saveTmpPaper($this->tmpPaper(false)));

        self::assertSame(['save'], $this->steps);
    }

    private function saveTmpPaper(Episciences_Paper $tmpPaper): bool
    {
        $controller = (new ReflectionClass(PaperController::class))->newInstanceWithoutConstructor();

        return (new ReflectionMethod(PaperController::class, 'saveTmpPaper'))
            ->invoke($controller, $tmpPaper, self::PREVIOUS_DOCID);
    }

    private function tmpPaper(bool $saved): Episciences_Paper&MockObject
    {
        $paper = $this->getMockBuilder(Episciences_Paper::class)
            ->onlyMethods(['save', 'getDocid', 'getOtherVolumes', 'saveOtherVolumes'])
            ->getMock();
        $paper->method('getDocid')->willReturn(self::DOCID);
        $paper->method('getOtherVolumes')->willReturn(['a volume']);
        $paper->method('save')->willReturnCallback(function () use ($saved): bool {
            $this->steps[] = 'save';
            return $saved;
        });
        $paper->method('saveOtherVolumes')->willReturnCallback(function (): void {
            $this->steps[] = 'volumes';
        });

        return $paper;
    }
}
