<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use DOMDocument;
use DOMElement;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_User;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_View;

/**
 * Links of the paper page built from the social media handles of the accounts.
 */
final class SocialMediaLinksTest extends ControllerTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Zend_Controller_Front::getInstance()->setRequest($this->getRequest()->setControllerName('administratepaper')->setActionName('view'));
        $this->logInAs([Episciences_Acl::ROLE_MEMBER])->setSocialMedias('@me@social.example.org');
    }

    /**
     * @return array<string, array{string, string}> handle, URL of the profile
     */
    public static function handleProvider(): array
    {
        return [
            'X' => ['@ada', 'https://x.com/ada'],
            'X, other characters' => ['@a"b c', 'https://x.com/a%22b%20c'],
            'X, without @' => ['ada', 'https://x.com/ada'],
            'Bluesky' => ['@ada.bsky.social', 'https://bsky.app/profile/ada.bsky.social'],
            'Mastodon' => ['@ada@social.example.org', 'https://social.example.org/@ada'],
            'Mastodon, other characters' => ['@a"b@social.example.org', 'https://social.example.org/@a%22b'],
            'Mastodon, profile URL' => ['https://social.example.org/@ada', 'https://social.example.org/@ada'],
        ];
    }

    #[DataProvider('handleProvider')]
    public function testTheContributorAndTheCoAuthorAreLinkedToTheirProfile(string $handle, string $url): void
    {
        $html = $this->render('paper_contributor', ['article' => $this->paper(), 'socialMedia' => $handle, 'coAuthorsList' => [9 => $this->user($handle)]]);

        $links = array_values(array_filter(self::links($html), static fn(DOMElement $link): bool => str_starts_with($link->getAttribute('href'), 'https://')));

        self::assertCount(2, $links);
        foreach ($links as $link) {
            self::assertSame($url, $link->getAttribute('href'));
            self::assertSame(['aria-label', 'class', 'href', 'rel', 'target', 'title'], self::attributes($link));
            self::assertMatchesRegularExpression('/(Ada Lovelace|Charles Babbage) \(/', $link->getAttribute('aria-label'));
        }
    }

    public function testAHandleWithoutProfileHasNoLink(): void
    {
        $html = $this->render('paper_contributor', ['article' => $this->paper(), 'socialMedia' => '@ada@social.example.org"c', 'coAuthorsList' => []]);

        self::assertStringNotContainsString('social.example.org', $html);
    }

    public function testOnlyTheXAccountsAreMentionedInTheXPost(): void
    {
        $coAuthors = [$this->user('@charles.bsky.social'), $this->user('@charles@social.example.org'), $this->user('charles')];

        $html = $this->render('paper_share', ['paper' => $this->paper(), 'contributorSocialMedia' => 'ada', 'coAuthorsList' => $coAuthors]);
        self::assertStringContainsString('?text=Notes%20%40ada%20%40charles&amp;url=', $html);

        $html = $this->render('paper_share', ['paper' => $this->paper(), 'contributorSocialMedia' => '@ada.bsky.social', 'coAuthorsList' => []]);
        self::assertStringContainsString('?text=Notes&amp;url=', $html);
    }

    public function testTheWholeTitleAndTheDoiAreInEverySharingLink(): void
    {
        $title = 'Notes & "queries" #1 <b>100%</b> é';
        $links = self::sharingLinks($this->render('paper_share', ['paper' => $this->paper($title, '10.0000/a&b#c')]));

        self::assertCount(6, $links);
        foreach ($links as $link) {
            $url = $link->getAttribute('href');
            self::assertNull(parse_url($url, PHP_URL_FRAGMENT));
            parse_str((string)parse_url($url, PHP_URL_QUERY), $parameters);

            self::assertContains('https://doi.org/10.0000/a&b#c', $parameters);
            if (!str_contains($url, 'facebook.com')) {
                self::assertContains($title, $parameters);
            }
        }
    }

    public function testTheSharingLinksHaveAnAccessibleName(): void
    {
        $links = self::sharingLinks($this->render('paper_share', ['paper' => $this->paper()]));

        self::assertCount(6, $links);
        foreach ($links as $link) {
            self::assertNotSame('', $link->getAttribute('aria-label'));
        }
    }

    public function testTheHandlesAreEncodedInTheSharingLink(): void
    {
        $html = $this->render('paper_share', ['paper' => $this->paper(), 'contributorSocialMedia' => '@a"b', 'coAuthorsList' => [$this->user('@c&d')]]);

        self::assertStringContainsString('https://x.com/intent/tweet/?text=Notes%20%40a%22b%20%40c%26d&amp;url=https%3A%2F%2Fdoi.org%2F10.0000%2Fnotes', $html);
        self::assertStringContainsString('href="https://social.example.org/share?text=Notes', $html);
    }

    public function testThereIsNoMastodonSharingLinkForAnInvalidServer(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER])->setSocialMedias('@me@social.example.org"b');

        $html = $this->render('paper_share', ['paper' => $this->paper(), 'coAuthorsList' => []]);

        self::assertStringNotContainsString('social.example.org', $html);
    }

    private function user(string $handle): Episciences_User
    {
        return (new Episciences_User(['UID' => 9, 'SCREEN_NAME' => 'Charles Babbage']))->setSocialMedias($handle);
    }

    private function paper(string $title = 'Notes', string $doi = '10.0000/notes'): Episciences_Paper
    {
        $paper = $this->createStub(Episciences_Paper::class);
        $paper->method('getUid')->willReturn(7);
        $paper->method('getSubmitter')->willReturn(new Episciences_User(['UID' => 7, 'SCREEN_NAME' => 'Ada Lovelace']));
        $paper->method('getTitle')->willReturn($title);
        $paper->method('getDoi')->willReturn($doi);

        return $paper;
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function render(string $partial, array $variables): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences\View\Helper\\');
        $view->assign($variables);

        return $view->render('partials/' . $partial . '.phtml');
    }

    /**
     * @return list<DOMElement>
     */
    private static function links(string $html): array
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');

        return array_values(iterator_to_array($document->getElementsByTagName('a')));
    }

    /**
     * @return list<DOMElement>
     */
    private static function sharingLinks(string $html): array
    {
        return array_values(array_filter(
            self::links($html),
            static fn(DOMElement $link): bool => $link->getAttribute('class') === 'resp-sharing-button__link'
        ));
    }

    /**
     * @return list<string>
     */
    private static function attributes(DOMElement $element): array
    {
        $names = [];
        foreach ($element->attributes ?? [] as $attribute) {
            $names[] = $attribute->nodeName;
        }
        sort($names);

        return $names;
    }
}
