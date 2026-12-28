<?php

declare(strict_types=1);

namespace Episciences\Tca\Exception;

/**
 * 404: the submission, the report or the PDF does not exist (or no longer exists) on Turnitin.
 */
final class NotFoundException extends RequestRejectedException
{
}
