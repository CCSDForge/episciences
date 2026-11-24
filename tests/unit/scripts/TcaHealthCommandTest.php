<?php

declare(strict_types=1);

namespace unit\scripts;

use Episciences\Tca\TcaServices;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use TcaHealthCommand;
use unit\library\Episciences\Tca\TcaTestTrait;

require_once __DIR__ . '/../../../scripts/TcaHealthCommand.php';

/**
 * @covers \TcaHealthCommand
 * @covers \scripts\Command\AbstractTcaCommand
 */
final class TcaHealthCommandTest extends TestCase
{
    use TcaTestTrait;

    public function testReportsAFullyCoveredConfiguration(): void
    {
        $tester = $this->tester(fn(): TcaServices => self::tcaServices([new Response(200, [], self::licenseJson(['similarity' => ['view_settings' => ['exclude_methods' => false]]]))]));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('Crossref', $display);
        self::assertStringContainsString('CROSSREF_POSTED_CONTENT', $display);
        self::assertStringContainsString('exclude_methods', $display);
        self::assertStringContainsString('every configured option is covered', $display);
    }

    public function testFailsWhenAnOptionIsNotLicensed(): void
    {
        $tester = $this->tester(fn(): TcaServices => self::tcaServices([new Response(200, [], self::licenseJson(['similarity' => ['view_settings' => ['exclude_preprints' => false]]]))]));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('exclude_preprints', $tester->getDisplay());
    }

    public function testFailsWhenTheEulaIsRequired(): void
    {
        $tester = $this->tester(fn(): TcaServices => self::tcaServices([new Response(200, [], self::licenseJson(['tenant' => ['require_eula' => true]]))]));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('require_eula', $tester->getDisplay());
    }

    public function testFailsOnAnInvalidKey(): void
    {
        $tester = $this->tester(fn(): TcaServices => self::tcaServices([new Response(403, [], '{"message":"Invalid authorization header"}')]));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('HTTP 403', $tester->getDisplay());
        self::assertStringContainsString('final', $tester->getDisplay());
    }

    public function testFailsOnATemporaryOutage(): void
    {
        $tester = $this->tester(fn(): TcaServices => self::tcaServices([new Response(503)]));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('temporary', $tester->getDisplay());
    }

    public function testFailsOnAConfigurationError(): void
    {
        $tester = $this->tester(static fn(): TcaServices => throw new \InvalidArgumentException('The Turnitin API key is empty'));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Configuration error: The Turnitin API key is empty', $tester->getDisplay());
    }

    /**
     * @param \Closure(): TcaServices $services
     */
    private function tester(\Closure $services): CommandTester
    {
        $command = new class ($services) extends TcaHealthCommand {
            /** @param \Closure(): TcaServices $services */
            public function __construct(private readonly \Closure $services)
            {
                parent::__construct();
            }

            protected function bootstrap(): void
            {
            }

            protected function createServices(): TcaServices
            {
                return ($this->services)();
            }
        };

        return new CommandTester($command);
    }
}
