<?php

declare(strict_types=1);

namespace unit\library\Episciences\User;

use Episciences_User;
use PHPUnit\Framework\TestCase;

/**
 * The logged user is stored in session: a user stored by an earlier release must still be readable, as
 * Zend_Session::start() turns any error raised meanwhile, deprecations included, into an exception.
 */
final class UserSessionCompatibilityTest extends TestCase
{
    public function testUserStoredByAnEarlierReleaseIsRead(): void
    {
        $property = "\0Episciences_User\0_papersNotInConflict";
        $stored = sprintf('O:16:"Episciences_User":1:{s:%d:"%s";a:0:{}}', strlen($property), $property);
        $errors = [];
        set_error_handler(static function (int $level, string $message) use (&$errors): bool {
            $errors[] = $message;
            return true;
        });

        try {
            $user = unserialize($stored, ['allowed_classes' => [Episciences_User::class]]);
        } finally {
            restore_error_handler();
        }

        self::assertInstanceOf(Episciences_User::class, $user);
        self::assertSame([], $errors);
    }
}
