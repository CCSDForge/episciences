<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences\Paper\RepositoryVersionsService;
use PHPUnit\Framework\TestCase;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

/**
 * Version editing form (administratepaper/edit-version-numbers-form.phtml) without any version to offer:
 * an unavailable repository and a withdrawn document are told apart from "the current version is the most recent one".
 */
final class EditVersionNumbersFormViewTest extends TestCase
{
    private mixed $previousTranslate = null;

    protected function setUp(): void
    {
        $this->previousTranslate = Zend_Registry::isRegistered('Zend_Translate') ? Zend_Registry::get('Zend_Translate') : null;
        Zend_Registry::set('Zend_Translate', new Zend_Translate(['adapter' => 'array', 'content' => ['x' => 'x'], 'locale' => 'fr']));
    }

    protected function tearDown(): void
    {
        if ($this->previousTranslate !== null) {
            Zend_Registry::set('Zend_Translate', $this->previousTranslate);
        } else {
            Zend_Registry::getInstance()->offsetUnset('Zend_Translate');
        }
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function render(array $vars): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');

        return $view->partial('administratepaper/edit-version-numbers-form.phtml', $vars + [
            'type' => 'select',
            'options' => [],
            'docId' => 1,
            'prefix' => 'latest-repository-version',
        ]);
    }

    public function testUnavailableRepositoryAsksToTryAgainLater(): void
    {
        $html = $this->render(['repositoryUnavailable' => true]);

        self::assertStringContainsString(
            (new Zend_View())->escape(RepositoryVersionsService::REPOSITORY_UNAVAILABLE_MESSAGE),
            $html
        );
        self::assertStringNotContainsString('La version actuelle est la version la plus récente.', $html);
        self::assertStringNotContainsString('<form', $html);
    }

    public function testWithdrawnDocumentIsToldToTheUser(): void
    {
        $html = $this->render(['repositoryUnavailable' => false, 'recordWithdrawn' => true]);

        self::assertStringContainsString((new Zend_View())->escape(RepositoryVersionsService::RECORD_WITHDRAWN_MESSAGE), $html);
        self::assertStringNotContainsString('La version actuelle est la version la plus récente.', $html);
        self::assertStringNotContainsString('<form', $html);
    }

    public function testNoNewerVersionKeepsItsMessage(): void
    {
        $html = $this->render(['repositoryUnavailable' => false]);

        self::assertStringContainsString('La version actuelle est la version la plus récente.', $html);
        self::assertStringNotContainsString("L'archive ouverte ne répond pas", $html);
    }

    public function testFormIsShownWhenAVersionIsOffered(): void
    {
        $html = $this->render(['options' => ['3'], 'repositoryUnavailable' => false, 'isPublished' => false]);

        self::assertStringContainsString('<option value="3"', $html);
        self::assertStringNotContainsString('La version actuelle est la version la plus récente.', $html);
    }
}
