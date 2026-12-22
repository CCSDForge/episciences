<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use ArrayObject;
use Ccsd_View_Helper_DisplayFlashMessages;
use Episciences_Acl;
use Episciences_Website_Navigation_Page_Custom;
use PageDefaultController;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Controller_Action_Helper_FlashMessenger;
use Zend_Controller_Front;
use Zend_Controller_Response_HttpTestCase;
use Zend_Registry;
use Zend_View;

/**
 * Content of a page saved from the page itself: one content per language of the journal.
 *
 * The page saves nothing to disk: it records the contents it is given.
 */
final class PageDefaultControllerContentLanguageTest extends ControllerTestCase
{
    /** @var ArrayObject<int, mixed> contents given to the page */
    private ArrayObject $savedContents;

    protected function setUp(): void
    {
        $this->savedContents = new ArrayObject();
        self::loadController('common', 'PageDefaultController');
        $this->logInAs([Episciences_Acl::ROLE_WEBMASTER]);
        Zend_Registry::set('languages', ['en', 'fr']);
        Zend_Registry::set('lang', 'en');
        if (!Zend_Registry::isRegistered('Zend_Locale')) {
            Zend_Registry::set('Zend_Locale', new \Zend_Locale('en'));
        }
    }

    /**
     * @return list<string>
     */
    private function errorMessages(): array
    {
        $flash = new Zend_Controller_Action_Helper_FlashMessenger();

        return array_values($flash->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->getCurrentMessages());
    }

    private function postContent(string $pageCode, mixed $content): PageDefaultController
    {
        $request = $this->postRequest(['content' => $content], true);
        $request->setActionName($pageCode);
        $response = new Zend_Controller_Response_HttpTestCase();
        Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);

        $controller = new class ($request, $response) extends PageDefaultController {
            /** @var ArrayObject<int, mixed>|null contents given to the page */
            public ?ArrayObject $savedContents = null;

            #[\Override]
            protected function newCustomPage(): Episciences_Website_Navigation_Page_Custom
            {
                return new class ($this->savedContents ?? new ArrayObject()) extends Episciences_Website_Navigation_Page_Custom {
                    /**
                     * @param ArrayObject<int, mixed> $savedContents
                     */
                    public function __construct(private readonly ArrayObject $savedContents)
                    {
                        parent::__construct(['languages' => ['en', 'fr'], 'page' => 'unit-test-page']);
                    }

                    /**
                     * @param array<string, string> $data
                     * @param array<string, string> $locales
                     */
                    #[\Override]
                    public function setContent($data, $locales = []): void
                    {
                        $this->savedContents->append($data);
                    }

                    #[\Override]
                    public function getContent($lang): string
                    {
                        return '';
                    }
                };
            }
        };
        $controller->savedContents = $this->savedContents;
        $controller->renderAction();

        return $controller;
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function contentsOutOfTheJournalLanguagesProvider(): iterable
    {
        yield 'language of another journal' => [['en' => '<p>Text</p>', 'de' => '<p>Text</p>']];
        yield 'folder' => [['en' => '<p>Text</p>', '../en' => '<p>Text</p>']];
        yield 'numeric key' => [['<p>Text</p>']];
        yield 'nested content' => [['en' => ['<p>Text</p>']]];
        yield 'single text' => ['<p>Text</p>'];
    }

    #[DataProvider('contentsOutOfTheJournalLanguagesProvider')]
    public function testContentIsSavedForTheLanguagesOfTheJournalOnly(mixed $content): void
    {
        $controller = $this->postContent('unit-test-page', $content);

        self::assertSame([], $this->savedContents->getArrayCopy());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertInstanceOf(Zend_View::class, $controller->view);
        self::assertSame('edit', $controller->view->mode);
        self::assertSame(["Les modifications n'ont pas abouti !"], $this->errorMessages());
    }

    public function testContentOfTheJournalLanguagesIsSaved(): void
    {
        $content = ['en' => '<p>Text</p>', 'fr' => '<p>Texte</p>'];

        $this->postContent('index', $content);

        self::assertSame([$content], $this->savedContents->getArrayCopy());
        self::assertSame([], $this->errorMessages());
    }
}
