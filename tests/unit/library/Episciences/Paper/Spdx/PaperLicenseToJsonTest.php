<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper\Spdx;

use Episciences\Paper\Spdx\LicenseManager;
use Episciences_Paper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * Episciences_Paper::completeInfoLicense() adds the SPDX license label ("name")
 * to the AccessIndicators license_ref entries when building JSON-V2.
 */
final class PaperLicenseToJsonTest extends TestCase
{
    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;

    protected function setUp(): void
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        LicenseManager::clearCache();
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
        LicenseManager::clearCache();
    }

    /**
     * @return Zend_Db_Adapter_Abstract&MockObject
     */
    private function createStubAdapter(): Zend_Db_Adapter_Abstract
    {
        if (!$this->previousAdapter instanceof Zend_Db_Adapter_Abstract) {
            self::fail('Default Zend_Db adapter is not initialized.');
        }

        $adapter = $this->getMockBuilder($this->previousAdapter::class)
            ->setConstructorArgs([$this->previousAdapter->getConfig()])
            ->onlyMethods(['fetchCol', 'fetchOne'])
            ->getMock();

        Zend_Db_Table_Abstract::setDefaultAdapter($adapter);

        return $adapter;
    }

    /**
     * Decode a Crossref-like journal_article the way Episciences_Paper::toJson() does.
     *
     * @return array<string, mixed>
     */
    private function decodedCrossref(string $programsXml): array
    {
        $xml = '<doi_batch><body><journal><journal_article>'
            . $programsXml
            . '</journal_article></journal></body></doi_batch>';

        /** @var array<string, mixed> $decoded */
        $decoded = (new XmlEncoder())->decode($xml, 'xml');

        return $decoded;
    }

    private function accessIndicatorsXml(string $licenseUrl): string
    {
        return '<program name="AccessIndicators">'
            . '<free_to_read start_date="2026-09-04"/>'
            . '<license_ref applies_to="am" start_date="2026-09-04">' . $licenseUrl . '</license_ref>'
            . '<license_ref applies_to="vor" start_date="2026-09-04">' . $licenseUrl . '</license_ref>'
            . '<license_ref applies_to="tdm" start_date="2026-09-04">' . $licenseUrl . '</license_ref>'
            . '</program>';
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function completeLicense(array $data): array
    {
        $method = new ReflectionMethod(Episciences_Paper::class, 'completeInfoLicense');
        $method->invokeArgs(new Episciences_Paper(), [&$data]);

        return $data;
    }

    public function testLicenseNameAddedWhenFundrefPrecedesAccessIndicators(): void
    {
        $adapter = $this->createStubAdapter();
        $adapter->expects(self::never())->method('fetchCol');
        $adapter->expects(self::once())
            ->method('fetchOne')
            ->willReturn('Creative Commons Attribution 4.0 International');

        $data = $this->decodedCrossref(
            '<program name="fundref"><assertion name="fundgroup"><assertion name="funder_name">NSERC</assertion></assertion></program>'
            . $this->accessIndicatorsXml('https://spdx.org/licenses/CC-BY-4.0.html')
            . '<program><related_item/></program>'
        );

        $result = $this->completeLicense($data);
        $programs = $result['body']['journal']['journal_article']['program'];

        self::assertSame('fundref', $programs[0]['@name']);
        self::assertArrayNotHasKey('name', $programs[0]);
        self::assertSame('AccessIndicators', $programs[1]['@name']);

        foreach ($programs[1]['license_ref'] as $index => $licenseRef) {
            self::assertSame(
                'Creative Commons Attribution 4.0 International',
                $licenseRef['name'],
                sprintf('license_ref[%d] (%s) should carry the license name', $index, $licenseRef['@applies_to'])
            );
        }

        self::assertArrayHasKey('related_item', $programs[2]);
    }

    public function testLicenseNameAddedWhenAccessIndicatorsIsFirstProgram(): void
    {
        $adapter = $this->createStubAdapter();
        $adapter->expects(self::never())->method('fetchCol');
        $adapter->expects(self::once())
            ->method('fetchOne')
            ->willReturn('Creative Commons Attribution 4.0 International');

        $data = $this->decodedCrossref(
            $this->accessIndicatorsXml('https://spdx.org/licenses/CC-BY-4.0.html')
            . '<program><related_item/></program>'
        );

        $result = $this->completeLicense($data);
        $licenseRefs = $result['body']['journal']['journal_article']['program'][0]['license_ref'];

        foreach ($licenseRefs as $licenseRef) {
            self::assertSame('Creative Commons Attribution 4.0 International', $licenseRef['name']);
        }
    }

    public function testLicenseNameAddedForSingleProgramAndSingleLicenseRef(): void
    {
        $adapter = $this->createStubAdapter();
        $adapter->expects(self::never())->method('fetchCol');
        $adapter->expects(self::once())
            ->method('fetchOne')
            ->willReturn('MIT License');

        $data = $this->decodedCrossref(
            '<program name="AccessIndicators"><license_ref applies_to="vor">https://spdx.org/licenses/MIT.html</license_ref></program>'
        );

        $result = $this->completeLicense($data);
        $licenseRef = $result['body']['journal']['journal_article']['program']['license_ref'];

        self::assertSame('MIT License', $licenseRef['name']);
    }

    public function testNonSpdxLicenseUrlIsResolvedToLicenseName(): void
    {
        $adapter = $this->createStubAdapter();
        $adapter->expects(self::once())
            ->method('fetchCol')
            ->willReturn(['CC-BY-4.0', 'MIT']);
        $adapter->expects(self::once())
            ->method('fetchOne')
            ->willReturn('Creative Commons Attribution 4.0 International');

        $data = $this->decodedCrossref(
            $this->accessIndicatorsXml('https://creativecommons.org/licenses/by/4.0/')
        );

        $result = $this->completeLicense($data);
        $licenseRefs = $result['body']['journal']['journal_article']['program']['license_ref'];

        foreach ($licenseRefs as $licenseRef) {
            self::assertSame('Creative Commons Attribution 4.0 International', $licenseRef['name']);
        }
    }

    public function testUnrecognizedLicenseUrlGetsEmptyName(): void
    {
        $adapter = $this->createStubAdapter();
        $adapter->expects(self::once())
            ->method('fetchCol')
            ->willReturn(['CC-BY-4.0', 'MIT']);
        $adapter->expects(self::never())->method('fetchOne');

        $data = $this->decodedCrossref(
            $this->accessIndicatorsXml('https://arxiv.org/licenses/nonexclusive-distrib/1.0')
        );

        $result = $this->completeLicense($data);
        $licenseRefs = $result['body']['journal']['journal_article']['program']['license_ref'];

        foreach ($licenseRefs as $licenseRef) {
            self::assertSame('', $licenseRef['name']);
        }
    }

    public function testUnknownSpdxCodeInSpdxUrlGetsEmptyName(): void
    {
        $adapter = $this->createStubAdapter();
        $adapter->expects(self::never())->method('fetchCol');
        $adapter->expects(self::once())
            ->method('fetchOne')
            ->willReturn(false);

        $data = $this->decodedCrossref(
            '<program name="AccessIndicators"><license_ref applies_to="vor">https://spdx.org/licenses/UNKNOWN-9.9.html</license_ref></program>'
        );

        $result = $this->completeLicense($data);
        $licenseRef = $result['body']['journal']['journal_article']['program']['license_ref'];

        self::assertSame('', $licenseRef['name']);
    }

    public function testNothingChangesWithoutAccessIndicatorsLicenseRef(): void
    {
        $adapter = $this->createStubAdapter();
        $adapter->expects(self::never())->method('fetchCol');
        $adapter->expects(self::never())->method('fetchOne');

        $data = $this->decodedCrossref(
            '<program name="fundref"><assertion name="fundgroup"><assertion name="funder_name">NSERC</assertion></assertion></program>'
            . '<program><related_item/></program>'
        );

        self::assertSame($data, $this->completeLicense($data));
    }

    public function testLicenseRefOutsideAccessIndicatorsIsIgnored(): void
    {
        $adapter = $this->createStubAdapter();
        $adapter->expects(self::never())->method('fetchCol');
        $adapter->expects(self::once())
            ->method('fetchOne')
            ->willReturn('Creative Commons Attribution 4.0 International');

        $data = $this->decodedCrossref(
            '<program><license_ref applies_to="vor">https://spdx.org/licenses/MIT.html</license_ref></program>'
            . $this->accessIndicatorsXml('https://spdx.org/licenses/CC-BY-4.0.html')
        );

        $result = $this->completeLicense($data);
        $programs = $result['body']['journal']['journal_article']['program'];

        self::assertArrayNotHasKey('name', $programs[0]['license_ref']);

        foreach ($programs[1]['license_ref'] as $licenseRef) {
            self::assertSame('Creative Commons Attribution 4.0 International', $licenseRef['name']);
        }
    }
}
