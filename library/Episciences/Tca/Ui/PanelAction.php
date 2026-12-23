<?php

declare(strict_types=1);

namespace Episciences\Tca\Ui;

/**
 * Buttons of the similarity check panel (spec §6.3, §6.4).
 */
enum PanelAction: string
{
    /** Start a billable check of the version. */
    case START = 'start';
    /** Open the Turnitin viewer in a new tab. */
    case VIEW_REPORT = 'viewer';
    /** Download the archived PDF report. */
    case DOWNLOAD_PDF = 'pdf';
    /** Ask Turnitin now, when a webhook is late (tca:status --refresh). */
    case REFRESH = 'refresh';
    /** Resume an interrupted check, or start a new one after a Turnitin failure (tca:retry). */
    case RETRY = 'retry';
}
