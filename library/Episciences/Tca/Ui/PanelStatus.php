<?php

declare(strict_types=1);

namespace Episciences\Tca\Ui;

/**
 * What the similarity check panel of the paper page shows (spec §6.3).
 */
enum PanelStatus: string
{
    /** No check of the version. */
    case NOT_CHECKED = 'not_checked';
    /** Checked, then its data erased (retention, GDPR): not offered again from the page. */
    case PURGED = 'purged';
    /** Queued, or Turnitin is working. */
    case RUNNING = 'running';
    case COMPLETE = 'complete';
    /** Final error of Turnitin or of the manuscript service (§4.7). */
    case ERROR = 'error';
    /** Interrupted by an incident (FAILED, STALLED): can be resumed. */
    case BLOCKED = 'blocked';
}
