<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Ccsd_Form;
use Ccsd_View_Helper_DisplayFlashMessages;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_News;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use WebsiteDefaultController;
use Zend_Controller_Action_Helper_FlashMessenger;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';
require_once APPLICATION_PATH . '/modules/common/controllers/WebsiteDefaultController.php';

/**
 * Behavioural tests for news translation language validation in WebsiteDefaultController::newsAction().
 */
final class WebsiteDefaultControllerNewsTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;
    protected function setUp(): void
    {
        parent::setUp();
        self::loadController('common', 'WebsiteDefaultController');
        $this->logInAs([Episciences_Acl::ROLE_WEBMASTER]);
        Zend_Registry::set('languages', ['en', 'fr']);
        StubbedNewsWebsiteDefaultController::$newsDouble = null;
    }

    protected function tearDown(): void
    {
        StubbedNewsWebsiteDefaultController::$newsDouble = null;
        parent::tearDown();
    }

    /**
     * @return list<string>
     */
    private function flashMessages(string $namespace): array
    {
        $flash = new Zend_Controller_Action_Helper_FlashMessenger();

        return array_values($flash->setNamespace($namespace)->getCurrentMessages());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function disallowedNewsPostProvider(): array
    {
        return [
            'title parent path' => [[
                'title' => ['../../other' => 'Text'],
                'online' => '1',
            ]],
            'title unknown language' => [[
                'title' => ['de' => 'Text'],
                'online' => '1',
            ]],
            'content parent path' => [[
                'title' => ['en' => 'Valid'],
                'content' => ['../../other' => 'Text'],
                'online' => '1',
            ]],
            'title nested array' => [[
                'title' => ['fr' => ['nested']],
                'online' => '1',
            ]],
            'title scalar' => [[
                'title' => 'Plain string',
                'online' => '1',
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $post
     */
    #[DataProvider('disallowedNewsPostProvider')]
    public function testNewsRefusesLanguageOutsideJournalLanguages(array $post): void
    {
        /** @var MockObject&Episciences_News $newsDouble */
        $newsDouble = $this->createMock(Episciences_News::class);
        $newsDouble->expects(self::never())->method('getForm');
        $newsDouble->expects(self::never())->method('save');
        StubbedNewsWebsiteDefaultController::$newsDouble = $newsDouble;

        $result = $this->dispatch(
            StubbedNewsWebsiteDefaultController::class,
            'news',
            $this->postRequest($post, true)
        );

        self::assertTrue($result->stopped);
        self::assertSame(302, $result->response->getHttpResponseCode());
        self::assertSame(
            ['Les modifications n\'ont pas abouti !'],
            $this->flashMessages(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)
        );
        self::assertSame([[AccessLog::UNSAFE_PATH, 'news_language_not_allowed']], $this->loggedEvents());
    }

    public function testNewsSavesWhenLanguagesMatchJournalLanguages(): void
    {
        $formValues = [
            'title' => ['en' => 'Title', 'fr' => 'Titre'],
            'content' => ['en' => 'Body'],
            'link' => '',
            'online' => '1',
        ];
        /** @var MockObject&Ccsd_Form $form */
        $form = $this->createMock(Ccsd_Form::class);
        $form->expects(self::once())->method('isValid')->willReturn(true);
        $form->expects(self::once())->method('getValues')->willReturn($formValues);

        /** @var MockObject&Episciences_News $newsDouble */
        $newsDouble = $this->createMock(Episciences_News::class);
        $newsDouble->expects(self::once())->method('getForm')->with(0)->willReturn($form);
        $newsDouble->expects(self::once())->method('save')->with(array_merge($formValues, [
            'newsid' => 0,
            'uid' => self::UID,
        ]));
        StubbedNewsWebsiteDefaultController::$newsDouble = $newsDouble;

        $result = $this->dispatch(
            StubbedNewsWebsiteDefaultController::class,
            'news',
            $this->postRequest([
                'title' => ['en' => 'Title', 'fr' => 'Titre'],
                'content' => ['en' => 'Body'],
                'link' => '',
                'online' => '1',
            ], true)
        );

        self::assertTrue($result->stopped);
        self::assertSame(302, $result->response->getHttpResponseCode());
        self::assertSame(
            ['Les modifications ont bien été enregistrées.'],
            $this->flashMessages(Ccsd_View_Helper_DisplayFlashMessages::MSG_SUCCESS)
        );
        self::assertSame([], $this->loggedEvents());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidEditNewsIdProvider(): array
    {
        return [
            'negative' => [-1],
            'non numeric' => ['abc'],
            'array' => [['x']],
            'foreign' => [999],
        ];
    }

    #[DataProvider('invalidEditNewsIdProvider')]
    public function testNewsRefusesUnknownAndNegativeNewsIdOnPost(mixed $newsId): void
    {
        /** @var MockObject&Episciences_News $newsDouble */
        $newsDouble = $this->createMock(Episciences_News::class);
        $newsDouble->method('belongsToSite')->willReturn(false);
        $newsDouble->expects(self::never())->method('getForm');
        $newsDouble->expects(self::never())->method('save');
        StubbedNewsWebsiteDefaultController::$newsDouble = $newsDouble;

        $result = $this->dispatch(
            StubbedNewsWebsiteDefaultController::class,
            'news',
            $this->postRequest([
                'newsid' => $newsId,
                'title' => ['en' => 'Title', 'fr' => 'Titre'],
                'online' => '1',
            ], true)
        );

        self::assertTrue($result->stopped);
        self::assertSame(302, $result->response->getHttpResponseCode());
        self::assertSame(
            ['Actualité introuvable.'],
            $this->flashMessages(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)
        );
    }
}

final class StubbedNewsWebsiteDefaultController extends WebsiteDefaultController
{
    public static ?Episciences_News $newsDouble = null;

    #[\Override]
    protected function newNews(): Episciences_News
    {
        if (self::$newsDouble === null) {
            return parent::newNews();
        }

        return self::$newsDouble;
    }
}
