<?php

declare(strict_types=1);

namespace unit\scripts;

use JsonException;
use PHPUnit\Framework\TestCase;
use RemoveCitationOrcidsCommand;

require_once __DIR__ . '/../../../scripts/Command/Bootstrapper.php';
require_once __DIR__ . '/../../../scripts/Command/AbstractCommand.php';
require_once __DIR__ . '/../../../scripts/RemoveCitationOrcidsCommand.php';

class RemoveCitationOrcidsCommandTest extends TestCase
{
    private ?RemoveCitationOrcidsCommand $command = null;

    protected function setUp(): void
    {
        $this->command = new RemoveCitationOrcidsCommand();
    }

    /**
     * @param array<int|string, array<string, string>> $citations
     */
    private static function json(array $citations): string
    {
        return json_encode($citations, JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public function testCommandDefinition(): void
    {
        $definition = $this->command->getDefinition();

        self::assertSame('citations:remove-orcids', $this->command->getName());
        self::assertTrue($definition->getOption('docid')->isValueRequired());
        self::assertSame(RemoveCitationOrcidsCommand::DEFAULT_BUFFER, $definition->getOption('buffer')->getDefault());
        self::assertFalse($definition->getOption('dry-run')->acceptValue());
        self::assertFalse($definition->getOption('update-document')->acceptValue());
    }

    public function testCleanCitationJsonRemovesOrcidsAndKeepsTheOtherFields(): void
    {
        $json = self::json([
            ['author' => 'Doe, John, 0000-0001-2345-678X; Roe, Ann', 'title' => 'Été 2024', 'doi' => '10.1234/a/b', 'year' => '2024'],
            ['author' => 'Smith, Jane, 0000-0002-9193-9560', 'title' => 'Second'],
        ]);

        $expected = self::json([
            ['author' => 'Doe, John; Roe, Ann', 'title' => 'Été 2024', 'doi' => '10.1234/a/b', 'year' => '2024'],
            ['author' => 'Smith, Jane', 'title' => 'Second'],
        ]);

        self::assertSame($expected, $this->command->cleanCitationJson($json));
    }

    public function testCleanCitationJsonReturnsNullWithoutOrcid(): void
    {
        // An ORCID-shaped string outside the authors is not an author ORCID: the row is left as is
        $json = self::json([['author' => 'Doe, John', 'title' => 'Dataset 0000-0001-2345-6789']]);

        self::assertNull($this->command->cleanCitationJson($json));
    }

    public function testCleanCitationJsonIgnoresEntriesWithoutAuthor(): void
    {
        $json = self::json([['title' => 'No author'], ['author' => 'Doe, John, 0000-0001-2345-6789']]);

        self::assertSame(
            self::json([['title' => 'No author'], ['author' => 'Doe, John']]),
            $this->command->cleanCitationJson($json)
        );
    }

    public function testCleanCitationJsonThrowsOnInvalidJson(): void
    {
        $this->expectException(JsonException::class);

        $this->command->cleanCitationJson('{not json');
    }

    public function testComputeUpdatesReturnsOnlyRowsToRewriteAndReportsInvalidJson(): void
    {
        $rows = [
            ['id' => 1, 'docid' => 10, 'citation' => self::json([['author' => 'Doe, John, 0000-0001-2345-6789']])],
            ['id' => 2, 'docid' => 20, 'citation' => self::json([['author' => 'Roe, Ann']])],
            ['id' => 3, 'docid' => 30, 'citation' => '{broken'],
        ];

        $result = $this->command->computeUpdates($rows);

        self::assertSame(
            [1 => ['docid' => 10, 'citation' => self::json([['author' => 'Doe, John']]), 'original' => $rows[0]['citation']]],
            $result['updates']
        );
        self::assertSame([3], $result['invalid']);
    }

    public function testValidateBuffer(): void
    {
        self::assertSame(100, $this->command->validateBuffer('100'));
        self::assertSame(RemoveCitationOrcidsCommand::DEFAULT_BUFFER, $this->command->validateBuffer('0'));
        self::assertSame(RemoveCitationOrcidsCommand::DEFAULT_BUFFER, $this->command->validateBuffer('abc'));
        self::assertSame(RemoveCitationOrcidsCommand::DEFAULT_BUFFER, $this->command->validateBuffer(null));
    }
}
