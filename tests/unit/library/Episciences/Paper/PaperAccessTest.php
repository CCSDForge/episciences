<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\ManagementRefusal;
use Episciences\Paper\PaperAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaperAccessTest extends TestCase
{
    /**
     * @return iterable<string, array{PaperAccess, ManagementRefusal, bool}>
     */
    public static function refusals(): iterable
    {
        yield 'read: other journal' => [PaperAccess::READ, ManagementRefusal::OTHER_JOURNAL, true];
        yield 'read: deleted or removed' => [PaperAccess::READ, ManagementRefusal::DELETED_OR_REMOVED, false];
        yield 'read: own submission or conflict' => [PaperAccess::READ, ManagementRefusal::OWN_SUBMISSION_OR_CONFLICT, true];
        yield 'read: permissions' => [PaperAccess::READ, ManagementRefusal::PERMISSIONS, true];
        yield 'manage: other journal' => [PaperAccess::MANAGE, ManagementRefusal::OTHER_JOURNAL, true];
        yield 'manage: deleted or removed' => [PaperAccess::MANAGE, ManagementRefusal::DELETED_OR_REMOVED, true];
        yield 'manage: own submission or conflict' => [PaperAccess::MANAGE, ManagementRefusal::OWN_SUBMISSION_OR_CONFLICT, true];
        yield 'manage: permissions' => [PaperAccess::MANAGE, ManagementRefusal::PERMISSIONS, true];
    }

    #[DataProvider('refusals')]
    public function testRefuses(PaperAccess $access, ManagementRefusal $refusal, bool $expected): void
    {
        self::assertSame($expected, $access->refuses($refusal));
    }

    /**
     * @return iterable<string, array{ManagementRefusal, int}>
     */
    public static function httpStatuses(): iterable
    {
        yield 'other journal is answered as unknown' => [ManagementRefusal::OTHER_JOURNAL, 404];
        yield 'deleted or removed' => [ManagementRefusal::DELETED_OR_REMOVED, 403];
        yield 'own submission or conflict' => [ManagementRefusal::OWN_SUBMISSION_OR_CONFLICT, 403];
        yield 'permissions' => [ManagementRefusal::PERMISSIONS, 403];
    }

    #[DataProvider('httpStatuses')]
    public function testHttpStatus(ManagementRefusal $refusal, int $expected): void
    {
        self::assertSame($expected, $refusal->httpStatus());
    }
}
