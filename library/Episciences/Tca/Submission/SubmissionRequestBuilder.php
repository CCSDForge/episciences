<?php

declare(strict_types=1);

namespace Episciences\Tca\Submission;

use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Request\SubmissionRequest;

/**
 * Builds the body of POST /submissions for a check (spec §4.4.1) from the paper, its journal and its volume.
 */
interface SubmissionRequestBuilder
{
    /**
     * @return SubmissionRequest|null null when the paper version no longer exists or the check has no author any more
     */
    public function build(SubmissionRecord $check): ?SubmissionRequest;
}
