<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Why a review report cannot be deposited
 */
enum Ineligibility
{
    case Disabled;
    case HalNotConfigured;
    case DoiNotAvailable;
    case PageNotAvailable;
    case PaperNotPublished;
    case PaperDoiNotRegistered;
    case ReportInProgress;

    /**
     * Message for the users (translation key)
     */
    public function message(): string
    {
        return match ($this) {
            self::Disabled => "Le dépôt des rapports de relecture dans HAL n'est pas activé pour cette revue.",
            self::HalNotConfigured => "Le dépôt dans HAL n'est pas configuré sur cette plateforme.",
            self::DoiNotAvailable => "La revue ne peut pas attribuer de DOI chez Crossref : vérifiez ses paramètres DOI.",
            self::PageNotAvailable => "Le nouveau site de la revue n'a pas encore de page pour les rapports de relecture.",
            self::PaperNotPublished => "L'article n'est pas publié.",
            self::PaperDoiNotRegistered => "Le DOI de l'article n'est pas encore enregistré chez Crossref.",
            self::ReportInProgress => 'Cet article a déjà un rapport de relecture déposé dans HAL.',
        };
    }
}
