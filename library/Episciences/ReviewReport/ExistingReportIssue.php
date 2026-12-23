<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Why a document of HAL may not be the review report of a paper: a person has to decide
 */
enum ExistingReportIssue
{
    case OtherTitle;
    case OtherType;
    case NoFile;

    /**
     * Message for the users (translation key)
     */
    public function message(): string
    {
        return match ($this) {
            self::OtherTitle => "Le titre du document ne correspond pas à celui de l'article.",
            self::OtherType => "Dans HAL, le document n'est pas du type « Autre publication ».",
            self::NoFile => 'Le document HAL ne contient pas de fichier : la page du rapport ne donnera rien à lire.',
        };
    }

    /**
     * Message for the command line
     */
    public function reason(): string
    {
        return match ($this) {
            self::OtherTitle => 'other title',
            self::OtherType => 'other type of document',
            self::NoFile => 'no file',
        };
    }
}
