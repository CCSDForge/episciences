<?php

declare(strict_types=1);

namespace unit\library\Episciences\Mail;

use Episciences\Mail\RefusalType;
use PHPUnit\Framework\TestCase;

final class RefusalTypeTest extends TestCase
{
    public function testStoredValuesAndLabels(): void
    {
        $labels = [];
        foreach (RefusalType::cases() as $refusalType) {
            $labels[$refusalType->value] = $refusalType->labelKey();
        }

        // The values are stored in the history of the articles: they must not change
        self::assertSame([
            'after_review' => 'Refus après évaluation',
            'desk_reject' => 'Rejet sans évaluation (desk reject)',
            'other' => 'Autre',
        ], $labels);
    }
}
