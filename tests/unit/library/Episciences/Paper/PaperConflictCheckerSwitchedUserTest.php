<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\PaperConflictChecker;
use Episciences_Acl;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;

/**
 * Whose conflicts of interest apply, besides those of the logged user, once switched to another user (su).
 *
 * @covers \Episciences\Paper\PaperConflictChecker
 */
final class PaperConflictCheckerSwitchedUserTest extends ControllerTestCase
{
    private const int ORIGINAL_UID = 77;

    /**
     * @return iterable<string, array{string, int|null}>
     */
    public static function originalUsers(): iterable
    {
        yield 'chief editor' => [Episciences_Acl::ROLE_CHIEF_EDITOR, self::ORIGINAL_UID];
        yield 'secretary' => [Episciences_Acl::ROLE_SECRETARY, self::ORIGINAL_UID];
        yield 'administrator only' => [Episciences_Acl::ROLE_ADMIN, null];
        yield 'root' => [Episciences_Acl::ROLE_ROOT, null];
    }

    #[DataProvider('originalUsers')]
    public function testOriginalUserOfASwitchedSession(string $role, ?int $expected): void
    {
        $this->logInAs([$role], self::ORIGINAL_UID);
        self::assertNull(PaperConflictChecker::switchedFromUid(), 'nobody else before the switch');

        $this->impersonate([Episciences_Acl::ROLE_EDITOR], self::UID);
        self::assertSame($expected, PaperConflictChecker::switchedFromUid());
    }
}
