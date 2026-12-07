<?php

declare(strict_types=1);

namespace Episciences\Http;

use Episciences_Csrf_Helper;
use Zend_Controller_Request_Http;

/**
 * Validates that a state-changing request uses POST and carries a valid request token.
 */
final class MutationRequestGuard
{
    public static function checkPostWithToken(Zend_Controller_Request_Http $request): ?MutationRequestRefusal
    {
        if (!$request->isPost()) {
            return MutationRequestRefusal::METHOD_NOT_ALLOWED;
        }

        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            return MutationRequestRefusal::INVALID_TOKEN;
        }

        return null;
    }
}
