<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\PaperViewContext;
use Episciences\Paper\PaperViewMode;
use Episciences\Paper\PaperViewPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaperViewPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{PaperViewContext, PaperViewMode}>
     */
    public static function cases(): iterable
    {
        yield 'contributor on the staff keeps the full page' => [new PaperViewContext(true, true, true), PaperViewMode::FULL];
        yield 'contributor with an answer keeps the full page' => [new PaperViewContext(true, true, false), PaperViewMode::FULL];
        yield 'user outside the staff keeps the full page' => [new PaperViewContext(false, false, true), PaperViewMode::FULL];
        yield 'staff answers the declaration first' => [new PaperViewContext(false, true, true), PaperViewMode::CONFLICT_DECLARATION];
        yield 'staff with an answer sees the summary' => [new PaperViewContext(false, true, false), PaperViewMode::CONFLICT_SUMMARY];
    }

    #[DataProvider('cases')]
    public function testDecide(PaperViewContext $context, PaperViewMode $expected): void
    {
        self::assertSame($expected, PaperViewPolicy::decide($context));
    }
}
