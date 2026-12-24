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
            'Mastodon' => ['@ada@social.example.org', 'https://social.example.org/@ada'],
            'Mastodon, other characters' => ['@a"b@social.example.org"c', 'https://social.example.org"c/@a"b'],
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
            self::assertSame(['class', 'href', 'target'], self::attributes($link));
        }
    }

    public function testTheHandlesAreEncodedInTheSharingLink(): void
    {
        $html = $this->render('paper_share', ['paper' => $this->paper(), 'contributorSocialMedia' => '@a"b', 'coAuthorsList' => [$this->user('@c&d')]]);

        self::assertStringContainsString('https://x.com/intent/tweet/?text=Notes%20%40a%22b%20%40c%26d&url=https://doi.org/10.0000/notes', $html);
        self::assertStringContainsString('href="https://social.example.org/share?text=Notes', $html);
    }

    public function testTheMastodonServerIsEscapedInTheSharingLink(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER])->setSocialMedias('@me@social.example.org"b');

        $html = $this->render('paper_share', ['paper' => $this->paper(), 'coAuthorsList' => []]);

        self::assertStringContainsString('href="https://social.example.org&quot;b/share?text=Notes', $html);
    }

    private function user(string $handle): Episciences_User
    {
        return (new Episciences_User(['UID' => 9, 'SCREEN_NAME' => 'Charles Babbage']))->setSocialMedias($handle);
    }

    private function paper(): Episciences_Paper
    {
        $paper = $this->createStub(Episciences_Paper::class);
        $paper->method('getUid')->willReturn(7);
        $paper->method('getSubmitter')->willReturn(new Episciences_User(['UID' => 7, 'SCREEN_NAME' => 'Ada Lovelace']));
        $paper->method('getTitle')->willReturn('Notes');
        $paper->method('getDoi')->willReturn('10.0000/notes');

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
     * @return list<string>
     */
    private static function attributes(DOMElement $element): array
    {
        $names = [];
        foreach ($element->attributes ?? [] as $attribute) {
            // name given to the links that only show an icon
            if ($attribute->nodeName !== 'aria-label') {
                $names[] = $attribute->nodeName;
            }
        }
        sort($names);

        return $names;
    }
}
