<?php

declare(strict_types=1);

namespace Episciences\Tca\Exception;

/**
 * 409 on PUT /submissions/{id}/original: the submission already holds a file. A submission accepts a single upload,
 * so this is a final state, not an error to retry (spec §4.4.2): the earlier upload went through.
 */
final class FileAlreadyUploadedException extends ConflictException
{
}
