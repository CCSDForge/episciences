<?php

declare(strict_types=1);

namespace Episciences\Mail\Template;

/**
 * Categories of the mail templates, in display order: the steps of an article, then the
 * categories common to all steps.
 */
enum TemplateCategory: string
{
    case Submission = 'submission';
    case Editors = 'editors';
    case Reviewing = 'reviewing';
    case Revision = 'revision';
    case Decision = 'decision';
    case CopyEditing = 'copy-editing';
    case Messages = 'messages';
    case Withdrawal = 'withdrawal';
    case Reminders = 'reminders';
    case Accounts = 'accounts';
    case Other = 'other';

    /**
     * Label to translate
     */
    public function label(): string
    {
        return match ($this) {
            self::Submission => 'Soumission',
            self::Editors => 'Rédacteurs',
            self::Reviewing => 'Relecture',
            self::Revision => 'Demandes de modifications',
            self::Decision => 'Décision et publication',
            self::CopyEditing => 'Préparation de copie',
            self::Messages => 'Messages et commentaires',
            self::Withdrawal => 'Suppression et abandon',
            self::Reminders => 'Relances automatiques',
            self::Accounts => 'Comptes utilisateurs',
            self::Other => 'Autres templates',
        };
    }

    /**
     * Id of the section of the category in a page
     */
    public function anchor(): string
    {
        return 'category-' . $this->value;
    }
}
