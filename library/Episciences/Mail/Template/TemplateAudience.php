<?php

declare(strict_types=1);

namespace Episciences\Mail\Template;

/**
 * Groups of recipients the mail templates can be filtered by
 */
enum TemplateAudience: string
{
    case Author = 'author';
    case Reviewer = 'reviewer';
    case EditorialTeam = 'editorial-team';
    case CopyEditor = 'copy-editor';
    case AccountOwner = 'account-owner';

    /**
     * Label to translate
     */
    public function label(): string
    {
        return match ($this) {
            self::Author => 'Auteurs',
            self::Reviewer => 'Relecteurs',
            self::EditorialTeam => 'Équipe éditoriale',
            self::CopyEditor => 'Préparateurs de copie',
            self::AccountOwner => 'Titulaire du compte',
        };
    }
}
