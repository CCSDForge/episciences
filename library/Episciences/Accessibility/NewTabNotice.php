<?php

declare(strict_types=1);

namespace Episciences\Accessibility;

use League\CommonMark\Node\Inline\AbstractInline;

/**
 * Text for screen readers, appended to a Markdown link that opens in a new tab.
 */
final class NewTabNotice extends AbstractInline
{
    public function __construct(public readonly string $text)
    {
        parent::__construct();
    }
}
