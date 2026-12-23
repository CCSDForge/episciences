<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

/**
 * HAL already holds this document: its identifier is in $document when HAL gives it
 */
final class SwordDuplicateException extends SwordException
{
}
