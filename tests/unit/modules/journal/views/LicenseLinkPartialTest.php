<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences_Paper;
use Episciences_Paper_LicenceManager;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;
use Zend_View;

/**
 * Rendering tests for paper/license-link.phtml (license of the paper on the paper management page)
 */
final class LicenseLinkPartialTest extends TestCase
{
    private const PARTIAL = 'paper/license-link.phtml';

    /** DOCIDs outside the range of the test data */
    private const NO_LICENSE = 2000000031;
    private const WITH_LICENSE = 2000000032;
    private const COPYRIGHT = 2000000033;

    private const CC_BY = 'https://creativecommons.org/licenses/by/4.0';

    private ?Zend_Db_Adapter_Abstract $db = null;
    private ?Zend_View $view = null;

    protected function setUp(): void
    {
        $this->db = Zend_Db_Table_Abstract::getDefaultAdapter();

        if ($this->db === null) {
            $this->markTestSkipped('No database adapter.');
        }

        // Rolled back in tearDown()
        $this->db->beginTransaction();

        $where = $this->db->quoteInto('docid IN (?)', [self::NO_LICENSE, self::WITH_LICENSE, self::COPYRIGHT]);
        $this->db->delete(T_PAPER_LICENCES, $where);
        $this->db->delete(T_PAPER_LICENSE_CODE, $where);

        $this->db->insert(T_PAPER_LICENCES, [
            'licence' => Episciences_Paper_LicenceManager::NO_LICENSE,
            'docid' => self::NO_LICENSE,
            'source_id' => 0,
            'uid' => 1,
        ]);
        $this->db->insert(T_PAPER_LICENCES, ['licence' => self::CC_BY, 'docid' => self::WITH_LICENSE, 'source_id' => 1]);
        $this->db->insert(T_PAPER_LICENCES, [
            'licence' => 'http://hal.archives-ouvertes.fr/licences/copyright/',
            'docid' => self::COPYRIGHT,
            'source_id' => 1,
        ]);

        $this->view = new Zend_View();
        $this->view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
    }

    protected function tearDown(): void
    {
        $this->db?->rollBack();
    }

    /**
     * "No license" chosen by the journal: labelled "protected by copyright", to tell it apart from a missing license,
     * as plain text, not a link
     */
    public function testNoLicenseIsLabelledAllRightsReserved(): void
    {
        $html = $this->render(self::NO_LICENSE);

        $this->assertStringContainsString(Episciences_Paper_LicenceManager::NO_LICENSE_LABEL, $html);
        $this->assertStringNotContainsString('href=', $html);
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringContainsString('<span id="paper-license-link">', $html);
    }

    /**
     * HAL copyright notice: no license either, protected by copyright; the notice itself is not shown
     */
    public function testHalCopyrightNoticeIsLabelledAllRightsReserved(): void
    {
        $html = $this->render(self::COPYRIGHT);

        $this->assertStringContainsString(Episciences_Paper_LicenceManager::NO_LICENSE_LABEL, $html);
        $this->assertStringNotContainsString('copyright', $html);
        $this->assertStringNotContainsString('href=', $html);
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringContainsString('<span id="paper-license-link">', $html);
    }

    public function testLicenseIsShownAsALink(): void
    {
        $html = $this->render(self::WITH_LICENSE);

        $this->assertStringContainsString('href="' . self::CC_BY . '"', $html);
        $this->assertStringNotContainsString(Episciences_Paper_LicenceManager::NO_LICENSE_LABEL, $html);
    }

    private function render(int $docId): string
    {
        $paper = new Episciences_Paper(['docid' => $docId]);

        return (string)$this->view?->partial(self::PARTIAL, ['paper' => $paper]);
    }
}
