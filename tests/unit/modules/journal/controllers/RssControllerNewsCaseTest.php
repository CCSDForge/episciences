<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Rss;
use ReflectionClass;
use ReflectionProperty;
use RssController;
use unit\modules\ControllerTestCase;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Response_HttpTestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;
use Zend_Layout;
use Zend_Registry;
use Zend_Translate;
use Zend_Translate_Adapter_Array;

require_once APPLICATION_PATH . '/modules/journal/controllers/RssController.php';

/**
 * Case-insensitive handling of RSS action names in RssController and Episciences_Rss.
 */
final class RssControllerNewsCaseTest extends ControllerTestCase
{
    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;
    private mixed $previousTranslate = null;
    private mixed $previousLanguages = null;

    protected function setUp(): void
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->previousTranslate = Zend_Registry::isRegistered('Zend_Translate') ? Zend_Registry::get('Zend_Translate') : null;
        $this->previousLanguages = Zend_Registry::isRegistered('languages') ? Zend_Registry::get('languages') : null;
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
        if ($this->previousTranslate !== null) {
            Zend_Registry::set('Zend_Translate', $this->previousTranslate);
        }
        if ($this->previousLanguages !== null) {
            Zend_Registry::set('languages', $this->previousLanguages);
        }
    }

    public function testInitDisablesLayoutAndRendererForMixedCaseNewsAction(): void
    {
        $request = $this->getRequest();
        $request->setActionName('News');

        $controller = new RssController($request, new Zend_Controller_Response_HttpTestCase());
        $controller->init();

        self::assertFalse(Zend_Layout::getMvcInstance()?->isEnabled() ?? false);
        self::assertTrue(Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->getNoRender());
    }

    public function testEpisciencesRssAcceptsMixedCaseNewsActionWithoutFatalError(): void
    {
        $this->givenJournal();
        Zend_Registry::set('languages', ['en']);
        Zend_Registry::set('Zend_Translate', new Zend_Translate([
            'adapter' => Zend_Translate_Adapter_Array::class,
            'content' => ['Dernières actualités' => 'Latest news'],
            'locale' => 'en',
        ]));

        ob_start();
        try {
            $rss = new Episciences_Rss(['action' => 'News', 'max' => 5]);
        } finally {
            $xml = (string)ob_get_clean();
        }

        self::assertInstanceOf(Episciences_Rss::class, $rss);
        self::assertStringContainsString('<rss', $xml);
    }
}
