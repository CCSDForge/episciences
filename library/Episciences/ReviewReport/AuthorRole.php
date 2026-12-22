<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Part a person took in the review report
 */
enum AuthorRole: string
{
    /** Author of the reviewed paper */
    case Author = 'author';
    case Editor = 'editor';
    /** Named only with their consent: it lifts their anonymity */
    case Reviewer = 'reviewer';

    /**
     * Label (translation key)
     */
    public function label(): string
    {
        return match ($this) {
            self::Author => "Auteur de l'article",
            self::Editor => 'Rédacteur',
            self::Reviewer => 'Relecteur',
        };
    }
}
