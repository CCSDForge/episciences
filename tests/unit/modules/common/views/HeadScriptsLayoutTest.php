<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use Episciences_Auth;
use Episciences_User;
use Episciences_View_Helper_JQuery_Container;
use Episciences_View_Helper_WebpackAssets;
use PHPUnit\Framework\TestCase;
use Zend_Auth_Storage_Interface;
use Zend_Auth_Storage_NonPersistent;
use Zend_Registry;
use Zend_View;

/**
 * Rendering tests for layout/commons/head_scripts.phtml: jQuery 1.12 and Bootstrap 3.2 JS are only
 * loaded for logged-in users (or when a page requires them); anonymous visitors get the vanilla
 * replacement of the Bootstrap data attributes instead.
 */
final class HeadScriptsLayoutTest extends TestCase
{
    private const string JQUERY_CONTAINER_KEY = 'Episciences_View_Helper_JQuery';

    private const array ENTRIES = ['jquery', 'bootstrap-legacy', 'toast', 'app'];

    private Zend_Auth_Storage_Interface $previousAuthStorage;

    /** @var array<mixed> */
    private array $previousRegistry = [];

    private string $entrypointsFile = '';

    protected function setUp(): void
    {
        $this->previousRegistry = Zend_Registry::getInstance()->getArrayCopy();
        // The jQuery helper keeps its queue in the registry: start from an empty one
        if (Zend_Registry::isRegistered(self::JQUERY_CONTAINER_KEY)) {
            Zend_Registry::getInstance()->offsetUnset(self::JQUERY_CONTAINER_KEY);
        }
        Zend_Registry::set('lang', 'en');

        $this->previousAuthStorage = Episciences_Auth::getInstance()->getStorage();
        Episciences_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());

        $entrypoints = [];
        foreach (self::ENTRIES as $entry) {
            $entrypoints[$entry] = ['js' => ['/build/runtime.js', '/build/' . $entry . '.js']];
        }
        $this->entrypointsFile = (string)tempnam(sys_get_temp_dir(), 'ep_webpack_');
        file_put_contents($this->entrypointsFile, json_encode(['entrypoints' => $entrypoints], JSON_THROW_ON_ERROR));
        Episciences_View_Helper_WebpackAssets::setEntrypointsPath($this->entrypointsFile);
    }

    protected function tearDown(): void
    {
        Episciences_Auth::getInstance()->clearIdentity();
        Episciences_Auth::getInstance()->setStorage($this->previousAuthStorage);
        Zend_Registry::getInstance()->exchangeArray($this->previousRegistry);

        Episciences_View_Helper_WebpackAssets::setEntrypointsPath('');
        if (is_file($this->entrypointsFile)) {
            unlink($this->entrypointsFile);
        }
    }

    /**
     * @return list<string> script URLs, in loading order, without the version suffix
     */
    private function renderedScripts(bool $requiredByPage = false): array
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/layout');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->addHelperPath('Episciences/View/Helper', 'Episciences_View_Helper');

        if ($requiredByPage) {
            // as a view script of the page would do, before the layout
            $view->jQuery()->requireLegacyLibrary();
        }

        preg_match_all('/<script src="([^"?]+)/', $view->render('commons/head_scripts.phtml'), $matches);

        return $matches[1];
    }

    public function testAnonymousVisitorGetsNeitherJqueryNorBootstrapJs(): void
    {
        $scripts = $this->renderedScripts();

        self::assertNotContains('/build/jquery.js', $scripts);
        self::assertNotContains('/build/bootstrap-legacy.js', $scripts);
        self::assertContains(Episciences_View_Helper_JQuery_Container::UI_COMPAT_SCRIPT, $scripts);
        self::assertContains('/js/functions.js', $scripts);
        self::assertContains('/build/app.js', $scripts);
    }

    public function testLoggedInUserGetsJqueryThenBootstrapJsBeforeThePageScripts(): void
    {
        Episciences_Auth::getInstance()->getStorage()->write($this->createMock(Episciences_User::class));

        $scripts = $this->renderedScripts();

        self::assertSame(
            ['/build/runtime.js', '/build/jquery.js', '/build/bootstrap-legacy.js'],
            array_slice($scripts, 0, 3)
        );
        self::assertNotContains(Episciences_View_Helper_JQuery_Container::UI_COMPAT_SCRIPT, $scripts);
        // the runtime chunk shared with the other entries is loaded once
        self::assertCount(1, array_keys($scripts, '/build/runtime.js', true));
    }

    public function testAPageCanRequireJqueryForAnonymousVisitors(): void
    {
        $scripts = $this->renderedScripts(true);

        self::assertContains('/build/jquery.js', $scripts);
        self::assertContains('/build/bootstrap-legacy.js', $scripts);
        self::assertNotContains(Episciences_View_Helper_JQuery_Container::UI_COMPAT_SCRIPT, $scripts);
    }
}
