<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences_Editor;
use Episciences_Section;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_Controller_Router_Rewrite;
use Zend_View;

/**
 * Editors of a section (public page): their names link to their profile by UUID, never by UID.
 */
final class SectionEditorsProfileLinksViewTest extends ControllerTestCase
{
    private const string UUID = '0f8fad5b-d9cb-469f-a165-70867728950e';
    private const int EDITOR_UID = 1804044;

    protected function setUp(): void
    {
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if ($router instanceof Zend_Controller_Router_Rewrite && !$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        Zend_Controller_Front::getInstance()->setRequest($this->getRequest());

        // The editor holds a public role in the journal
        $this->db->respondTo('/ROLEID IN \(/', [['FOUND' => '1']]);
    }

    public function testAnonymousVisitorGetsTheProfileLinkOfTheEditor(): void
    {
        $editor = new Episciences_Editor(['UID' => self::EDITOR_UID]);
        $editor->setUuid(self::UUID);
        $editor->setScreenName('Ada & Editor');
        $editor->setLastname('Editor');

        $section = new Episciences_Section();
        $section->setEditors([self::EDITOR_UID => $editor]);

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences\\View\\Helper\\');
        $view->section = $section;

        $html = $view->render('partials/section_list_editors.phtml');

        self::assertStringContainsString('href="/user/view/uuid/' . self::UUID . '"', $html);
        self::assertStringContainsString('data-profile-card="/user/card/uuid/' . self::UUID . '"', $html);
        self::assertStringContainsString('Ada &amp; Editor</a>', $html);
        self::assertStringNotContainsString((string)self::EDITOR_UID, $html);
    }
}
