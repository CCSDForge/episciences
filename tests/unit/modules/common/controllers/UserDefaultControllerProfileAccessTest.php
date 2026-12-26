<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Episciences_Acl;
use Episciences_User;
use UserDefaultController;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Action_HelperBroker;
use Zend_Layout;
use Zend_Layout_Controller_Action_Helper_Layout;

require_once APPLICATION_PATH . '/modules/common/controllers/UserDefaultController.php';

/**
 * Profiles (user/view, user/card, user/photo) are addressed by UUID and shown according to
 * Episciences\User\ProfileAccessPolicy; every refusal looks like a missing account.
 */
final class UserDefaultControllerProfileAccessTest extends ControllerTestCase
{
    private const string EDITOR_UUID = '0f8fad5b-d9cb-469f-a165-70867728950e';
    private const string AUTHOR_UUID = '7c9e6679-7425-40de-944b-e07fc1f90ae7';
    private const string UNKNOWN_UUID = 'f47ac10b-58cc-4372-a567-0e02b2c3d479';
    private const int EDITOR_UID = 20;
    private const int AUTHOR_UID = 30;

    protected function setUp(): void
    {
        ProfileAccessTestController::$rendered = [];
        ProfileAccessTestController::$accounts = [
            self::EDITOR_UID => $this->account(self::EDITOR_UID, self::EDITOR_UUID, 'Ada Editor'),
            self::AUTHOR_UID => $this->account(self::AUTHOR_UID, self::AUTHOR_UUID, 'Bob Author'),
        ];

        if (!Zend_Controller_Action_HelperBroker::hasHelper('layout')) {
            Zend_Controller_Action_HelperBroker::addHelper(new Zend_Layout_Controller_Action_Helper_Layout(new Zend_Layout()));
        }

        $uids = [self::EDITOR_UUID => self::EDITOR_UID, self::AUTHOR_UUID => self::AUTHOR_UID];
        $this->db
            ->respondTo('/uuid = \'([0-9a-f-]{36})\'/', static function (string $sql) use ($uids): array {
                preg_match('/uuid = \'([0-9a-f-]{36})\'/', $sql, $match);
                return isset($uids[$match[1]]) ? [['UID' => (string)$uids[$match[1]]]] : [];
            })
            // Public profile: only the editor holds a public role
            ->respondTo('/ROLEID IN \(/', static fn(string $sql): array => str_contains($sql, '(UID = ' . self::EDITOR_UID . ')') ? [['FOUND' => '1']] : [])
            // Participants of the journal: the editor, the author and the visitor UID (see logInAsParticipant())
            ->respondTo('/PARTICIPANT/', static fn(string $sql, array $bind): array => [
                ['PARTICIPANT' => in_array($bind[0], [self::EDITOR_UID, self::AUTHOR_UID, self::UID], true) ? '1' : '0'],
            ]);
    }

    protected function tearDown(): void
    {
        ProfileAccessTestController::$rendered = [];
        ProfileAccessTestController::$accounts = [];
    }

    private function account(int $uid, string $uuid, string $screenName): Episciences_User
    {
        $user = new Episciences_User(['UID' => $uid]);
        $user->setUuid($uuid);
        $user->setScreenName($screenName);
        $user->setRoles([RVID => [Episciences_Acl::ROLE_MEMBER]]);

        return $user;
    }

    /**
     * @param array<string, mixed> $params route parameters
     * @param array<string, mixed> $query
     */
    private function call(string $action, array $params = [], array $query = []): DispatchResult
    {
        return $this->dispatch(ProfileAccessTestController::class, $action, $this->getRequest($query, $params));
    }

    private function assertUnavailable(DispatchResult $result): void
    {
        self::assertSame(404, $result->statusCode());
        self::assertSame(['user/profile_unavailable.phtml'], ProfileAccessTestController::$rendered);
        self::assertSame('noindex', $result->header('X-Robots-Tag'));
        self::assertObjectNotHasProperty('user', $result->view);
    }

    // user/view

    public function testAnonymousVisitorSeesAPublicProfileByUuid(): void
    {
        $result = $this->call('view', ['uuid' => self::EDITOR_UUID]);

        self::assertSame(200, $result->statusCode());
        self::assertSame('Ada Editor', $result->view->user['SCREEN_NAME']);
        self::assertSame('same-origin', $result->header('Referrer-Policy'));
        self::assertNull($result->header('X-Robots-Tag'));
    }

    public function testAnonymousVisitorGetsTheSame404ForEveryRefusal(): void
    {
        foreach ([self::AUTHOR_UUID, self::UNKNOWN_UUID, 'not-a-uuid', '../' . self::EDITOR_UUID] as $uuid) {
            ProfileAccessTestController::$rendered = [];
            $this->assertUnavailable($this->call('view', ['uuid' => $uuid]));
        }
    }

    public function testFormerUseridParameterIsNoLongerResolvedFromAnySource(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ROOT]);

        $this->assertUnavailable($this->call('view', ['userid' => (string)self::EDITOR_UID]));

        ProfileAccessTestController::$rendered = [];
        $this->assertUnavailable($this->call('view', [], ['userid' => (string)self::EDITOR_UID]));

        ProfileAccessTestController::$rendered = [];
        $request = $this->postRequest(['userid' => (string)self::EDITOR_UID]);
        $this->assertUnavailable($this->dispatch(ProfileAccessTestController::class, 'view', $request));
    }

    public function testPlainMemberCannotSeeAnAuthor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER], 999);

        $this->assertUnavailable($this->call('view', ['uuid' => self::AUTHOR_UUID]));
    }

    public function testParticipantSeesAnotherParticipantWithoutIndexing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_REVIEWER]);

        $result = $this->call('view', ['uuid' => self::AUTHOR_UUID]);

        self::assertSame(200, $result->statusCode());
        self::assertSame('Bob Author', $result->view->user['SCREEN_NAME']);
        self::assertSame('noindex', $result->header('X-Robots-Tag'));
    }

    public function testOwnProfileWithoutParameter(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);

        $result = $this->call('view');

        self::assertSame(200, $result->statusCode());
        self::assertSame(self::UID, (int)$result->view->user['uid']);
    }

    public function testAnonymousVisitorWithoutParameterIsAskedToLogIn(): void
    {
        $result = $this->call('view');

        self::assertSame(['error/error.phtml'], ProfileAccessTestController::$rendered);
        self::assertTrue($result->view->showLoginLinks);
    }

    // user/card

    public function testCardOfAPublicProfile(): void
    {
        $result = $this->call('card', ['uuid' => self::EDITOR_UUID]);

        self::assertSame(200, $result->statusCode());
        self::assertSame(['user/profile_card.phtml'], ProfileAccessTestController::$rendered);
        self::assertSame('Ada Editor', $result->view->user['SCREEN_NAME']);
        self::assertSame('private, no-store', $result->header('Cache-Control'));
        self::assertSame('noindex', $result->header('X-Robots-Tag'));
    }

    public function testCardRefusalIsAnEmpty404(): void
    {
        foreach ([self::AUTHOR_UUID, self::UNKNOWN_UUID, 'nope', null] as $uuid) {
            ProfileAccessTestController::$rendered = [];
            $result = $this->call('card', $uuid === null ? [] : ['uuid' => $uuid]);

            self::assertSame(404, $result->statusCode());
            self::assertSame('', $result->body());
            self::assertSame([], ProfileAccessTestController::$rendered);
        }
    }

    public function testCardAnswersOnlyGet(): void
    {
        $result = $this->dispatch(ProfileAccessTestController::class, 'card', $this->postRequest(['uuid' => self::EDITOR_UUID]));

        self::assertSame(405, $result->statusCode());
        self::assertSame('GET, HEAD', $result->header('Allow'));
    }

    public function testCardAnswersHead(): void
    {
        $result = $this->dispatch(
            ProfileAccessTestController::class,
            'card',
            $this->getRequest([], ['uuid' => self::EDITOR_UUID])->setMethod('HEAD')
        );

        self::assertSame(200, $result->statusCode());
        self::assertSame(['user/profile_card.phtml'], ProfileAccessTestController::$rendered);
    }

    // user/photo

    public function testPhotoRefusalsGetTheDefaultImageWithTheSameHeaders(): void
    {
        $answers = [];
        foreach ([['uuid' => self::AUTHOR_UUID], ['uuid' => self::UNKNOWN_UUID], ['uuid' => 'x'], ['uid' => (string)self::AUTHOR_UID]] as $params) {
            $result = $this->call('photo', $params + ['size' => 'large']);
            $answers[] = [$result->statusCode(), $result->response->getHeaders(), $result->body()];
        }

        self::assertSame(200, $answers[0][0]);
        self::assertStringContainsString('<svg', $answers[0][2]);
        // same URL as the real photo, which a login may unlock: never reused without revalidation
        self::assertSame('private, no-cache', $result->header('Cache-Control'));
        foreach ($answers as $answer) {
            self::assertEquals($answers[0], $answer);
        }
    }

    public function testFormerUidParameterIsNotResolved(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ROOT]);

        $this->call('photo', ['uid' => (string)self::AUTHOR_UID, 'size' => 'large']);

        self::assertSame([], $this->db->queries());
    }

    public function testPhotoOfAPublicProfileIsLookedUpByUuid(): void
    {
        $this->call('photo', ['uuid' => self::EDITOR_UUID, 'size' => 'large']);

        self::assertStringContainsString(self::EDITOR_UUID, $this->db->selects()[0]);
    }

    public function testInitialsAvatarNeedsNoAccount(): void
    {
        $result = $this->call('photo', ['name' => 'Ada Editor', 'size' => 'initials']);

        self::assertSame(200, $result->statusCode());
        self::assertStringContainsString('<svg', $result->body());
        self::assertSame([], $this->db->queries());
    }

    public function testInitialsAvatarNameIsNotDecodedTwice(): void
    {
        // The router hands over the name already decoded: a "+" is part of the name, not an encoded space
        $plusName = $this->call('photo', ['name' => 'Zed+Quinn', 'size' => 'initials'])->body();
        $spaceName = $this->call('photo', ['name' => 'Zed Quinn', 'size' => 'initials'])->body();

        self::assertNotSame($spaceName, $plusName);
    }
}

/**
 * Loads the accounts programmed by the test (no CAS database) and records the scripts rendered.
 */
final class ProfileAccessTestController extends UserDefaultController
{
    /** @var array<int, Episciences_User> */
    public static array $accounts = [];

    /** @var list<string> */
    public static array $rendered = [];

    protected function loadProfile(int $uid): ?Episciences_User
    {
        return self::$accounts[$uid] ?? null;
    }

    public function renderScript($script, $name = null): void
    {
        self::$rendered[] = $script;
    }
}
