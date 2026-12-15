<?php

declare(strict_types=1);

namespace unit\library\Episciences\paper;

use DOMDocument;
use DOMXPath;
use Episciences\Paper\Export;
use Episciences_Paper_Tei;
use PHPUnit\Framework\TestCase;

/**
 * License of a paper in the TEI and zbJATS exports: nothing is written without license,
 * and the written elements follow the TEI and JATS content models.
 */
final class LicenseExportTest extends TestCase
{
    private const URL = 'https://creativecommons.org/licenses/by/4.0?a=1&b=2';

    public function testTeiAvailabilityIsOmittedWithoutLicense(): void
    {
        self::assertNull(Episciences_Paper_Tei::createAvailability(new DOMDocument(), '', ''));
    }

    public function testTeiLicenceIsWrappedInAvailability(): void
    {
        $xml = new DOMDocument();
        $availability = Episciences_Paper_Tei::createAvailability($xml, self::URL, 'CC BY 4.0 & more', 'restricted');
        self::assertNotNull($availability);
        $xml->appendChild($availability);

        $reloaded = new DOMDocument();
        self::assertTrue($reloaded->loadXML($xml->saveXML()));

        $xpath = new DOMXPath($reloaded);
        self::assertSame('restricted', $xpath->evaluate('string(/availability/@status)'));
        self::assertSame(1.0, $xpath->evaluate('count(/availability/licence)'));
        self::assertSame(self::URL, $xpath->evaluate('string(/availability/licence/@target)'));
        self::assertSame('CC BY 4.0 & more', $xpath->evaluate('string(/availability/licence)'));
    }

    public function testTeiAvailabilityWithoutStatusAndLabelFallsBackToTheUrl(): void
    {
        $availability = Episciences_Paper_Tei::createAvailability(new DOMDocument(), self::URL, '');

        self::assertNotNull($availability);
        self::assertFalse($availability->hasAttribute('status'));
        self::assertSame(self::URL, $availability->textContent);
    }

    public function testZbjatsLicenseIsOmittedWithoutLicense(): void
    {
        self::assertSame('', Export::zbjatsLicense('', ''));
    }

    public function testZbjatsLicenseHasALicenseParagraph(): void
    {
        $fragment = Export::zbjatsLicense(self::URL, 'CC BY 4.0 <"label">');

        $xml = new DOMDocument();
        self::assertTrue($xml->loadXML(
            '<permissions xmlns:xlink="http://www.w3.org/1999/xlink">' . $fragment . '</permissions>'
        ));

        $xpath = new DOMXPath($xml);
        $xpath->registerNamespace('xlink', 'http://www.w3.org/1999/xlink');
        self::assertSame('open-access', $xpath->evaluate('string(/permissions/license/@license-type)'));
        self::assertSame(self::URL, $xpath->evaluate('string(/permissions/license/@xlink:href)'));
        self::assertSame('CC BY 4.0 <"label">', $xpath->evaluate('string(/permissions/license/license-p)'));
    }

    public function testZbjatsLicenseLabelFallsBackToTheUrl(): void
    {
        self::assertStringContainsString(
            '<license-p>' . htmlspecialchars(self::URL, ENT_XML1) . '</license-p>',
            Export::zbjatsLicense(self::URL, '')
        );
    }
}
