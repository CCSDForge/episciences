<?php

declare(strict_types=1);

namespace unit\modules\support;

use Episciences_Acl;

/**
 * Who manages every paper of a journal, for the tests of each page applying this rule.
 */
final class EditorialScopeCases
{
    private function __construct()
    {
    }

    /**
     * @return iterable<string, array{list<string>, string, bool}> roles, "encapsulate editors" setting, manages every paper
     */
    public static function roles(): iterable
    {
        foreach (['0' => 'open journal', '1' => 'encapsulated editors'] as $setting => $journal) {
            $setting = (string)$setting;
            $isOpen = $setting === '0';

            yield "secretary, $journal" => [[Episciences_Acl::ROLE_SECRETARY], $setting, true];
            yield "administrator, $journal" => [[Episciences_Acl::ROLE_ADMIN], $setting, true];
            yield "chief editor, $journal" => [[Episciences_Acl::ROLE_CHIEF_EDITOR], $setting, true];
            yield "editor, $journal" => [[Episciences_Acl::ROLE_EDITOR], $setting, $isOpen];
            yield "guest editor, $journal" => [[Episciences_Acl::ROLE_GUEST_EDITOR], $setting, false];
            yield "editor and guest editor, $journal" => [
                [Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_GUEST_EDITOR], $setting, $isOpen,
            ];
            yield "copy editor, $journal" => [[Episciences_Acl::ROLE_COPY_EDITOR], $setting, false];
            yield "editor and copy editor, $journal" => [
                [Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_COPY_EDITOR], $setting, $isOpen,
            ];
            yield "member, $journal" => [[Episciences_Acl::ROLE_MEMBER], $setting, false];
        }
    }
}
