<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper\TemporaryVersion;

use Episciences\Paper\TemporaryVersion\FileList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileListTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function identifierProvider(): iterable
    {
        yield 'list' => ['12/["a.pdf","b.docx"]', ['a.pdf', 'b.docx']];
        yield 'object left by a failed upload' => ['12/{"1":"a.pdf"}', ['a.pdf']];
        yield 'oldest versions: a bare name' => ['12/a.pdf', ['a.pdf']];
        yield 'bare name starting with a bracket' => ['12/[v2] a.pdf', ['[v2] a.pdf']];
        yield 'empty list' => ['12/[]', []];
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('identifierProvider')]
    public function testReadsTheNames(string $identifier, array $names): void
    {
        $files = FileList::fromIdentifier($identifier);

        self::assertNotNull($files);
        self::assertSame(12, $files->paperId);
        self::assertSame($names, $files->names);
        self::assertSame(count($names) > 1, $files->hasSeveralFiles());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedIdentifierProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'repository identifier' => ['2401.01234'];
        yield 'no file part' => ['12/'];
        yield 'zero paper' => ['0/a.pdf'];
        yield 'directory part' => ['12/["../a.pdf"]'];
        yield 'not a name' => ['12/[["a.pdf"]]'];
    }

    #[DataProvider('malformedIdentifierProvider')]
    public function testRefusesAMalformedIdentifier(string $identifier): void
    {
        self::assertNull(FileList::fromIdentifier($identifier));
    }

    public function testHasComparesTheExactName(): void
    {
        $files = FileList::fromIdentifier('12/["10","b.pdf"]');

        self::assertTrue($files?->has('10'));
        self::assertFalse($files->has('10.0'));
        self::assertFalse($files->has('B.pdf'));
    }
}
