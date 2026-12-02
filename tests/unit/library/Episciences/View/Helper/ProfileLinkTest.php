<?php

declare(strict_types=1);

namespace unit\library\Episciences\View\Helper;

use Episciences\View\Helper\ProfileLink;
use Episciences_Acl;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_Controller_Router_Rewrite;
use Zend_View;

/**
 * Profile links: built by the router with the UUID, shown only when the visitor may see the profile.
 */
final class ProfileLinkTest extends ControllerTestCase
{
    private const string PUBLIC_UUID = '0f8fad5b-d9cb-469f-a165-70867728950e';
    private const string PRIVATE_UUID = '7c9e6679-7425-40de-944b-e07fc1f90ae7';
    private const int PUBLIC_UID = 20;
    private const int PRIVATE_UID = 30;

    private ProfileLink $helper;

    protected function setUp(): void
    {
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if ($router instanceof Zend_Controller_Router_Rewrite && !$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        Zend_Controller_Front::getInstance()->setRequest($this->getRequest());

        $this->db
            ->respondTo('/ROLEID IN \(/', static fn(string $sql): array => str_contains($sql, '(UID = ' . self::PUBLIC_UID . ')') ? [['FOUND' => '1']] : [])
            ->respondTo('/PARTICIPANT/', static fn(string $sql, array $bind): array => [
                ['PARTICIPANT' => in_array($bind[0], [self::PRIVATE_UID, self::UID], true) ? '1' : '0'],
            ]);

        $view = new Zend_View();
        $view->addHelperPath(APPLICATION_PATH . '/../library/Episciences/View/Helper', 'Episciences\\View\\Helper\\');
        $this->helper = $view->profileLink();
    }

    public function testHelperIsLoadedByItsName(): void
    {
        self::assertInstanceOf(ProfileLink::class, $this->helper);
    }

    public function testNameLinksAPublicProfileForAnonymousVisitors(): void
    {
        $html = $this->helper->name(self::PUBLIC_UID, strtoupper(self::PUBLIC_UUID), 'Ada <Editor>');

        self::assertSame(
            '<a href="/user/view/uuid/' . self::PUBLIC_UUID . '" data-profile-dialog=""'
            . ' data-profile-card="/user/card/uuid/' . self::PUBLIC_UUID . '" aria-haspopup="dialog">Ada &lt;Editor&gt;</a>',
            $html
        );
    }

    public function testNameIsPlainTextWhenTheProfileIsNotVisible(): void
    {
        self::assertSame('Bob &amp; co', $this->helper->name(self::PRIVATE_UID, self::PRIVATE_UUID, 'Bob & co'));
        self::assertSame('', $this->helper->button(self::PRIVATE_UID, self::PRIVATE_UUID, 'Bob'));
        self::assertSame('', $this->helper->dataAttributes(self::PRIVATE_UID, self::PRIVATE_UUID));
        self::assertNull($this->helper->url(self::PRIVATE_UID, self::PRIVATE_UUID));
    }

    public function testParticipantGetsTheButtonWithAnAccessibleName(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_AUTHOR]);

        $html = $this->helper->button(self::PRIVATE_UID, self::PRIVATE_UUID, 'Bob "B"');

        self::assertStringContainsString('href="/user/view/uuid/' . self::PRIVATE_UUID . '"', $html);
        self::assertStringContainsString('aria-label="Voir le profil de Bob &quot;B&quot;"', $html);
        self::assertStringContainsString('aria-hidden="true"', $html);
        self::assertStringNotContainsString('target=', $html);
    }

    public function testMalformedUuidGivesNoLink(): void
    {
        self::assertNull($this->helper->url(self::PUBLIC_UID, '20'));
        self::assertSame([], $this->db->queries());
    }

    public function testDataAttributesForContextMenus(): void
    {
        self::assertSame(
            'data-profile-url="/user/view/uuid/' . self::PUBLIC_UUID . '" data-profile-card="/user/card/uuid/' . self::PUBLIC_UUID . '"',
            $this->helper->dataAttributes(self::PUBLIC_UID, self::PUBLIC_UUID)
        );
    }

    public function testPhotoUrlUsesTheUuidOnly(): void
    {
        self::assertSame('/user/photo/uuid/' . self::PUBLIC_UUID . '/size/large', $this->helper->photoUrl(self::PUBLIC_UUID, 'large'));
        // Malformed: the default image, never the photo of the logged-in user
        self::assertSame('/img/user.svg', $this->helper->photoUrl('42', 'large'));
    }
}
