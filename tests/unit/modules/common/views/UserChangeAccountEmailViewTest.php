<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zend_View;

/**
 * Rendering tests for user/change-account-email.phtml: the banner explains how the address will change; the usernames
 * sharing the address are shown as text.
 */
final class UserChangeAccountEmailViewTest extends TestCase
{
    private const CONFIRMATION_BANNER = 'Un lien de confirmation sera envoyé à la nouvelle adresse';
    private const ADMINISTRATOR_BANNER = 'un autre compte utilisateur';
    private const NOT_VALIDATED = " (Vous n'avez pas encore validé ce compte par le courriel de validation)";

    /**
     * @param array<string, mixed> $vars
     */
    private function render(array $vars): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts');
        foreach ($vars as $name => $value) {
            $view->$name = $value;
        }

        return $view->render('user/change-account-email.phtml');
    }

    public function testTheOwnerIsToldAConfirmationLinkWillBeSent(): void
    {
        $html = $this->render(['confirmationRequired' => true, 'isNotAllowedToChangeEmail' => false]);

        self::assertStringContainsString(self::CONFIRMATION_BANNER, $html);
        self::assertStringNotContainsString(self::ADMINISTRATOR_BANNER, $html);
    }

    public function testAnAdministratorIsToldTheChangeIsImmediate(): void
    {
        $html = $this->render(['confirmationRequired' => false, 'isNotAllowedToChangeEmail' => false]);

        self::assertStringContainsString(self::ADMINISTRATOR_BANNER, $html);
        self::assertStringNotContainsString(self::CONFIRMATION_BANNER, $html);
    }

    public function testNoBannerWhenNoAccountWasLoaded(): void
    {
        // the action stops before setting the page variables when the account is not found
        $html = $this->render([]);

        self::assertStringNotContainsString(self::CONFIRMATION_BANNER, $html);
        self::assertStringNotContainsString(self::ADMINISTRATOR_BANNER, $html);
    }

    public function testNoConfirmationBannerWhenTheAddressCannotBeChanged(): void
    {
        $html = $this->render([
            'confirmationRequired' => true,
            'isNotAllowedToChangeEmail' => true,
            'foundLogins' => [],
        ]);

        self::assertStringNotContainsString(self::CONFIRMATION_BANNER, $html);
        self::assertStringContainsString('alert-warning', $html);
    }

    /**
     * Usernames of the shared CAS table: some were not created through the Episciences forms
     *
     * @return array<string, array{string}>
     */
    public static function usernames(): array
    {
        return [
            'tag' => ['<a href="https://example.org">jdoe</a>'],
            'entity-encoded tag' => ['&lt;b&gt;jdoe&lt;/b&gt;'],
            'quote and apostrophe' => ['j"doe\'s'],
            'ampersand' => ['j&doe'],
            'accented letters' => ['élodie.durand@example.org'],
        ];
    }

    #[DataProvider('usernames')]
    public function testTheUsernamesSharingTheAddressAreShownAsText(string $username): void
    {
        $items = $this->loginItems($this->renderSharedAddress([
            ['username' => $username, 'validated' => true],
            ['username' => 'jsmith', 'validated' => true],
        ]));

        self::assertSame([$username, 'jsmith'], array_map(static fn(DOMElement $item): string => $item->textContent, $items));
        foreach ($items as $item) {
            self::assertSame(1, $item->childNodes->length, 'no element injected in the list item');
            self::assertSame(XML_TEXT_NODE, $item->firstChild?->nodeType);
        }
    }

    public function testOnlyTheAccountsNotValidatedAreMentioned(): void
    {
        $items = $this->loginItems($this->renderSharedAddress([
            ['username' => 'jdoe', 'validated' => true],
            ['username' => 'jdoe2', 'validated' => false],
        ]));

        self::assertSame(['jdoe', 'jdoe2' . self::NOT_VALIDATED], array_map(static fn(DOMElement $item): string => $item->textContent, $items));
    }

    public function testTheWarningExplainsHowToMergeTheAccounts(): void
    {
        $xpath = $this->xpath($this->renderSharedAddress([], 'support"@example.org'));

        $warning = self::nodes($xpath, '//div[contains(@class, "alert-warning")]')->item(0);
        self::assertInstanceOf(DOMElement::class, $warning);
        self::assertStringContainsString('Plusieurs comptes ont été créés avec cette adresse de courriel.', $warning->textContent);
        self::assertStringContainsString("Voici la liste des noms d'utilisateur trouvés pour votre compte :", $warning->textContent);
        self::assertSame(0, self::nodes($xpath, '//ul')->length, 'no empty list');

        $link = self::nodes($xpath, '//blockquote/a')->item(0);
        self::assertInstanceOf(DOMElement::class, $link);
        self::assertSame('mailto:support"@example.org', $link->getAttribute('href'));
        self::assertSame(['href'], array_map(static fn($attribute): string => $attribute->name, iterator_to_array($link->attributes, false)));
    }

    /**
     * @param list<array{username: string, validated: bool}> $foundLogins
     */
    private function renderSharedAddress(array $foundLogins, string $supportEmail = 'support@example.org'): string
    {
        return $this->render([
            'confirmationRequired' => true,
            'isNotAllowedToChangeEmail' => true,
            'foundLogins' => $foundLogins,
            'supportEmail' => $supportEmail,
        ]);
    }

    /**
     * @return list<DOMElement>
     */
    private function loginItems(string $html): array
    {
        $items = [];
        foreach (self::nodes($this->xpath($html), '//div[contains(@class, "alert-warning")]/ul/li') as $item) {
            self::assertInstanceOf(DOMElement::class, $item);
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @return DOMNodeList<\DOMNameSpaceNode|\DOMNode>
     */
    private static function nodes(DOMXPath $xpath, string $expression): DOMNodeList
    {
        $nodes = $xpath->query($expression);
        self::assertInstanceOf(DOMNodeList::class, $nodes);

        return $nodes;
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR);

        return new DOMXPath($dom);
    }
}
