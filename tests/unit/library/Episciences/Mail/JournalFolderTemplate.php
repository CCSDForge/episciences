<?php

declare(strict_types=1);

namespace unit\library\Episciences\Mail;

use Episciences_Mail_Template;

/**
 * Mail template whose journal files are in a folder of the test.
 */
final class JournalFolderTemplate extends Episciences_Mail_Template
{
    public string $journalFolder = '';

    #[\Override]
    public function getReviewTranslationsFolder(?string $rvCode = null): string
    {
        return $this->journalFolder;
    }
}
