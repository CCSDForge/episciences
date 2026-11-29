<?php

declare(strict_types=1);

namespace Episciences\Mail;

use Episciences_Acl;
use Episciences_Auth;

/**
 * Roles of the logged user in the current journal, without the administrator cascade (see RecipientAccessPolicy)
 */
final class SenderRoles
{
    /**
     * @return list<string>
     */
    public static function current(int $rvid = RVID): array
    {
        $checks = [
            Episciences_Acl::ROLE_ROOT => Episciences_Auth::isRoot(),
            Episciences_Acl::ROLE_CHIEF_EDITOR => Episciences_Auth::isChiefEditor($rvid, true),
            Episciences_Acl::ROLE_ADMIN => Episciences_Auth::isAdministrator($rvid, true),
            Episciences_Acl::ROLE_SECRETARY => Episciences_Auth::isSecretary($rvid, true),
            Episciences_Acl::ROLE_EDITOR => Episciences_Auth::isEditor($rvid, true),
            Episciences_Acl::ROLE_GUEST_EDITOR => Episciences_Auth::isGuestEditor($rvid, true),
            Episciences_Acl::ROLE_COPY_EDITOR => Episciences_Auth::isCopyEditor($rvid),
        ];

        return array_keys(array_filter($checks));
    }
}
