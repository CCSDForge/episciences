<?php

declare(strict_types=1);

namespace unit\library\Episciences\Crossref;

use Episciences\Crossref\CrossrefEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * DOI.AUTO_UPDATE_ENABLED decides whether the application writes to Crossref on its own.
 * The constant is already defined (false) by public/bdd_const.php in the test process,
 * so the values read from config/pwd.json are checked through the conversion they go through.
 */
final class CrossrefEnvironmentTest extends TestCase
{
    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function switchValues(): array
    {
        return [
            'boolean true' => [true, true],
            'boolean false' => [false, false],
            'string "true"' => ['true', true],
            'string "false"' => ['false', false],
            'string "1"' => ['1', true],
            'string "0"' => ['0', false],
            'integer 1' => [1, true],
            'integer 0' => [0, false],
            'empty string' => ['', false],
            'null' => [null, false],
            'unexpected string' => ['enabled', false],
        ];
    }

    #[DataProvider('switchValues')]
    public function testTheAutomaticUpdatesSwitchOnlyTurnsOnForAnExplicitTrueValue(mixed $value, bool $expected): void
    {
        $isSwitchOn = new ReflectionMethod(CrossrefEnvironment::class, 'isSwitchOn');

        self::assertSame($expected, $isSwitchOn->invoke(null, $value));
    }

    public function testAutomaticUpdatesAreOffWhenTheSwitchIsNotConfigured(): void
    {
        self::assertFalse(CrossrefEnvironment::autoUpdateEnabled());
    }
}
