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

    /**
     * Same question, the copy editors included. An encapsulated editor is restricted to the assigned papers, even if they
     * are also a copy editor of a journal that does not encapsulate its copy editors.
     *
     * @return iterable<string, array{list<string>, string, string, bool}> roles, "encapsulate editors" setting,
     *         "encapsulate copy editors" setting, handles every paper
     */
    public static function rolesWithCopyEditing(): iterable
    {
        $both = [Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_COPY_EDITOR];

        foreach (['0', '1'] as $editors) {
            foreach (['0', '1'] as $copyEditors) {
                $journal = "editors $editors, copy editors $copyEditors";

                yield "secretary, $journal" => [[Episciences_Acl::ROLE_SECRETARY], $editors, $copyEditors, true];
                yield "administrator and copy editor, $journal" => [
                    [Episciences_Acl::ROLE_ADMIN, Episciences_Acl::ROLE_COPY_EDITOR], $editors, $copyEditors, true,
                ];
                yield "editor, $journal" => [[Episciences_Acl::ROLE_EDITOR], $editors, $copyEditors, $editors === '0'];
                yield "copy editor, $journal" => [[Episciences_Acl::ROLE_COPY_EDITOR], $editors, $copyEditors, $copyEditors === '0'];
                yield "editor and copy editor, $journal" => [$both, $editors, $copyEditors, $editors === '0'];
                yield "guest editor and copy editor, $journal" => [
                    [Episciences_Acl::ROLE_GUEST_EDITOR, Episciences_Acl::ROLE_COPY_EDITOR], $editors, $copyEditors, $copyEditors === '0',
                ];
                yield "guest editor, $journal" => [[Episciences_Acl::ROLE_GUEST_EDITOR], $editors, $copyEditors, false];
                yield "member, $journal" => [[Episciences_Acl::ROLE_MEMBER], $editors, $copyEditors, false];
            }
        }
    }
}
