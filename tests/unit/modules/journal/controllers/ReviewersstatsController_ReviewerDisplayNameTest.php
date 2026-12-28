<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReviewersstatsController;

/**
 * @covers \ReviewersstatsController
 */
final class ReviewersstatsController_ReviewerDisplayNameTest extends TestCase
{
    private ReflectionMethod $method;

    public static function setUpBeforeClass(): void
    {
        require_once APPLICATION_PATH . '/modules/journal/controllers/ReviewersstatsController.php';
    }

    protected function setUp(): void
    {
        $this->method = new ReflectionMethod(ReviewersstatsController::class, 'reviewerDisplayName');
        $this->method->setAccessible(true);
    }

    /**
     * @param array<string, mixed>|null $profile
     */
    private function displayName(?array $profile): mixed
    {
        return $this->method->invoke(null, $profile, 1, 'Deleted account');
    }

    public function testNameComesFromTheVisibleReviewersProfile(): void
    {
        self::assertSame('Ada Lovelace', $this->displayName(['uid' => 5, 'SCREEN_NAME' => 'Ada Lovelace']));
    }

    public function testRowsWithoutALoadableAccountShowTheDeletedLabel(): void
    {
        self::assertSame('Deleted account', $this->displayName(null));
        self::assertSame('Deleted account', $this->displayName(['uid' => 5]));
    }
}
