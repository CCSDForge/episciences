<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use PHPUnit\Framework\TestCase;

/**
 * The actions open to every visitor ([guest] section of acl.ini) are an explicit list:
 * adding one is a deliberate change of this list.
 *
 * @coversNothing
 */
final class AclGuestActionsTest extends TestCase
{
    private const array GUEST_ACTIONS = [
        'accessibility-index',
        'api-ccsd-metrics',
        'api-journals',
        'api-merge',
        'api-openaire-metrics',
        'arxiv-bibfeed',
        'error-deny',
        'error-error',
        'error-readonly',
        'export-bibtex',
        'export-crossref',
        'export-datacite',
        'export-dc',
        'export-doaj',
        'export-json',
        'export-jsonv2',
        'export-tei',
        'export-zbjats',
        'feed-atom',
        'feed-index',
        'feed-rss',
        'file-index',
        'file-oafiles',
        'page-index',
        'paper-csl',
        'paper-pdf',
        'paper-view',
        'partial-modal',
        'reviewer-invitation',
        'reviewer-invitationfile',
        'reviewreport-view',
        'robots-index',
        'rss-atom',
        'rss-index',
        'rss-news',
        'rss-papers',
        'search-index',
        'section-view',
        'sitemap-index',
        'stats-index',
        'user-activate',
        'user-altcha-challenge',
        'user-cancelemailchange',
        'user-card',
        'user-confirmemailchange',
        'user-create',
        'user-index',
        'user-login',
        'user-logout',
        'user-logoutfromcas',
        'user-lostlogin',
        'user-lostpassword',
        'user-permissions',
        'user-photo',
        'user-resetpassword',
        'user-view',
        'volume-export',
        'volume-view',
    ];

    public function testGuestActionsMatchTheExplicitList(): void
    {
        $acl = parse_ini_file(APPLICATION_PATH . '/configs/acl.ini', true);
        self::assertIsArray($acl, 'acl.ini must be a parsable INI file');
        self::assertArrayHasKey('guest', $acl);
        self::assertIsArray($acl['guest']);

        $actions = [];
        foreach (array_keys($acl['guest']) as $key) {
            if (str_starts_with((string)$key, 'allow.')) {
                $actions[] = substr((string)$key, strlen('allow.'));
            }
        }
        sort($actions);

        self::assertSame(self::GUEST_ACTIONS, $actions);
    }

    public function testUserLookupActionsRequireAnEditorialRole(): void
    {
        $acl = parse_ini_file(APPLICATION_PATH . '/configs/acl.ini', true);
        self::assertIsArray($acl);

        foreach (['guest', 'member'] as $role) {
            self::assertIsArray($acl[$role] ?? null);
            foreach (array_keys($acl[$role]) as $key) {
                $this->assertDoesNotMatchRegularExpression(
                    '/^allow\.user-(ajax)?find/',
                    (string)$key,
                    "User lookup action '$key' is reserved to editorial roles"
                );
            }
        }
    }

    public function testChangeAccountEmailRequiresMemberRole(): void
    {
        $acl = parse_ini_file(APPLICATION_PATH . '/configs/acl.ini', true);
        self::assertIsArray($acl);
        self::assertIsArray($acl['guest'] ?? null);
        self::assertIsArray($acl['member'] ?? null);

        self::assertArrayNotHasKey('allow.user-change_account_email', $acl['guest']);
        self::assertArrayHasKey('allow.user-change_account_email', $acl['member']);
    }
}
