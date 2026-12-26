<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Episciences_Acl;
use unit\modules\ControllerTestCase;
use UserDefaultController;

/**
 * Account suggestions of the user forms: the search reads a single text value.
 */
final class UserDefaultControllerLookupInputTest extends ControllerTestCase
{
    protected function setUp(): void
    {
        self::loadController('common', 'UserDefaultController');
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    public function testSearchByNameReadsATextTerm(): void
    {
        $result = $this->dispatch(UserDefaultController::class, 'findcasusers', $this->getRequest(['term' => ['Lovelace']]));

        self::assertSame(200, $result->statusCode());
        self::assertSame([], $result->json());
        self::assertSame([], $this->db->selects());
    }
}
