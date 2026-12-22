<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Episciences_Acl;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use UserDefaultController;

/**
 * Account searches of the reviewer invitation form: each search reads a single text value (or an account id).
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

    public function testSearchByEmailReadsATextValue(): void
    {
        $result = $this->dispatch(
            UserDefaultController::class,
            'ajaxfindusersbymail',
            $this->xhrPostRequest(['email' => ['ada@example.org']])
        );

        self::assertSame(200, $result->statusCode());
        self::assertSame([], $result->json());
        self::assertSame([], $this->db->selects());
    }

    public function testSearchByLastNameReadsATextValue(): void
    {
        $result = $this->dispatch(
            UserDefaultController::class,
            'findusersbyfirstnameandname',
            $this->xhrPostRequest(['lastName' => ['Lovelace', 'Byron']])
        );

        self::assertSame(200, $result->statusCode());
        self::assertSame([], $result->json());
        self::assertSame([], $this->db->selects());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidUidProvider(): array
    {
        return [
            'not a positive integer' => ['0'],
            'non-numeric text' => ['ada'],
            'array value' => [['4']],
        ];
    }

    #[DataProvider('invalidUidProvider')]
    public function testAccountLookupNeedsAValidAccountId(mixed $uid): void
    {
        $result = $this->dispatch(UserDefaultController::class, 'ajaxfindcasuser', $this->xhrPostRequest(['uid' => $uid]));

        self::assertSame(404, $result->statusCode());
        self::assertSame('null', $result->body());
        self::assertSame([], $this->db->selects());
    }
}
