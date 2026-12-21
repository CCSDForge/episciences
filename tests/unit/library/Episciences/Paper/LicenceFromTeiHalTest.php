<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences_Paper_LicenceManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * License of a HAL TEI: HAL gives a license per file, the license of the main file is chosen
 */
final class LicenceFromTeiHalTest extends TestCase
{
    /**
     * HAL TEI reduced to the elements read (header availability, editions, availability of the record)
     *
     * @param string $currentEditionRefs refs of the current edition
     * @param string $licences licences of the availability of the record
     */
    private static function tei(string $currentEditionRefs, string $licences): string
    {
        return '<?xml version="1.0" encoding="utf-8"?>'
            . '<TEI xmlns="http://www.tei-c.org/ns/1.0"><teiHeader><fileDesc><publicationStmt><availability status="restricted">'
            . '<licence target="https://creativecommons.org/publicdomain/zero/1.0/">CC0 1.0 - Universal</licence>'
            . '</availability></publicationStmt></fileDesc></teiHeader>'
            . '<text><body><listBibl><biblFull><editionStmt>'
            . '<edition n="v1"><ref type="file" subtype="author" n="1" target="https://hal.science/hal-05023608v1/file/old.pdf" id="file-1-1"/></edition>'
            . '<edition n="v2" type="current">' . $currentEditionRefs . '</edition>'
            . '</editionStmt><publicationStmt><availability status="restricted">' . $licences . '</availability></publicationStmt>'
            . '</biblFull></listBibl></body></text></TEI>';
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function teiProvider(): array
    {
        // hal-05023608: main file and annex in CC BY-NC, another author file under HAL Authorization
        $refs05023608 = '<ref type="file" target="https://hal.science/hal-05023608v2/document"/>'
            . '<ref type="file" subtype="author" n="1" target="https://hal.science/hal-05023608v2/file/main.pdf" id="file-5912453-5103508"/>'
            . '<ref type="annex" n="0" target="https://hal.science/hal-05023608v2/file/supp.pdf" id="file-5912453-5103509"/>'
            . '<ref type="file" subtype="author" n="0" target="https://hal.science/hal-05023608v2/file/other.pdf" id="file-5912453-5103507"/>';
        $ccByNc = '<licence target="https://creativecommons.org/licenses/by-nc/4.0/">CC BY-NC 4.0<ref corresp="#file-5912453-5103508"/><ref corresp="#file-5912453-5103509"/></licence>';
        $halAuthorisation = '<licence target="https://about.hal.science/hal-authorisation-v1/">HAL Authorization<ref corresp="#file-5912453-5103507"/></licence>';

        return [
            'license of the main file, listed first' => [self::tei($refs05023608, $ccByNc . $halAuthorisation), 'https://creativecommons.org/licenses/by-nc/4.0'],
            'license of the main file, listed after another one' => [self::tei($refs05023608, $halAuthorisation . $ccByNc), 'https://creativecommons.org/licenses/by-nc/4.0'],
            // hal-05876937: no file with n="1", a single license for the file and the annex
            'without main file: the first license' => [
                self::tei(
                    '<ref type="annex" n="1" target="https://hal.science/hal-05876937v1/file/abstract.pdf" id="file-5876937-5065881"/>'
                    . '<ref type="file" n="0" target="https://hal.science/hal-05876937v1/file/poster.pdf" id="file-5876937-5065882"/>',
                    '<licence target="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0<ref corresp="#file-5876937-5065881"/><ref corresp="#file-5876937-5065882"/></licence>'
                ),
                'https://creativecommons.org/licenses/by/4.0',
            ],
            'license without file references' => [self::tei('', '<licence target="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</licence>'), 'https://creativecommons.org/licenses/by/4.0'],
            'no license: the header license is not the license of the document' => [self::tei($refs05023608, ''), ''],
            'not a TEI' => ['', ''],
        ];
    }

    #[DataProvider('teiProvider')]
    public function testExtractLicenceFromTeiHal(string $tei, string $expected): void
    {
        self::assertSame($expected, Episciences_Paper_LicenceManager::extractLicenceFromTeiHal($tei));
    }
}
