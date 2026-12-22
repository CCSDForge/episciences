<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport\Hal;

/**
 * HAL record of a published article, reduced to the elements HAL gives for the authors, texts and links
 */
final class ArticleTei
{
    public const PAPER_DOI = '10.12345/test.1';

    public static function xml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<TEI xmlns="http://www.tei-c.org/ns/1.0"><text><body><listBibl><biblFull>
<titleStmt>
  <title xml:lang="fr">Notes sur la machine &amp; ses calculs</title>
  <title xml:lang="en">Notes on the
    Analytical Engine</title>
  <title type="sub" xml:lang="en">A subtitle</title>
  <author role="aut"><persName><forename type="first">Ada</forename><forename type="middle">K</forename><surname>Lovelace</surname></persName>
    <email type="md5">0123456789abcdef0123456789abcdef</email><email type="domain">example.org</email>
    <idno type="idhal" notation="string">ada-lovelace</idno><idno type="idhal" notation="numeric">12</idno>
    <idno type="halauthorid" notation="string">34-12</idno>
    <idno type="ORCID">https://orcid.org/0000-0002-1825-0097</idno>
    <affiliation ref="#struct-1001"/><affiliation ref="#struct-1002"/></author>
  <author role="crp"><persName><forename type="first">Charles</forename><surname>Babbage</surname></persName></author>
  <editor role="depositor"><persName><forename>Ada</forename><surname>Lovelace</surname></persName><email type="md5">0123456789abcdef0123456789abcdef</email></editor>
</titleStmt>
<sourceDesc><biblStruct><analytic><title xml:lang="en">Notes on the Analytical Engine</title></analytic>
  <monogr><idno type="halJournalId">777</idno><title level="j">Journal of Tests</title>
    <imprint><biblScope unit="volume">Volume 9</biblScope><biblScope unit="pp">100-120</biblScope><date type="datePub">2026-01-02</date></imprint></monogr>
  <idno type="doi">10.12345/test.1</idno><ref type="publisher">https://publisher.example.org/1</ref></biblStruct></sourceDesc>
<profileDesc><langUsage><language ident="en">English</language></langUsage>
  <textClass><keywords scheme="author"><term xml:lang="en">engine</term><term xml:lang="fr">machine</term></keywords>
    <classCode scheme="halDomain" n="spi.meca">Mechanics</classCode><classCode scheme="halDomain" n="math">Mathematics</classCode>
    <classCode scheme="halTypology" n="ART">Journal articles</classCode></textClass>
  <abstract xml:lang="en"><p>The engine weaves&lt;br&gt;algebraic patterns.</p></abstract></profileDesc>
</biblFull></listBibl></body>
<back><listOrg type="structures"><org type="laboratory" xml:id="struct-1001" status="VALID"><orgName>Analytical Society</orgName><orgName type="acronym">AS</orgName></org></listOrg></back>
</text></TEI>
XML;
    }
}
