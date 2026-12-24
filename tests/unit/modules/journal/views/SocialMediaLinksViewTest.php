<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_User;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_View;

/**
 * Social media links of the paper management page: contributor panel and share panel.
 */
final class SocialMediaLinksViewTest extends ControllerTestCase
{
    private const string TITLE = 'Graphs & "trees" #1';
    private const string DOI = '10.1234/abc';

    /**
     * @return array<string, array{string, string}>
     */
    public static function profileLinks(): array
    {
        return [
            'X' => ['@ada', 'https://x.com/ada'],
            'X, special characters' => ['@a"b<i>', 'https://x.com/a%22b%3Ci%3E'],
            'Mastodon' => ['@ada@example.org', 'https://example.org/@ada'],
            'Mastodon, special characters' => ['@a"b<i>@example.org', 'https://example.org/@a"b<i>'],
        ];
    }

    #[DataProvider('profileLinks')]
    public function testTheContributorLinkHoldsTheWholeHandle(string $handle, string $expectedUrl): void
    {
        $xpath = $this->renderContributor($handle, []);

        self::assertSame($expectedUrl, $this->linkOf($xpath, '//a[span[contains(@class, "fa-brands")]]')->getAttribute('href'));
        self::assertSame(0.0, $xpath->evaluate('count(//i)'));
    }

    #[DataProvider('profileLinks')]
    public function testTheCoAuthorLinkHoldsTheWholeHandle(string $handle, string $expectedUrl): void
    {
        $xpath = $this->renderContributor('', [9 => $this->user(9, $handle)]);

        self::assertSame($expectedUrl, $this->linkOf($xpath, '//a[span[contains(@class, "fa-brands")]]')->getAttribute('href'));
        self::assertSame(0.0, $xpath->evaluate('count(//i)'));
    }

    public function testTheXShareLinkMentionsTheContributorAndTheCoAuthors(): void
    {
        $xpath = $this->renderShare('@a"b<i>', [9 => $this->user(9, '@charles'), 10 => $this->user(10, '@c@example.org')]);

        self::assertSame(
            ['text' => self::TITLE . ' @a"b<i> @charles', 'url' => 'https://doi.org/' . self::DOI],
            $this->queryOf($this->linkOf($xpath, '//a[starts-with(@href, "https://x.com/")]'))
        );
        self::assertSame(0.0, $xpath->evaluate('count(//i)'));
    }

    public function testTheXShareLinkHoldsTheTitleAndTheDoiWithoutHandle(): void
    {
        $xpath = $this->renderShare(null, null);

        self::assertSame(
            ['text' => self::TITLE, 'url' => 'https://doi.org/' . self::DOI],
            $this->queryOf($this->linkOf($xpath, '//a[starts-with(@href, "https://x.com/")]'))
        );
    }

    public function testTheMastodonShareLinkUsesTheServerOfTheLoggedUser(): void
    {
        $user = $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $user->setSocialMedias('@ada@example.org');

        $link = $this->linkOf($this->renderShare(null, null), '//a[contains(@href, "/share?text=")]');

        self::assertStringStartsWith('https://example.org/share?', $link->getAttribute('href'));
        self::assertSame(['text' => self::TITLE, 'url' => 'https://doi.org/' . self::DOI], $this->queryOf($link));
    }

    /**
     * @param array<int, Episciences_User> $coAuthors
     */
    private function renderContributor(string $handle, array $coAuthors): DOMXPath
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);

        return $this->render('partials/paper_contributor.phtml', [
            'article' => $this->paper(), 'id' => 'contributor', 'socialMedia' => $handle, 'coAuthorsList' => $coAuthors,
        ]);
    }

    /**
     * @param array<int, Episciences_User>|null $coAuthors
     */
    private function renderShare(?string $handle, ?array $coAuthors): DOMXPath
    {
        return $this->render('partials/paper_share.phtml', [
            'paper' => $this->paper(), 'contributorSocialMedia' => $handle, 'coAuthorsList' => $coAuthors,
        ]);
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function render(string $script, array $variables): DOMXPath
    {
        Zend_Controller_Front::getInstance()->setRequest(
            $this->getRequest()->setControllerName('administratepaper')->setActionName('view')
        );

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences\View\Helper\\');
        $view->assign($variables);

        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8"><body>' . $view->render($script) . '</body>');

        return new DOMXPath($document);
    }

    private function paper(): Episciences_Paper
    {
        $paper = $this->createStub(Episciences_Paper::class);
        $paper->method('getUid')->willReturn(7);
        $paper->method('getSubmitter')->willReturn($this->user(7, null));
        $paper->method('getTitle')->willReturn(self::TITLE);
        $paper->method('getDoi')->willReturn(self::DOI);

        return $paper;
    }

    private function user(int $uid, ?string $handle): Episciences_User
    {
        $user = new Episciences_User(['UID' => $uid, 'SCREEN_NAME' => 'User ' . $uid]);

        return $handle === null ? $user : $user->setSocialMedias($handle);
    }

    private function linkOf(DOMXPath $xpath, string $expression): DOMElement
    {
        $links = $xpath->query($expression);
        self::assertNotFalse($links);
        self::assertCount(1, $links);
        $link = $links->item(0);
        self::assertInstanceOf(DOMElement::class, $link);

        return $link;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function queryOf(DOMElement $link): array
    {
        parse_str((string)parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);

        return $query;
    }
}
