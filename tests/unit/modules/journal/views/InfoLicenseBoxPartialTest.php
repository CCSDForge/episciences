<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences_Paper;
use PHPUnit\Framework\TestCase;
use Zend_View;

/**
 * Rendering tests for paper/info-license-box.phtml (license alert on the paper management page)
 */
final class InfoLicenseBoxPartialTest extends TestCase
{
    private const PARTIAL = 'paper/info-license-box.phtml';

    /**
     * @return array<string, array{bool, bool, string}>
     */
    public static function missingLicenseProvider(): array
    {
        return [
            'HAL copyright notice, published' => [true, true, "indique « protégé par le droit d'auteur/autrice ». Merci de préciser sa licence."],
            'HAL copyright notice, not published' => [true, false, "indique « protégé par le droit d'auteur/autrice » pour cette publication"],
            'no license at all, published' => [false, true, 'Cette publication est en ligne sans licence : merci de préciser sa licence.'],
            'no license at all, not published' => [false, false, 'Merci de préciser la licence pour cette publication avant sa mise en ligne.'],
        ];
    }

    /**
     * The alert is kept for the HAL copyright notice, with a message that tells it apart from a missing license
     *
     * @dataProvider missingLicenseProvider
     */
    public function testMissingLicenseAlert(bool $isAllRightsReserved, bool $isPublished, string $expected): void
    {
        $html = $this->render(Episciences_Paper::LICENSE_CHECK_MISSING, $isAllRightsReserved, $isPublished);

        $this->assertStringContainsString('Licence manquante', $html);
        $this->assertStringContainsString($expected, $html);
    }

    /**
     * "No license", chosen by the journal: no alert
     */
    public function testNoAlertWithoutLicenseProblem(): void
    {
        $this->assertSame('', trim($this->render(null, true, true)));
    }

    private function render(?string $status, bool $isAllRightsReserved, bool $isPublished): string
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getLicenseCheckStatus')->willReturn($status);
        $paper->method('isAllRightsReserved')->willReturn($isAllRightsReserved);
        $paper->method('isPublished')->willReturn($isPublished);
        $paper->method('getDocid')->willReturn(42);

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');

        return (string)$view->partial(self::PARTIAL, ['paper' => $paper]);
    }
}
