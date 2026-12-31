<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences_Acl;
use Episciences_View_Helper_PaperFilter;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_Form_Element_Multiselect;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

/**
 * Section field of the filters of the lists of papers
 */
final class PaperFilterSectionNamesTest extends ControllerTestCase
{
    private function sectionField(string $name): Zend_Form_Element_Multiselect
    {
        // Used by the view and, by default, by the form elements
        Zend_Registry::set('Zend_Translate', new Zend_Translate([
            'adapter' => 'array',
            'content' => ['Rubrique' => 'Section', 'Toutes' => 'All'],
            'locale' => 'en',
            'disableNotices' => true,
        ]));
        $this->givenJournal();
        $titles = json_encode(['en' => $name, 'fr' => $name], JSON_THROW_ON_ERROR);
        $this->db->respondTo('/FROM `SECTION`/', [['SID' => 4, 'RVID' => RVID, 'POSITION' => 1, 'titles' => $titles, 'descriptions' => null]]);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);

        $request = $this->getRequest();
        $request->setControllerName('paper')->setActionName('submitted');
        Zend_Controller_Front::getInstance()->setRequest($request);

        $view = new Zend_View();
        $helper = new Episciences_View_Helper_PaperFilter();
        $helper->setView($view);
        $field = $helper->PaperFilter()->getElement('sid');
        self::assertInstanceOf(Zend_Form_Element_Multiselect::class, $field);
        $field->setView($view);

        return $field;
    }

    public function testTheNamesAreNotTranslatedButTheLabelsAre(): void
    {
        $field = $this->sectionField('Rubrique');

        self::assertSame('Rubrique', $field->getMultiOption('4'));
        self::assertSame('All', $field->getMultiOption(''));
        self::assertSame('Section', $field->getLabel());
    }

    public function testTheNamesAreEscapedOnce(): void
    {
        $html = $this->sectionField('<b>1</b> & Co')->render();

        self::assertStringContainsString('>&lt;b&gt;1&lt;/b&gt; &amp; Co</option>', $html);
    }
}
