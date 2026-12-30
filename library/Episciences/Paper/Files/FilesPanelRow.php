<?php

declare(strict_types=1);

namespace Episciences\Paper\Files;

/**
 * A line of the files panel of a paper.
 */
final readonly class FilesPanelRow
{
    /**
     * @param string $key value sent to designate the file as the main one
     * @param string|null $url null when the user may not read the file: only its name is shown
     */
    public function __construct(
        public string $key,
        public string $name,
        public ?string $url,
        public ?string $downloadUrl,
        public int $size = 0,
        public string $checksum = '',
        public string $checksumType = '',
        public bool $isMain = false,
        public bool $canBeMain = false,
    ) {
    }
}
