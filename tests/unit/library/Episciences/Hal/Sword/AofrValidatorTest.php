<?php

declare(strict_types=1);

namespace unit\library\Episciences\Hal\Sword;

use Episciences\Hal\Sword\AofrValidator;
use PHPUnit\Framework\TestCase;

final class AofrValidatorTest extends TestCase
{
    private const TEI = <<<'XML'
<TEI xmlns="http://www.tei-c.org/ns/1.0"><text><body><listBibl><biblFull>
  <titleStmt><title xml:lang="en">Open Review of "Notes"</title>
    <author role="crp"><persName><forename type="first">Ada</forename><surname>Lovelace</surname></persName>
      <idno type="ORCID">https://orcid.org/0000-0002-1825-0097</idno><affiliation ref="#struct-1"/></author></titleStmt>
  <editionStmt><edition><ref type="file" subtype="author" n="1" target="report.pdf" id="file-1"/></edition></editionStmt>
  <publicationStmt><availability><licence target="https://creativecommons.org/licenses/by/4.0/"><ref corresp="#file-1"/></licence></availability></publicationStmt>
  <sourceDesc><biblStruct><analytic><title xml:lang="en">Open Review of "Notes"</title>
    <author role="crp"><persName><forename type="first">Ada</forename><surname>Lovelace</surname></persName></author></analytic>
    <monogr><imprint><date type="datePub">2026-01-02</date></imprint></monogr>
    <relatedItem type="Reviews" target="https://doi.org/10.1234/example"/></biblStruct></sourceDesc>
  <profileDesc><langUsage><language ident="en"/></langUsage><textClass><classCode scheme="halDomain" n="math"/>
    <classCode scheme="halTypology" n="OTHER"/></textClass></profileDesc>
</biblFull></listBibl></body></text></TEI>
XML;

    public function testAValidTeiHasNoError(): void
    {
        self::assertSame([], (new AofrValidator())->validate(self::TEI));
    }

    public function testAnUnknownElementIsRefused(): void
    {
        $errors = (new AofrValidator())->validate(str_replace('<profileDesc>', '<unknown/><profileDesc>', self::TEI));

        self::assertNotSame([], $errors);
        self::assertStringContainsString('unknown', $errors[0]);
    }

    public function testSomethingElseThanXmlIsRefused(): void
    {
        self::assertNotSame([], (new AofrValidator())->validate('not XML'));
        self::assertNotSame([], (new AofrValidator())->validate(''));
    }

    public function testErrorsOfLibxmlAreLeftAsTheyWere(): void
    {
        $previous = libxml_use_internal_errors(false);
        (new AofrValidator())->validate('not XML');

        self::assertFalse(libxml_use_internal_errors($previous));
    }
}
