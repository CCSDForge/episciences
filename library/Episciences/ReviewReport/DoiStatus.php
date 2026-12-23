<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Registration of the DOI of a review report at Crossref (review_reports.doi_status)
 */
enum DoiStatus: string
{
    /** Reserved in Episciences, unknown to Crossref */
    case Assigned = 'assigned';
    /** Sent to Crossref, waiting for its answer */
    case Requested = 'requested';
    /** Registered: the DOI resolves */
    case Public = 'public';
    /** Rejected by Crossref */
    case Failed = 'failed';

    /**
     * What the users read (translation key)
     */
    public function label(): string
    {
        return match ($this) {
            self::Assigned => 'DOI réservé, activé après la mise en ligne du rapport',
            self::Requested => "DOI en cours d'enregistrement",
            self::Public => 'DOI actif',
            self::Failed => "L'enregistrement du DOI a échoué",
        };
    }
}
