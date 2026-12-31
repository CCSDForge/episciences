<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper\TemporaryVersion;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Links to the files of a temporary version, served under the prefix of the journal.
 *
 * PREFIX_URL is "/" in the test suite, which would hide a missing prefix: the links are built in another PHP process,
 * where it is the prefix of a journal.
 */
final class FileLinksJournalPrefixTest extends TestCase
{
    private const string PAPER = <<<'PHP'
        define('PREFIX_URL', '/dev/');
        require 'tests/bootstrap.php';
        $paper = new Episciences_Paper();
        $paper->setDocid(34);
        $paper->setRepoid(0);
        $paper->setIdentifier('12/a.pdf');
        echo PHP_EOL;
        PHP;

    /**
     * @return iterable<string, array{string}>
     */
    public static function links(): iterable
    {
        yield 'download button' => [
            'preg_match(\'/href="([^"]+)"/\', '
            . '(new Episciences\Paper\TemporaryVersion\ManuscriptDownloadButton())->render($paper, true), $match); echo $match[1];',
        ];
        yield 'files panel' => ['echo Episciences\Paper\Files\FilesPanel::forPaper($paper, false, true)->rows[0]->url;'];
        yield 'download in the files panel' => [
            'echo Episciences\Paper\Files\FilesPanel::forPaper($paper, false, true)->rows[0]->downloadUrl;',
        ];
    }

    #[DataProvider('links')]
    public function testLinkCarriesTheJournalPrefix(string $code): void
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-r', self::PAPER . $code],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            dirname(__DIR__, 6)
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        // public/const.php warns that PREFIX_URL is already defined: the link is on the last line
        $lines = explode(PHP_EOL, $output);
        self::assertSame('/dev/tmp_files/12/a.pdf', end($lines));
    }
}
