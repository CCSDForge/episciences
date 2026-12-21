<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use BrowseController;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;

/**
 * BrowseController list pages: the page number read from the request.
 */
final class BrowseControllerPageNumberTest extends ControllerTestCase
{
    private const int PAGE_SIZE = 10;

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'BrowseController');
    }

    protected function setUp(): void
    {
        $this->givenJournal();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function listActions(): iterable
    {
        yield 'sections' => ['section'];
        yield 'volumes' => ['volumes'];
        yield 'special issues' => ['specialissues'];
        yield 'regular issues' => ['regularissues'];
    }

    #[DataProvider('listActions')]
    public function testPositivePageNumberSelectsThatPage(string $action): void
    {
        $view = $this->dispatch(BrowseController::class, $action, $this->getRequest([], ['page' => '3']))->view;

        self::assertSame(3, $view?->page);
        self::assertSame(2 * self::PAGE_SIZE, $view->offset);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function pageNumbersOutOfRange(): iterable
    {
        foreach (['section', 'volumes', 'specialissues', 'regularissues'] as $action) {
            yield $action . ' decimal' => [$action, '1.5'];
            yield $action . ' negative' => [$action, '-3'];
            yield $action . ' zero' => [$action, '0'];
            yield $action . ' exponent' => [$action, '1e3'];
            yield $action . ' list' => [$action, ['2']];
        }
        yield 'missing' => ['section', null];
    }

    #[DataProvider('pageNumbersOutOfRange')]
    public function testPageNumberOtherThanAPositiveIntegerShowsTheFirstPage(string $action, mixed $page): void
    {
        $params = $page === null ? [] : ['page' => $page];

        $view = $this->dispatch(BrowseController::class, $action, $this->getRequest([], $params))->view;

        self::assertSame(1, $view?->page);
        self::assertSame(0, $view->offset);
    }
}
