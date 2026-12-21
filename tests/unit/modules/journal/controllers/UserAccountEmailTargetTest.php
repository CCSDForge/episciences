<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Acl;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use UserController;

require_once APPLICATION_PATH . '/modules/journal/controllers/UserController.php';

final class UserAccountEmailTargetTest extends ControllerTestCase
{
    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     */
    public static function otherAccountRequests(): iterable
    {
        yield 'form of another account' => [['userid' => '5002'], []];
        yield 'submission for another account' => [[], ['USER_UID' => '5002']];
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $post
     */
    #[DataProvider('otherAccountRequests')]
    public function testEmailOfAnotherAccountIsOnlyChangedByRoot(array $query, array $post): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY, Episciences_Acl::ROLE_CHIEF_EDITOR], 5001);
        $request = $post === [] ? $this->getRequest($query) : $this->postRequest($post, true);

        $result = $this->dispatch(UserController::class, 'changeaccountemail', $request);

        self::assertStringContainsString('/user/dashboard', (string)$result->redirectUrl());
        self::assertSame([], $this->db->selects(), 'the other account is not loaded');
        self::assertSame([], $this->db->updates());
    }
}
