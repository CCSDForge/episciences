<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Where the review report is in HAL (review_reports.hal_status)
 */
enum HalStatus: string
{
    /** Being sent: holds the row, so that the report is not sent twice */
    case Depositing = 'depositing';
    /** Received by HAL, waiting for its moderation */
    case Submitted = 'submitted';
    case Online = 'online';
    /** The moderators of HAL asked for changes: the same document is sent again */
    case ChangesRequested = 'changes_requested';
    /** Refused by HAL: a new document is created */
    case Refused = 'refused';
    /** Never received by HAL, or without a known answer */
    case Failed = 'failed';

    /**
     * Whether the users may send the report (again) from this status
     */
    public function isDepositable(): bool
    {
        return match ($this) {
            self::ChangesRequested, self::Refused, self::Failed => true,
            self::Depositing, self::Submitted, self::Online => false,
        };
    }

    /**
     * Whether sending the report again updates its HAL document instead of creating another one
     */
    public function updatesHalDocument(): bool
    {
        return $this === self::ChangesRequested;
    }
}
