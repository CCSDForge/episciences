<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Editorial role and journal encapsulation state of the user requesting volume paper positions.
 */
final readonly class VolumePositionsViewer
{
    public function __construct(
        public bool $isSecretary,
        public bool $isEditor,
        public bool $isCopyEditor,
        public bool $encapsulateEditors,
        public bool $encapsulateCopyEditors
    ) {
    }
}
