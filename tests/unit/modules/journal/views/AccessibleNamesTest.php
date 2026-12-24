<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences_Acl;
use Episciences_Editor;
use Episciences_Paper;
use Episciences_User;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_Controller_Router_Rewrite;
use Zend_Locale;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

/**
 * Buttons and links that only show an icon have a name (WCAG 2.4.4, 4.1.2): the tooltips empty the title
 * attribute, which cannot name them. The translations below contain characters to escape.
 */
final class AccessibleNamesTest extends ControllerTestCase
{
    private const DOCID = 12;

    #[\Override]
    protected function setUp(): void
    {
        // the views load these libraries
        foreach (['VENDOR_JQUERY_UI_THEME_CSS', 'VENDOR_JQUERY_DATATABLES', 'VENDOR_DATATABLES_BOOTSTRAP', 'VENDOR_DATATABLES_CSS'] as $constant) {
            defined($constant) || define($constant, '');
        }

        $router = Zend_Controller_Front::getInstance()->getRouter();
        if ($router instanceof Zend_Controller_Router_Rewrite && !$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        Zend_Controller_Front::getInstance()->setRequest($this->getRequest()->setControllerName('administratepaper')->setActionName('list'));

        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        Zend_Registry::set('Zend_Translate', new Zend_Translate([
            'adapter' => 'array',
            'content' => [
                'Assigner au volume principal' => 'Assign "main" volume',
                'Actions pour %s' => 'Actions for %s',
                'Auteurs' => '<b>"Authors"</b>',
                'Filtrer' => '"Filter"',
            ],
            'locale' => 'en',
        ]));
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function render(string $script, array $variables): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts/');
        $view->addScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences\View\Helper\\');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Ccsd/View/Helper', 'Ccsd_View_Helper');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->assign($variables);

        return $view->render($script);
    }

    /**
     * Names of the buttons and links of the page; fails when one of them has neither text nor aria-label
     *
     * @return list<string>
     */
    private static function names(string $html): array
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
        $names = [];

        foreach ((new DOMXPath($document))->query('//button | //a') ?: [] as $element) {
            self::assertInstanceOf(DOMElement::class, $element);
            $name = trim($element->getAttribute('aria-label') ?: $element->textContent);
            self::assertNotSame('', $name, 'no name: ' . $document->saveHTML($element));
            $names[] = $name;
        }

        return $names;
    }

    private function paper(): Episciences_Paper
    {
        $submitter = new Episciences_User(['UID' => 7, 'SCREEN_NAME' => 'Ada Lovelace']);
        $paper = $this->createStub(Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(self::DOCID);
        $paper->method('getUid')->willReturn(7);
        $paper->method('getSubmitter')->willReturn($submitter);
        $paper->method('isEditable')->willReturn(true);
        $paper->method('getTitle')->willReturn('Notes');
        $paper->method('getDoi')->willReturn('10.0000/notes');

        return $paper;
    }

    public function testTheVolumeButtonIsNamedAndEscaped(): void
    {
        $html = $this->render('partials/paper_volumes.phtml', ['article' => $this->paper(), 'isPartial' => true, 'volumes' => []]);

        self::assertSame(['Assign "main" volume'], self::names($html));
        self::assertStringContainsString('title="Assign &quot;main&quot; volume"', $html);
        self::assertStringContainsString('aria-hidden="true"', $html);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function allowedProvider(): array
    {
        return ['allowed' => [true], 'not allowed' => [false]];
    }

    #[DataProvider('allowedProvider')]
    public function testTheSectionButtonIsNamed(bool $isAllowed): void
    {
        $paper = $this->createStub(Episciences_Paper::class);
        $paper->method('getUid')->willReturn(self::UID);

        $html = $this->render('partials/paper_section.phtml', ['article' => $paper, 'isPartial' => true, 'isAllowed' => $isAllowed, 'sections' => []]);

        self::assertSame(['Déplacer dans une rubrique'], self::names($html));
    }

    public function testTheVolumePropertiesLinkIsNamed(): void
    {
        $html = $this->render('partials/paper_volume_position.phtml', ['docId' => self::DOCID, 'vid' => 3, 'position' => 0, 'from' => 'list']);

        self::assertSame(['Propriétés du volume et ordre des articles'], self::names($html));
    }

    public function testTheInvitationButtonIsNamed(): void
    {
        $html = $this->render('partials/reviewer_invitation_button.phtml', ['paper' => $this->paper(), 'canBeReviewed' => true, 'controller' => 'administratepaper', 'action' => 'list']);

        self::assertSame(['Inviter un relecteur'], self::names($html));
    }

    public function testTheAssignmentButtonIsNamed(): void
    {
        $html = $this->render('partials/paper_editors_copyeditors_assign_button.phtml', ['paper' => $this->paper(), 'btnName' => 'Assigner des rédacteurs', 'btnId' => 'editors', 'isPartial' => true]);

        self::assertSame(['Assigner des rédacteurs'], self::names($html));
    }

    public function testTheContactLinkIsNamed(): void
    {
        $html = $this->render('partials/user-contact.phtml', ['uid' => 7, 'docId' => self::DOCID, 'title' => 'Contacter ce relecteur']);

        self::assertSame(['Contacter ce relecteur'], self::names($html));
    }

    public function testTheContactLinksOfTheEditorsAreNamed(): void
    {
        $editor = new Episciences_Editor(['UID' => 9, 'SCREEN_NAME' => 'Charles Babbage']);
        $editor->setAssignedSections([]);
        $variables = ['article' => $this->paper(), 'isPartial' => true, 'id' => 'list'];

        $editors = self::names($this->render('partials/paper_editors.phtml', $variables + ['editors' => [9 => $editor]]));
        $copyEditor = new \Episciences_CopyEditor(['UID' => 9, 'SCREEN_NAME' => 'Charles Babbage']);
        $copyEditor->setAssignedSections([]);
        $copyEditors = self::names($this->render('partials/paper_copy_editors.phtml', $variables + ['editors' => [], 'copyEditors' => [$copyEditor]]));

        self::assertContains('Contacter ce rédacteur', $editors);
        self::assertContains('Contacter ce préparateur de copie', $copyEditors);
    }

    public function testTheActionsOnTheContributorAndTheCoAuthorsAreNamed(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ADMIN]);
        $coAuthor = new Episciences_User(['UID' => 9, 'SCREEN_NAME' => 'Charles Babbage']);
        $coAuthor->setSocialMedias('@charles@social.example.org');

        $html = $this->render('partials/paper_contributor.phtml', ['article' => $this->paper(), 'coAuthorsList' => [9 => $coAuthor], 'socialMedia' => '@ada.bsky.social']);
        $names = self::names($html);

        self::assertContains('Voir le profil Bluesky de Ada Lovelace (nouvelle fenêtre)', $names);
        self::assertContains('Voir le profil Mastodon de Charles Babbage (nouvelle fenêtre)', $names);
        self::assertCount(2, array_keys($names, 'Contacter ce contributeur', true));
        self::assertContains('Changer le contributeur', $names);
        // reachable with the keyboard
        self::assertMatchesRegularExpression('#<button type="button" id="remove-coauthor"[^>]*aria-label="Supprimer ce co-auteur"#', $html);
    }

    public function testTheSharingLinksAreNamed(): void
    {
        $user = $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $user->setSocialMedias('@ada@social.example.org');

        $names = self::names($this->render('partials/paper_share.phtml', ['paper' => $this->paper(), 'coAuthorsList' => []]));

        self::assertSame(
            [
                'Partager par courriel',
                'Partager sur X (nouvelle fenêtre)',
                'Partager sur Mastodon (nouvelle fenêtre)',
                'Partager sur LinkedIn (nouvelle fenêtre)',
                'Partager sur Reddit (nouvelle fenêtre)',
                'Partager sur Facebook (nouvelle fenêtre)',
            ],
            array_slice($names, 0, 6)
        );
    }

    public function testTheLinkThatFoldsASearchFilterIsNamed(): void
    {
        $html = $this->render('partials/search_facets.phtml', [
            'numFound' => 1,
            'parsedSearchParams' => ['q' => 'notes'],
            'facets' => [[
                'fieldName' => 'author', 'displayName' => 'Auteurs', 'searchMapping' => 'author', 'hasSepInValue' => false,
                'translated' => false, 'translationPrefix' => '', 'values' => array_fill_keys(array_map(static fn(int $i): string => '<i>Ada ' . $i, range(1, 11)), 1),
            ]],
        ]);

        self::assertSame('Afficher / masquer : <b>"Authors"</b>', self::names($html)[0]);
        // the translations and the values of the filter are escaped
        self::assertStringContainsString('<h3 class="widget-header">&lt;b&gt;&quot;Authors&quot;&lt;/b&gt;', $html);
        self::assertStringContainsString('placeholder="&quot;Filter&quot;"', $html);
        self::assertStringNotContainsString('<i>Ada', $html);
        self::assertStringContainsString('aria-controls="author-facet-content"', $html);
        // unfolded at first, then updated by the script of the view when the filter is folded and unfolded
        self::assertStringContainsString('aria-expanded="true"', $html);
        self::assertMatchesRegularExpression("#hide\.bs\.collapse[^}]*'aria-expanded', 'false'#", $html);
        self::assertMatchesRegularExpression("#show\.bs\.collapse[^}]*'aria-expanded', 'true'#", $html);
    }

    public function testTheMenuOfAReviewerIsNamedAfterTheReviewer(): void
    {
        $paper = $this->paper();
        $paper->method('getReviewers')->willReturn([]);
        $paper->method('getRatings')->willReturn([]);
        // a name that is also a language code
        $invitation = ['ASSIGNMENT_ID' => 1, 'UID' => 9, 'TMP_USER' => 1, 'ASSIGNMENT_STATUS' => 'active',
            'INVITATION_DATE' => '2026-01-01 00:00:00', 'ASSIGNMENT_DATE' => '2026-01-02 00:00:00', 'EXPIRATION_DATE' => '2026-02-01 00:00:00',
            'ANSWER_DATE' => '2026-01-03 00:00:00', 'ASSIGNMENT_DEADLINE' => '2026-02-01 00:00:00', 'reviewer' => ['fullname' => 'En', 'alias' => 1]];

        $names = self::names($this->render('partials/paper_reviewers.phtml', ['article' => $paper, 'invitations' => ['active' => [$invitation]]]));

        self::assertContains('Actions for En', $names);
    }

    public function testTheActionsOfTheUsersListAreNamed(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ROOT, Episciences_Acl::ROLE_SECRETARY]);
        $user = static fn(int $uid): array => [
            'uid' => $uid, 'uuid' => null, 'SCREEN_NAME' => 'Ada Lovelace', 'isCasUserValid' => true,
            'CAS' => ['USERNAME' => 'ada', 'EMAIL' => 'ada@example.org'], 'ROLES' => [RVID => [Episciences_Acl::ROLE_MEMBER]],
        ];

        $names = self::names($this->render('user/list.phtml', ['localUsers' => [$user(self::UID), $user(9)]]));

        foreach (['Modifier les rôles', 'Modifier mon compte.', 'Modifier ce compte.', 'Supprimer ce compte.'] as $name) {
            self::assertContains($name, $names);
        }
    }
}
