<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * How a deposit in HAL ended
 */
enum DepositOutcome
{
    case Submitted;
    /** Another request is depositing the report of the paper */
    case AlreadyInProgress;
    /** HAL already holds a document with this title */
    case Duplicate;
    /** HAL may have received the report */
    case UnknownResult;
    case RefusedByHal;
    /** HAL refuses the account of the platform, or its right to deposit for this user */
    case NotAuthorized;
    case HalUnavailable;
    /** The report could not be prepared: nothing was sent */
    case InvalidReport;

    /**
     * Message for the users (translation key)
     */
    public function message(): string
    {
        return match ($this) {
            self::Submitted => "Le rapport a été déposé dans HAL. Il sera en ligne après sa validation par l'équipe de HAL.",
            self::AlreadyInProgress => 'Un dépôt est déjà en cours pour cet article. Rechargez la page dans quelques minutes.',
            self::Duplicate => "HAL contient déjà un document portant ce titre : rien n'a été déposé. Vérifiez s'il s'agit de ce rapport.",
            self::UnknownResult => "HAL n'a pas confirmé la réception du rapport. Vérifiez dans HAL s'il a été déposé avant de recommencer.",
            self::RefusedByHal => 'HAL a refusé le dépôt. Corrigez les informations indiquées, puis recommencez.',
            self::NotAuthorized => "HAL n'autorise pas ce dépôt à votre nom. Vérifiez que votre compte existe dans HAL, puis contactez le support.",
            self::HalUnavailable => "HAL ne répond pas pour le moment : rien n'a été déposé. Réessayez plus tard.",
            self::InvalidReport => "Les informations saisies ne permettent pas de préparer le dépôt : rien n'a été envoyé à HAL.",
        };
    }
}
