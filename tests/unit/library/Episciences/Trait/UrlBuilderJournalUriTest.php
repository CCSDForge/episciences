<?php

declare(strict_types=1);

namespace unit\library\Episciences\Trait;

use Episciences\Trait\UrlBuilder;
use Episciences_Review;
use PHPUnit\Framework\TestCase;

/**
 * UrlBuilder links built from the command line (reminders, scripts): the manager address
 * for a journal migrated to it, the journal sub-domain otherwise
 */
final class UrlBuilderJournalUriTest extends TestCase
{
    private bool $hadManagerUrl = false;
    private mixed $previousManagerUrl = null;

    protected function setUp(): void
    {
        $this->hadManagerUrl = array_key_exists('MANAGER_APPLICATION_URL', $_ENV);
        $this->previousManagerUrl = $_ENV['MANAGER_APPLICATION_URL'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->hadManagerUrl) {
            $_ENV['MANAGER_APPLICATION_URL'] = $this->previousManagerUrl;
        } else {
            unset($_ENV['MANAGER_APPLICATION_URL']);
        }
    }

    /**
     * @return iterable<string, array{bool, ?string, ?string}>
     */
    public static function journalAddresses(): iterable
    {
        // [migrated, MANAGER_APPLICATION_URL (null: not set), expected base URL (null: sub-domain)]
        yield 'not migrated' => [false, 'https://manager.example.org/', null];
        yield 'migrated' => [true, 'https://manager.example.org/', 'https://manager.example.org/dev'];
        yield 'migrated, manager address without trailing slash' => [true, 'https://manager.example.org', 'https://manager.example.org/dev'];
        yield 'migrated, manager address not set' => [true, null, null];
        yield 'migrated, manager address empty' => [true, '', null];
        yield 'migrated, manager address blank' => [true, '  ', null];
    }

    /**
     * @dataProvider journalAddresses
     */
    public function testLinksUseTheJournalAddress(bool $migrated, ?string $managerUrl, ?string $expectedBaseUrl): void
    {
        if ($managerUrl === null) {
            unset($_ENV['MANAGER_APPLICATION_URL']);
        } else {
            $_ENV['MANAGER_APPLICATION_URL'] = $managerUrl;
        }

        $options = ['rvCode' => 'dev', Episciences_Review::IS_NEW_FRONT_SWITCHED => $migrated];
        $baseUrl = $expectedBaseUrl ?? SERVER_PROTOCOL . '://dev.' . DOMAIN;
        $builder = new class {
            use UrlBuilder;
        };

        self::assertSame($baseUrl . '/administratepaper/view/id/42', $builder::buildAdminPaperUrl(42, $options));
        self::assertSame($baseUrl . '/paper/view/id/42', $builder::buildPublicPaperUrl(42, $options));
        self::assertSame($baseUrl . '/user/lostlogin', $builder::buildLostLoginUrl($options));
    }
}
