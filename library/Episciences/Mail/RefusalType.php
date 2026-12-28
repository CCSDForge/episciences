<?php

declare(strict_types=1);

namespace Episciences\Mail;

/**
 * Type of an article refusal, given by the mail template chosen for it and kept in the history of the article.
 */
enum RefusalType: string
{
    case AfterReview = 'after_review';
    case DeskReject = 'desk_reject';
    case Other = 'other';

    /**
     * Label, to translate
     */
    public function labelKey(): string
    {
        return match ($this) {
            self::AfterReview => 'Refus après évaluation',
            self::DeskReject => 'Rejet sans évaluation (desk reject)',
            self::Other => 'Autre',
        };
    }
}
