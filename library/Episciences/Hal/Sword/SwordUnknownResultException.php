<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

/**
 * HAL may have received the request without its answer being known: never send it again blindly, a second
 * deposit would create a duplicate
 */
final class SwordUnknownResultException extends SwordException
{
}
