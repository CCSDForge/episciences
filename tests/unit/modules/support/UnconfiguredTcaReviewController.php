<?php

declare(strict_types=1);

namespace unit\modules\support;

use ReviewController;

/**
 * The journal settings page of a platform without Turnitin configuration (load ReviewController first): the TCA section
 * of pwd.json is absent or invalid.
 */
final class UnconfiguredTcaReviewController extends ReviewController
{
    #[\Override]
    protected function tcaConfigured(): bool
    {
        return false;
    }
}
