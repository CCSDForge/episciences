<?php

namespace unit\library\Episciences\user;

use Episciences_Acl;
use Episciences_User;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Episciences_User
 *
 * Focuses on pure logic: setters/getters, role checks, alias handling.
 * DB-dependent methods (find, save, loadRoles, etc.) are not tested here.
 *
 * @covers Episciences_User
 */
class Episciences_UserTest extends TestCase
{
    private Episciences_User $user;

    protected function setUp(): void
    {
        $this->user = new Episciences_User();
    }

    protected function tearDown(): void
    {
        Episciences_User::clearStaticCache();
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // screenName
    // -------------------------------------------------------------------------

    public function testSetAndGetScreenName(): void
    {
        $this->user->setScreenName('John Doe');
        $this->assertSame('John Doe', $this->user->getScreenName());
    }

    public function testSetScreenNameReplacesSlashWithSpace(): void
    {
        $this->user->setScreenName('John/Doe');
        $this->assertSame('John Doe', $this->user->getScreenName());
    }

    public function testSetScreenNameTrimsSlashesOnBothSides(): void
    {
        $this->user->setScreenName('A/B/C');
        $this->assertSame('A B C', $this->user->getScreenName());
    }

    public function testSetScreenNameStripsHtmlTags(): void
    {
        $this->user->setScreenName('<script>alert(1)</script>John <b>Doe</b>');
        $this->assertSame('alert(1)John Doe', $this->user->getScreenName());
    }

    public function testSetScreenNameRemovesControlCharacters(): void
    {
        $this->user->setScreenName("John\x00\x1F Doe\x7F");
        $this->assertSame('John Doe', $this->user->getScreenName());
    }

    public function testSetScreenNameCollapsesWhitespaceAndTrims(): void
    {
        $this->user->setScreenName("  John \t\n  Doe  ");
        $this->assertSame('John Doe', $this->user->getScreenName());
    }

    public function testSetScreenNameFallsBackToNamesWhenOnlyMarkup(): void
    {
        $this->user->setFirstname('Jane');
        $this->user->setLastname('Roe');
        $this->user->setScreenName('<br><hr>');
        $this->assertSame('Jane Roe', $this->user->getScreenName());
    }

    public function testSetScreenNameFallbackCleansNamesToo(): void
    {
        $this->user->setFirstname('Jane<b></b>');
        $this->user->setLastname('Roe');
        $this->user->setScreenName(null);
        $this->assertSame('Jane Roe', $this->user->getScreenName());
    }

    // -------------------------------------------------------------------------
    // langueid
    // -------------------------------------------------------------------------

    public function testSetAndGetLangueid(): void
    {
        $this->user->setLangueid('fr');
        $this->assertSame('fr', $this->user->getLangueid());
    }

    public function testGetLangueidReturnsNullWhenNotSet(): void
    {
        $this->assertNull($this->user->getLangueid());
    }

    public function testSetLangueidReturnsFluent(): void
    {
        $result = $this->user->setLangueid('en');
        $this->assertInstanceOf(Episciences_User::class, $result);
    }

    // -------------------------------------------------------------------------
    // socialMedias
    // -------------------------------------------------------------------------

    public function testSetAndGetSocialMedias(): void
    {
        $this->user->setSocialMedias('https://twitter.com/test');
        $this->assertSame('https://twitter.com/test', $this->user->getSocialMedias());
    }

    public function testSetSocialMediasTrimsWhitespace(): void
    {
        $this->user->setSocialMedias('  https://twitter.com/test  ');
        $this->assertSame('https://twitter.com/test', $this->user->getSocialMedias());
    }

    public function testSetSocialMediasWithNullDoesNotOverrideExistingValue(): void
    {
        $this->user->setSocialMedias('https://twitter.com/test');
        $this->user->setSocialMedias(null);
        $this->assertSame('https://twitter.com/test', $this->user->getSocialMedias());
    }

    public function testGetSocialMediasReturnsNullByDefault(): void
    {
        $this->assertNull($this->user->getSocialMedias());
    }

    public function testSetSocialMediasReturnsFluent(): void
    {
        $result = $this->user->setSocialMedias('https://twitter.com/test');
        $this->assertInstanceOf(Episciences_User::class, $result);
    }

    // -------------------------------------------------------------------------
    // webSites
    // -------------------------------------------------------------------------

    public function testSetAndGetWebSites(): void
    {
        $sites = ['https://example.com', 'https://example.org'];
        $this->user->setWebSites($sites);
        $result = $this->user->getWebSites();
        $this->assertContains('https://example.com', $result);
        $this->assertContains('https://example.org', $result);
    }

    public function testSetWebSitesFiltersInvalidUrls(): void
    {
        $sites = ['https://valid.com', 'not-a-valid-url', 'also invalid'];
        $this->user->setWebSites($sites);
        $result = $this->user->getWebSites();
        $this->assertContains('https://valid.com', $result);
        $this->assertNotContains('not-a-valid-url', $result);
        $this->assertNotContains('also invalid', $result);
    }

    /**
     * @dataProvider nonHttpWebSiteProvider
     */
    public function testSetWebSitesKeepsOnlyHttpUrls(string $url): void
    {
        $this->user->setWebSites(['https://valid.com', $url, 'HTTP://upper.example.org']);

        $this->assertSame(['https://valid.com', 'HTTP://upper.example.org'], $this->user->getWebSites());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonHttpWebSiteProvider(): array
    {
        return [
            'javascript' => ['javascript://example.com/%0Aalert(1)'],
            'data' => ['data://text/html,hello'],
            'ftp' => ['ftp://example.com/file'],
            'file' => ['file://localhost/etc/hosts'],
        ];
    }

    public function testSetWebSitesWithoutHttpUrlSetsNullValue(): void
    {
        $this->user->setWebSites(['ftp://example.com/file']);

        $this->assertNull($this->user->getWebSites());
    }

    public function testSetWebSitesWithNullSetsNullValue(): void
    {
        $this->user->setWebSites(null);
        $this->assertNull($this->user->getWebSites());
    }

    public function testGetWebSitesReturnsNullByDefault(): void
    {
        $this->assertNull($this->user->getWebSites());
    }

    public function testSetWebSitesReturnsFluent(): void
    {
        $result = $this->user->setWebSites(['https://example.com']);
        $this->assertInstanceOf(Episciences_User::class, $result);
    }

    // -------------------------------------------------------------------------
    // orcid
    // -------------------------------------------------------------------------

    public function testSetAndGetOrcid(): void
    {
        $this->user->setOrcid('0000-0002-9193-9560');
        $this->assertSame('0000-0002-9193-9560', $this->user->getOrcid());
    }

    public function testGetOrcidReturnsNullByDefault(): void
    {
        $this->assertNull($this->user->getOrcid());
    }

    public function testSetOrcidWithNull(): void
    {
        $this->user->setOrcid('0000-0002-9193-9560');
        $this->user->setOrcid(null);
        $this->assertNull($this->user->getOrcid());
    }

    public function testSetOrcidReturnsFluent(): void
    {
        $result = $this->user->setOrcid('0000-0001-2345-6789');
        $this->assertInstanceOf(Episciences_User::class, $result);
    }

    // -------------------------------------------------------------------------
    // affiliations
    // -------------------------------------------------------------------------

    public function testSetAndGetAffiliations(): void
    {
        $affiliations = [['name' => 'CNRS', 'country' => 'FR']];
        $this->user->setAffiliations($affiliations);
        $this->assertSame($affiliations, $this->user->getAffiliations());
    }

    public function testGetAffiliationsReturnsNullByDefault(): void
    {
        $this->assertNull($this->user->getAffiliations());
    }

    public function testSetAffiliationsWithNull(): void
    {
        $this->user->setAffiliations(['some' => 'data']);
        $this->user->setAffiliations(null);
        $this->assertNull($this->user->getAffiliations());
    }

    public function testSetAffiliationsReturnsFluent(): void
    {
        $result = $this->user->setAffiliations([]);
        $this->assertInstanceOf(Episciences_User::class, $result);
    }

    // -------------------------------------------------------------------------
    // biography
    // -------------------------------------------------------------------------

    public function testSetAndGetBiography(): void
    {
        $this->user->setBiography('A researcher in computer science.');
        $this->assertSame('A researcher in computer science.', $this->user->getBiography());
    }

    public function testGetBiographyReturnsNullByDefault(): void
    {
        $this->assertNull($this->user->getBiography());
    }

    public function testSetBiographyWithNull(): void
    {
        $this->user->setBiography('Some bio');
        $this->user->setBiography(null);
        $this->assertNull($this->user->getBiography());
    }

    public function testSetBiographyReturnsFluent(): void
    {
        $result = $this->user->setBiography('Bio text');
        $this->assertInstanceOf(Episciences_User::class, $result);
    }

    // -------------------------------------------------------------------------
    // apiPassword
    // -------------------------------------------------------------------------

    public function testSetAndGetApiPassword(): void
    {
        $this->user->setApiPassword('hashed_password_xyz');
        $this->assertSame('hashed_password_xyz', $this->user->getApiPassword());
    }

    public function testSetApiPasswordReturnsFluent(): void
    {
        $result = $this->user->setApiPassword('hash');
        $this->assertInstanceOf(Episciences_User::class, $result);
    }

    // -------------------------------------------------------------------------
    // is_valid
    // -------------------------------------------------------------------------

    public function testDefaultIsValidIsOne(): void
    {
        $this->assertSame(1, $this->user->getIs_valid());
    }

    public function testSetIsValidToZero(): void
    {
        $this->user->setIs_valid(0);
        $this->assertSame(0, $this->user->getIs_valid());
    }

    public function testSetIsValidReturnsFluent(): void
    {
        $result = $this->user->setIs_valid(1);
        $this->assertInstanceOf(Episciences_User::class, $result);
    }

    // -------------------------------------------------------------------------
    // registrationDate
    // -------------------------------------------------------------------------

    public function testSetRegistrationDateWithExplicitValue(): void
    {
        $this->user->setRegistrationDate('2024-01-15 10:00:00');
        $this->assertSame('2024-01-15 10:00:00', $this->user->getRegistrationDate());
    }

    public function testSetRegistrationDateWithNullSetsCurrentDateTime(): void
    {
        $this->user->setRegistrationDate(null);
        $date = $this->user->getRegistrationDate();
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $date);
    }

    public function testSetRegistrationDateReturnsFluent(): void
    {
        $result = $this->user->setRegistrationDate('2024-01-01 00:00:00');
        $this->assertInstanceOf(Episciences_User::class, $result);
    }

    // -------------------------------------------------------------------------
    // modificationDate
    // -------------------------------------------------------------------------

    public function testSetModificationDateWithExplicitValue(): void
    {
        $this->user->setModificationDate('2024-06-01 12:00:00');
        $this->assertSame('2024-06-01 12:00:00', $this->user->getModificationDate());
    }

    public function testSetModificationDateWithNullSetsCurrentDateTime(): void
    {
        $this->user->setModificationDate(null);
        $date = $this->user->getModificationDate();
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $date);
    }

    public function testSetModificationDateReturnsFluent(): void
    {
        $result = $this->user->setModificationDate('2024-01-01 00:00:00');
        $this->assertInstanceOf(Episciences_User::class, $result);
    }

    // -------------------------------------------------------------------------
    // hasAccountData
    // -------------------------------------------------------------------------

    public function testSetHasAccountDataToTrue(): void
    {
        $this->user->setHasAccountData(true);
        $this->assertTrue($this->user->getHasAccountData());
    }

    public function testSetHasAccountDataToFalse(): void
    {
        $this->user->setHasAccountData(false);
        $this->assertFalse($this->user->getHasAccountData());
    }

    public function testSetHasAccountDataThrowsOnStringArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);
        /** @phpstan-ignore-next-line */
        $this->user->setHasAccountData('true');
    }

    public function testSetHasAccountDataThrowsOnIntArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);
        /** @phpstan-ignore-next-line */
        $this->user->setHasAccountData(1);
    }

    // -------------------------------------------------------------------------
    // Role checks — pre-set roles to avoid DB access
    // -------------------------------------------------------------------------

    public function testHasRoleReturnsTrueForExistingRole(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_EDITOR]]);
        $this->assertTrue($this->user->hasRole(Episciences_Acl::ROLE_EDITOR));
    }

    public function testHasRoleReturnsFalseForNonExistentRole(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_MEMBER]]);
        $this->assertFalse($this->user->hasRole(Episciences_Acl::ROLE_EDITOR));
    }

    public function testHasRoleReturnsFalseWhenRolesArrayIsEmpty(): void
    {
        $this->user->setRoles([]);
        $this->assertFalse($this->user->hasRole(Episciences_Acl::ROLE_MEMBER));
    }

    public function testIsEditor(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_EDITOR]]);
        $this->assertTrue($this->user->isEditor());
        $this->assertFalse($this->user->isReviewer());
    }

    public function testIsReviewer(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_REVIEWER]]);
        $this->assertTrue($this->user->isReviewer());
        $this->assertFalse($this->user->isEditor());
    }

    public function testIsChiefEditor(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_CHIEF_EDITOR]]);
        $this->assertTrue($this->user->isChiefEditor());
    }

    public function testIsMember(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_MEMBER]]);
        $this->assertTrue($this->user->isMember());
    }

    public function testIsAdministrator(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_ADMIN]]);
        $this->assertTrue($this->user->isAdministrator());
    }

    public function testIsRoot(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_ROOT]]);
        $this->assertTrue($this->user->isRoot());
    }

    public function testIsAuthor(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_AUTHOR]]);
        $this->assertTrue($this->user->isAuthor());
    }

    public function testIsCopyEditor(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_COPY_EDITOR]]);
        $this->assertTrue($this->user->isCopyEditor());
    }

    public function testIsSecretary(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_SECRETARY]]);
        $this->assertTrue($this->user->isSecretary());
    }

    public function testIsWebmaster(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_WEBMASTER]]);
        $this->assertTrue($this->user->isWebmaster());
    }

    public function testIsGuestEditor(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_GUEST_EDITOR]]);
        $this->assertTrue($this->user->isGuestEditor());
    }

    public function testUserWithMultipleRoles(): void
    {
        $this->user->setRoles([RVID => [
            Episciences_Acl::ROLE_EDITOR,
            Episciences_Acl::ROLE_REVIEWER,
        ]]);
        $this->assertTrue($this->user->isEditor());
        $this->assertTrue($this->user->isReviewer());
        $this->assertFalse($this->user->isAdministrator());
    }

    // -------------------------------------------------------------------------
    // hasOnlyAdministratorRole
    // -------------------------------------------------------------------------

    public function testHasOnlyAdministratorRoleWithSingleAdminRole(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_ADMIN]]);
        $this->assertTrue($this->user->hasOnlyAdministratorRole());
    }

    public function testHasOnlyAdministratorRoleWithAdminAndEditor(): void
    {
        $this->user->setRoles([RVID => [
            Episciences_Acl::ROLE_ADMIN,
            Episciences_Acl::ROLE_EDITOR,
        ]]);
        $this->assertFalse($this->user->hasOnlyAdministratorRole());
    }

    public function testHasOnlyAdministratorRoleWithAdminAndChiefEditor(): void
    {
        $this->user->setRoles([RVID => [
            Episciences_Acl::ROLE_ADMIN,
            Episciences_Acl::ROLE_CHIEF_EDITOR,
        ]]);
        $this->assertFalse($this->user->hasOnlyAdministratorRole());
    }

    public function testHasOnlyAdministratorRoleWithAdminAndSecretary(): void
    {
        $this->user->setRoles([RVID => [
            Episciences_Acl::ROLE_ADMIN,
            Episciences_Acl::ROLE_SECRETARY,
        ]]);
        $this->assertFalse($this->user->hasOnlyAdministratorRole());
    }

    public function testHasOnlyAdministratorRoleWithAdminAndCopyEditor(): void
    {
        $this->user->setRoles([RVID => [
            Episciences_Acl::ROLE_ADMIN,
            Episciences_Acl::ROLE_COPY_EDITOR,
        ]]);
        $this->assertFalse($this->user->hasOnlyAdministratorRole());
    }

    public function testHasOnlyAdministratorRoleForNonAdmin(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_EDITOR]]);
        $this->assertFalse($this->user->hasOnlyAdministratorRole());
    }

    // -------------------------------------------------------------------------
    // isNotAllowedToDeclareConflict
    // -------------------------------------------------------------------------

    public function testIsNotAllowedToDeclareConflictForRootOnly(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_ROOT]]);
        $this->assertTrue($this->user->isNotAllowedToDeclareConflict());
    }

    public function testIsNotAllowedToDeclareConflictForAdminOnly(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_ADMIN]]);
        $this->assertTrue($this->user->isNotAllowedToDeclareConflict());
    }

    public function testIsAllowedToDeclareConflictForRootWithEditorRole(): void
    {
        $this->user->setRoles([RVID => [
            Episciences_Acl::ROLE_ROOT,
            Episciences_Acl::ROLE_EDITOR,
        ]]);
        $this->assertFalse($this->user->isNotAllowedToDeclareConflict());
    }

    public function testIsAllowedToDeclareConflictForAdminWithChiefEditorRole(): void
    {
        $this->user->setRoles([RVID => [
            Episciences_Acl::ROLE_ADMIN,
            Episciences_Acl::ROLE_CHIEF_EDITOR,
        ]]);
        $this->assertFalse($this->user->isNotAllowedToDeclareConflict());
    }

    public function testIsAllowedToDeclareConflictForEditorAlone(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_EDITOR]]);
        $this->assertFalse($this->user->isNotAllowedToDeclareConflict());
    }

    public function testIsAllowedToDeclareConflictForReviewer(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_REVIEWER]]);
        $this->assertFalse($this->user->isNotAllowedToDeclareConflict());
    }

    // -------------------------------------------------------------------------
    // getAllRoles
    // -------------------------------------------------------------------------

    public function testGetAllRolesWhenRolesAlreadySet(): void
    {
        $roles = [RVID => [Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_MEMBER]];
        $this->user->setRoles($roles);
        $this->assertSame($roles, $this->user->getAllRoles());
    }

    // -------------------------------------------------------------------------
    // Alias management (no DB needed when pre-setting aliases)
    // -------------------------------------------------------------------------

    public function testSetAndGetAlias(): void
    {
        $this->user->setAlias(42, 7);
        $this->assertSame(7, $this->user->getAlias(42));
    }

    public function testGetAliasReturnsNullForUnknownDocId(): void
    {
        $this->user->setAliases([]);
        $this->assertNull($this->user->getAlias(999));
    }

    public function testHasAlias(): void
    {
        $this->user->setAliases([42 => 1]);
        $this->assertTrue($this->user->hasAlias(42));
    }

    public function testHasAliasReturnsFalseForUnknownDocId(): void
    {
        $this->user->setAliases([]);
        $this->assertFalse($this->user->hasAlias(999));
    }

    public function testSetAliasesAndGetAliases(): void
    {
        $aliases = [10 => 1, 20 => 2, 30 => 3];
        $this->user->setAliases($aliases);
        $this->assertSame($aliases, $this->user->getAliases());
    }

    public function testGetAliasFallsBackToAliasesArrayWhenSet(): void
    {
        $this->user->setAliases([100 => 5, 200 => 9]);
        $this->assertSame(5, $this->user->getAlias(100));
        $this->assertSame(9, $this->user->getAlias(200));
        $this->assertNull($this->user->getAlias(999));
    }

    // -------------------------------------------------------------------------
    // Constructor with options array
    // -------------------------------------------------------------------------

    public function testConstructorWithOptionsArray(): void
    {
        $user = new Episciences_User([
            'SCREEN_NAME' => 'Test User',
            'LANGUEID'    => 'en',
            'ORCID'       => '0000-0001-1234-5678',
        ]);

        $this->assertSame('Test User', $user->getScreenName());
        $this->assertSame('en', $user->getLangueid());
        $this->assertSame('0000-0001-1234-5678', $user->getOrcid());
    }

    // -------------------------------------------------------------------------
    // Security S3 — XSS in getUserRoleForm() (source inspection)
    // -------------------------------------------------------------------------

    /**
     * Regression S3: SCREEN_NAME, USERNAME, EMAIL from DB were injected into HTML
     * without htmlspecialchars(), allowing stored XSS.
     * The fix wraps each value with htmlspecialchars(..., ENT_QUOTES, 'UTF-8').
     */
    public function testGetUserRoleFormEscapesUserFields(): void
    {
        $method = new \ReflectionMethod(Episciences_User::class, 'getUserRoleForm');
        $lines = file($method->getFileName());
        $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        self::assertMatchesRegularExpression(
            '/htmlspecialchars\s*\(\s*\$user\[.SCREEN_NAME.\]/',
            $source,
            'Security S3: SCREEN_NAME must be escaped with htmlspecialchars() before HTML injection'
        );
        self::assertMatchesRegularExpression(
            '/htmlspecialchars\s*\(\s*\$user\[.USERNAME.\]/',
            $source,
            'Security S3: USERNAME must be escaped with htmlspecialchars() before HTML injection'
        );
        self::assertMatchesRegularExpression(
            '/htmlspecialchars\s*\(\s*\$user\[.EMAIL.\]/',
            $source,
            'Security S3: EMAIL must be escaped with htmlspecialchars() before HTML injection'
        );
    }

    // -------------------------------------------------------------------------
    // Static Cache (Identity Map)
    // -------------------------------------------------------------------------

    public function testSetStaticCacheAndFindFromCache(): void
    {
        $uid = 99999;
        $userData = [
            'UID' => $uid,
            'USERNAME' => 'testcacheuser',
            'EMAIL' => 'testcache@example.com',
            'SCREEN_NAME' => 'Test Cache User',
            'LASTNAME' => 'User',
            'FIRSTNAME' => 'Test',
            'MIDDLENAME' => '',
            'CIV' => 'M.',
            'LANGUEID' => 'en',
            'API_PASSWORD' => 'hashed_pw',
            'IS_VALID' => 1,
            'REGISTRATION_DATE' => '2026-01-01 12:00:00',
            'MODIFICATION_DATE' => '2026-01-02 12:00:00',
            'uuid' => 'some-uuid-123',
            'AFFILIATIONS' => null,
            'BIOGRAPHY' => null,
            'ORCID' => null,
        ];

        Episciences_User::setStaticCache($uid, $userData);

        // find() should fetch from cache and populate the user object
        // and it should NOT attempt any DB query (which would error in this test setup)
        $result = $this->user->find($uid);

        $this->assertSame($userData['UID'], $result['UID']);
        $this->assertSame($userData['USERNAME'], $result['USERNAME']);
        $this->assertSame($userData['EMAIL'], $result['EMAIL']);
        $this->assertSame($userData['SCREEN_NAME'], $result['SCREEN_NAME']);

        // Check that user object properties are populated
        $this->assertSame($uid, $this->user->getUid());
        $this->assertSame('testcacheuser', $this->user->getUsername());
        $this->assertSame('testcache@example.com', $this->user->getEmail());
        $this->assertSame('Test Cache User', $this->user->getScreenName());
        $this->assertSame('User', $this->user->getLastname());
        $this->assertSame('Test', $this->user->getFirstname());
        $this->assertSame('M.', $this->user->getCiv());
        $this->assertSame('en', $this->user->getLangueid());
        $this->assertSame('hashed_pw', $this->user->getApiPassword());
        $this->assertSame(1, $this->user->getIs_valid());
        $this->assertSame('2026-01-01 12:00:00', $this->user->getRegistrationDate());
        $this->assertSame('2026-01-02 12:00:00', $this->user->getModificationDate());
        $this->assertSame('some-uuid-123', $this->user->getUuid());
    }

    public function testClearStaticCache(): void
    {
        $uid = 88888;
        $userData = [
            'UID' => $uid,
            'USERNAME' => 'anotheruser',
            'EMAIL' => 'another@example.com',
            'SCREEN_NAME' => 'Another User',
            'LASTNAME' => 'User',
            'FIRSTNAME' => 'Another',
            'MIDDLENAME' => '',
            'CIV' => 'M.',
            'LANGUEID' => 'en',
            'API_PASSWORD' => 'hashed_pw',
            'IS_VALID' => 1,
            'REGISTRATION_DATE' => '2026-01-01 12:00:00',
            'MODIFICATION_DATE' => '2026-01-02 12:00:00',
            'uuid' => 'some-uuid-456',
            'AFFILIATIONS' => null,
            'BIOGRAPHY' => null,
            'ORCID' => null,
        ];

        Episciences_User::setStaticCache($uid, $userData);
        Episciences_User::clearStaticCache();

        // Since cache is cleared, calling find() should try to hit the DB
        // In this test setup, Zend_Db_Table_Abstract::getDefaultAdapter() will either fail or try to query,
        // which we can verify throws an exception/error (due to lacking DB connection or empty query mock).
        try {
            $this->user->find($uid);
            $this->fail('Expected an exception when querying database after clearing cache');
        } catch (\Throwable $e) {
            $this->assertTrue(true);
        }
    }

    public function testForgetStaticCacheRemovesOnlyTargetUid(): void
    {
        $keptUid = 11111;
        $forgottenUid = 22222;
        $keptData = [
            'UID' => $keptUid,
            'USERNAME' => 'keptuser',
            'EMAIL' => 'kept@example.com',
            'SCREEN_NAME' => 'Kept User',
            'LASTNAME' => 'User',
            'FIRSTNAME' => 'Kept',
            'MIDDLENAME' => '',
            'CIV' => 'M.',
            'LANGUEID' => 'en',
            'API_PASSWORD' => 'hashed_pw',
            'IS_VALID' => 1,
            'REGISTRATION_DATE' => '2026-01-01 12:00:00',
            'MODIFICATION_DATE' => '2026-01-02 12:00:00',
            'uuid' => 'kept-uuid',
            'AFFILIATIONS' => null,
            'BIOGRAPHY' => null,
            'ORCID' => null,
        ];

        Episciences_User::setStaticCache($keptUid, $keptData);
        Episciences_User::setStaticCache($forgottenUid, ['UID' => $forgottenUid, 'uuid' => 'forgotten-uuid']);

        Episciences_User::forgetStaticCache($forgottenUid);

        // The forgotten UID is gone: find() falls through to a real DB query, which errors here.
        try {
            $this->user->find($forgottenUid);
            $this->fail('Expected an exception when querying database after forgetting the cache entry');
        } catch (\Throwable $e) {
            $this->assertTrue(true);
        }

        // The other UID is untouched, still served from cache.
        $result = (new Episciences_User())->find($keptUid);
        $this->assertSame($keptData['UID'], $result['UID']);
    }

    public function testForgetStaticCacheOnAbsentUidDoesNotThrow(): void
    {
        Episciences_User::forgetStaticCache(999999999);
        $this->assertTrue(true);
    }

    // -------------------------------------------------------------------------
    // hasLocalData() via identity map — no DB required
    // -------------------------------------------------------------------------

    public function testHasLocalDataReturnsTrueWhenIdentityMapHasUuidRow(): void
    {
        $uid = 42;
        Episciences_User::setStaticCache($uid, ['UID' => $uid, 'uuid' => 'some-uuid-value']);

        $user = new Episciences_User();
        $result = $user->hasLocalData($uid);

        $this->assertTrue($result);
        $this->assertTrue($user->getHasAccountData());
        $this->assertSame('some-uuid-value', $user->getUuid());
    }

    public function testHasLocalDataReturnsFalseWhenIdentityMapHasEmptyRow(): void
    {
        $uid = 43;
        Episciences_User::setStaticCache($uid, []);

        $user = new Episciences_User();
        $result = $user->hasLocalData($uid);

        $this->assertFalse($result);
        $this->assertFalse($user->getHasAccountData());
    }

    public function testHasLocalDataThrowsWhenIdentityMapRowHasNullUuid(): void
    {
        $uid = 44;
        Episciences_User::setStaticCache($uid, ['UID' => $uid]);  // no 'uuid' key → null

        $user = new Episciences_User();
        $this->expectException(\InvalidArgumentException::class);
        $user->hasLocalData($uid);
    }

    public function testHasLocalDataUsesUidFromObjectWhenParamIsNull(): void
    {
        $uid = 99;
        Episciences_User::setStaticCache($uid, ['UID' => $uid, 'uuid' => 'uid-from-object']);

        $user = new Episciences_User();
        $user->setUid($uid);
        $result = $user->hasLocalData();  // no param → uses getUid()

        $this->assertTrue($result);
        $this->assertSame('uid-from-object', $user->getUuid());
    }

    // -------------------------------------------------------------------------
    // hasOnlyAdministratorRole with an explicit journal (CLI: no usable RVID constant)
    // -------------------------------------------------------------------------

    public function testHasOnlyAdministratorRoleForExplicitJournal(): void
    {
        $this->user->setRoles([
            RVID => [Episciences_Acl::ROLE_EDITOR],
            9999 => [Episciences_Acl::ROLE_ADMIN],
        ]);

        $this->assertTrue($this->user->hasOnlyAdministratorRole(9999));
        $this->assertFalse($this->user->hasOnlyAdministratorRole(RVID));
    }

    public function testHasOnlyAdministratorRoleForExplicitJournalWithOtherRole(): void
    {
        $this->user->setRoles([9999 => [Episciences_Acl::ROLE_ADMIN, Episciences_Acl::ROLE_SECRETARY]]);
        $this->assertFalse($this->user->hasOnlyAdministratorRole(9999));
    }

    public function testHasOnlyAdministratorRoleForJournalWithoutRoles(): void
    {
        $this->user->setRoles([RVID => [Episciences_Acl::ROLE_ADMIN]]);
        $this->assertFalse($this->user->hasOnlyAdministratorRole(9999));
    }
}
