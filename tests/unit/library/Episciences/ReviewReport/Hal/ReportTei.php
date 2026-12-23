<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport\Hal;

/**
 * HAL record of a review report, as the OAI-PMH server of HAL gives it
 */
final class ReportTei
{
    public static function xml(
        string $title = 'Open Review of "Notes on the engine"',
        string $type = 'OTHER',
        bool $hasFile = true,
        string $doi = '',
        string $produced = '2026',
    ): string {
        $title = htmlspecialchars($title, ENT_XML1);
        $file = $hasFile ? '<ref type="file" target="https://hal.science/hal-01234567v2/document"><date notBefore="2026-03-01"/></ref>' : '';
        $doi = $doi === '' ? '' : '<idno type="doi">' . $doi . '</idno>';
        $author = '<author role="aut"><persName><forename type="first">Ada</forename><surname>Lovelace</surname></persName>'
            . '<email type="md5">0123456789abcdef0123456789abcdef</email><idno type="ORCID">https://orcid.org/0000-0002-1825-0097</idno></author>'
            . '<author role="aut"><persName><forename type="first">Grace</forename><surname>Hopper</surname></persName></author>';

        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<TEI xmlns="http://www.tei-c.org/ns/1.0" version="1.1">
<teiHeader><fileDesc><titleStmt><title>HAL TEI export of hal-01234567v2</title></titleStmt>
<publicationStmt><distributor>CCSD</distributor><availability status="restricted"><licence target="https://creativecommons.org/publicdomain/zero/1.0/">CC0</licence></availability><date when="2026-04-01T00:00:00+01:00"/></publicationStmt>
<sourceDesc><p part="N">HAL API Platform</p></sourceDesc></fileDesc></teiHeader>
<text><body><listBibl><biblFull>
<titleStmt><title xml:lang="en">$title</title>$author</titleStmt>
<editionStmt><edition n="v1"><date type="whenSubmitted">2026-01-01 10:00:00</date></edition>
<edition n="v2" type="current"><date type="whenSubmitted">2026-03-01 10:00:00</date><date type="whenReleased">2026-03-02 10:00:00</date><date type="whenProduced">$produced</date>$file</edition></editionStmt>
<publicationStmt><distributor>CCSD</distributor><idno type="halId">hal-01234567</idno><idno type="halUri">https://hal.science/hal-01234567</idno>
<availability status="restricted"><licence target="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0<ref corresp="#file-1"/></licence></availability></publicationStmt>
<seriesStmt><idno type="stamp" n="CNRS">CNRS</idno></seriesStmt>
<notesStmt><note type="popular" n="0">No</note></notesStmt>
<sourceDesc><biblStruct><analytic><title xml:lang="en">$title</title>$author</analytic>
<monogr><title level="j">Journal of Tests</title><imprint><date type="datePub">2026</date></imprint></monogr>$doi</biblStruct></sourceDesc>
<profileDesc><langUsage><language ident="en">English</language></langUsage>
<textClass><classCode scheme="halDomain" n="math">Mathematics</classCode><classCode scheme="halTypology" n="$type">Type</classCode></textClass></profileDesc>
</biblFull></listBibl></body></text></TEI>
XML;
    }
}
