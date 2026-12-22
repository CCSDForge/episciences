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

    /**
     * What the users read (translation key)
     */
    public function label(): string
    {
        return match ($this) {
            self::Depositing => 'Dépôt en cours',
            self::Submitted => 'En attente de validation par HAL',
            self::Online => 'En ligne dans HAL',
            self::ChangesRequested => 'Modifications demandées par HAL',
            self::Refused => 'Refusé par HAL',
            self::Failed => "Le dépôt n'a pas abouti",
        };
    }

    /**
     * What happens next (translation key)
     */
    public function nextStep(): string
    {
        return match ($this) {
            self::Depositing => 'Rechargez la page dans quelques minutes pour connaître le résultat.',
            self::Submitted => "L'équipe de HAL vérifie le rapport avant sa mise en ligne. Vous n'avez rien à faire.",
            self::Online => 'Le rapport est public. Son DOI est activé automatiquement.',
            self::ChangesRequested => 'Corrigez le rapport selon le commentaire de HAL, puis renvoyez-le.',
            self::Refused => 'Lisez le commentaire de HAL avant de préparer un nouveau dépôt.',
            self::Failed => 'Lisez la cause ci-dessous avant de recommencer.',
        };
    }
}
