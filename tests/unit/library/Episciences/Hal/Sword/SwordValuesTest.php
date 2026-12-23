<?php

declare(strict_types=1);

namespace unit\library\Episciences\Hal\Sword;

use Episciences\Hal\Sword\Completion;
use Episciences\Hal\Sword\DepositOptions;
use Episciences\Hal\Sword\DocumentStatus;
use Episciences\Hal\Sword\HalId;
use Episciences\Hal\Sword\MetadataOnlyTei;
use Episciences\Hal\Sword\OnBehalfOf;
use Episciences\Hal\Sword\SwordConfig;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SwordValuesTest extends TestCase
{
    #[DataProvider('identifiers')]
    public function testHalIdIsParsed(string $value, ?string $identifier, ?int $version): void
    {
        $document = HalId::tryParse($value);

        self::assertSame($identifier, $document?->identifier);
        self::assertSame($version, $document?->version);
    }

    /**
     * @return iterable<string, array{string, string|null, int|null}>
     */
    public static function identifiers(): iterable
    {
        yield 'with version' => ['hal-01234567v3', 'hal-01234567', 3];
        yield 'without version' => [' HAL-01234567 ', 'hal-01234567', null];
        yield 'other prefix' => ['in2p3-00012345v1', 'in2p3-00012345', 1];
        yield 'underscore' => ['sic_01234567', 'sic_01234567', null];
        yield 'version 0' => ['hal-01234567v0', null, null];
        yield 'path' => ['hal-01234567/../x', null, null];
        yield 'arXiv' => ['2101.01234v1', null, null];
        yield 'empty' => ['', null, null];
    }

    public function testHalIdIsFoundInAUrl(): void
    {
        self::assertSame('hal-01234567v2', HalId::findInUrl('see https://hal.science/jtcam/hal-01234567v2/document')?->toString());
        self::assertNull(HalId::findInUrl('hal-01234567'));
    }

    public function testOwners(): void
    {
        $owners = OnBehalfOf::uid(42)
            ->and(OnBehalfOf::login('ada'))
            ->and(OnBehalfOf::idHal('ada-lovelace'))
            ->and(OnBehalfOf::orcid('0000-0002-1825-0097'))
            ->and(OnBehalfOf::uid(42));

        self::assertSame('uid|42;login|ada;idhal|ada-lovelace;orcid|0000-0002-1825-0097', $owners->toHeader());
    }

    #[DataProvider('unsafeOwners')]
    public function testAnOwnerCannotChangeTheHeader(string $login): void
    {
        $this->expectException(InvalidArgumentException::class);
        OnBehalfOf::login($login);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeOwners(): iterable
    {
        yield 'another owner' => ['ada;uid|1'];
        yield 'another header' => ["ada\r\nX-test: 1"];
        yield 'empty' => [''];
    }

    public function testUidIsPositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        OnBehalfOf::uid(0);
    }

    public function testDepositHeaders(): void
    {
        $options = new DepositOptions(
            allowDuplicateTitle: true,
            completions: [Completion::Identifiers, Completion::Affiliation],
            exportToArxiv: true,
            hideInOai: true
        );

        self::assertSame([
            'ForceDoublonByTitle' => '1',
            'X-Allow-Completion' => 'idext,affiliation',
            'Export-To-Arxiv' => 'true',
            'Hide-In-OAI' => 'true',
        ], $options->depositHeaders());
    }

    #[DataProvider('invalidConfigs')]
    public function testInvalidConfig(string $url, string $portal, string $login): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SwordConfig($url, $portal, $login, 'password');
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalidConfigs(): iterable
    {
        yield 'plain HTTP' => ['http://api.example.org/sword', 'hal', 'login'];
        yield 'no URL' => ['', 'hal', 'login'];
        yield 'portal with a path' => ['https://api.example.org/sword', '../hal', 'login'];
        yield 'no account' => ['https://api.example.org/sword', 'hal', ''];
    }

    public function testOnlineStatuses(): void
    {
        $online = array_filter(DocumentStatus::cases(), static fn(DocumentStatus $status): bool => $status->isOnline());

        self::assertSame([DocumentStatus::Accept, DocumentStatus::Replace], array_values($online));
    }

    public function testMetadataOnlyTeiRefusesSomethingElseThanXml(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MetadataOnlyTei::fromTei('not XML');
    }
}
