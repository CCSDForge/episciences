<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Episciences_Acl;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Controller_Action_Exception;

/**
 * Actions that the paper management controller does not provide end in a 404.
 */
final class AdministratepaperUnknownActionTest extends ControllerTestCase
{
    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownActions(): iterable
    {
        yield 'approvedwaitingforfinalpublication' => ['approvedwaitingforfinalpublication'];
        yield 'ajaxcontrolboard' => ['ajaxcontrolboard'];
        yield 'declinepaperassignment' => ['declinepaperassignment'];
    }

    #[DataProvider('unknownActions')]
    public function testActionIsNotFound(string $action): void
    {
        $this->expectException(Zend_Controller_Action_Exception::class);
        $this->expectExceptionCode(404);

        $this->dispatch(AdministratepaperController::class, $action, $this->postRequest(['docid' => 12], true));
    }
}
