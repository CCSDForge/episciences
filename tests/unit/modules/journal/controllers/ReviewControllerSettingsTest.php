<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Ccsd_Form;
use Episciences\Form\FieldDescriptions;
use Episciences\Tca\Dto\FeaturesEnabled;
use Episciences\Tca\Dto\Payload;
use Episciences\Form\SavedValues;
use Episciences_Acl;
use Episciences_Repositories;
use Episciences_Review;
use Episciences_Review_DoiSettings;
use Episciences_ReviewsManager;
use ReflectionProperty;
use ReviewController;
use Episciences\Tca\Config\JournalSettings;
use unit\modules\support\UnconfiguredTcaReviewController;
use unit\modules\ControllerTestCase;
use unit\modules\support\WrittenReviewSettings;
use Zend_Controller_Action_Helper_FlashMessenger;
use Zend_Form;
use Zend_Form_Element;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

/**
 * Journal settings page (review/settings): the form built by Episciences_Review::settingsForm(),
 * ReviewController::settingsAction() and the review/settings.phtml view.
 */
final class ReviewControllerSettingsTest extends ControllerTestCase
{
    private const DOI_PREFIX = '10.12345';
    private const LICENSE = 'CC-BY-4.0';

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'ReviewController');
        require_once dirname(__DIR__, 2) . '/support/UnconfiguredTcaReviewController.php';
    }

    /**
     * Repositories offered by the form, whatever the test database holds.
     */
    private const METADATA_SOURCES = [
        1 => [Episciences_Repositories::REPO_LABEL => 'HAL', Episciences_Repositories::REPO_TYPE => Episciences_Repositories::TYPE_PAPERS_REPOSITORY],
    ];

    private mixed $previousMetadataSources = null;

    /** @var array<mixed> */
    private array $previousRepositories = [];

    protected function setUp(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_CHIEF_EDITOR]);
        $this->clearFlashMessages();

        $this->previousMetadataSources = Zend_Registry::isRegistered('metadataSources') ? Zend_Registry::get('metadataSources') : null;
        Zend_Registry::set('metadataSources', self::METADATA_SOURCES);
        $this->previousRepositories = $this->repositoriesCache([]);
    }

    protected function tearDown(): void
    {
        $this->clearFlashMessages();

        $this->repositoriesCache($this->previousRepositories);
        if ($this->previousMetadataSources !== null) {
            Zend_Registry::set('metadataSources', $this->previousMetadataSources);
        } else {
            Zend_Registry::getInstance()->offsetUnset('metadataSources');
        }
    }

    /**
     * Replaces the repositories cached by Episciences_Repositories with $cache.
     *
     * @param array<mixed> $cache
     * @return array<mixed> the previous cache
     */
    private function repositoriesCache(array $cache): array
    {
        $property = new ReflectionProperty(Episciences_Repositories::class, '_repositories');
        $current = $property->getValue();
        $property->setValue(null, $cache);

        return is_array($current) ? $current : [];
    }

    private function clearFlashMessages(): void
    {
        foreach (['warning', 'success', 'danger', 'error'] as $namespace) {
            (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace($namespace)->clearCurrentMessages();
        }
    }

    private function journal(): Episciences_Review
    {
        $journal = Episciences_ReviewsManager::find(RVID);
        self::assertInstanceOf(Episciences_Review::class, $journal);
        $journal->loadSettings();

        return $journal;
    }

    private function settingsForm(): Zend_Form
    {
        $this->givenJournal();

        return $this->journal()->settingsForm();
    }

    /**
     * A valid post of the form: required fields and deadlines with their unit.
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function validPost(array $values = []): array
    {
        return array_merge([
            'submit' => 'submit',
            Episciences_Review::SETTING_REPOSITORIES => ['1'],
            Episciences_Review::SETTING_INVITATION_DEADLINE => '1',
            Episciences_Review::SETTING_INVITATION_DEADLINE_UNIT => 'month',
            Episciences_Review::SETTING_RATING_DEADLINE => '2',
            Episciences_Review::SETTING_RATING_DEADLINE_UNIT => 'month',
            Episciences_Review::SETTING_RATING_DEADLINE_MIN => '1',
            Episciences_Review::SETTING_RATING_DEADLINE_MIN_UNIT => 'month',
            Episciences_Review::SETTING_RATING_DEADLINE_MAX => '6',
            Episciences_Review::SETTING_RATING_DEADLINE_MAX_UNIT => 'month',
            Episciences_Review::SETTING_TCA_EXCLUDE_SMALL_MATCHES => '8',
        ], $values);
    }

    /**
     * @return list<string>
     */
    private function warnings(): array
    {
        return (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace('warning')->getCurrentMessages();
    }

    // ------------------------------------------------------------------
    // Form
    // ------------------------------------------------------------------

    public function testTheSectionsOfTheFormAreTheDeclaredOnesInTheSameOrder(): void
    {
        $form = $this->settingsForm();

        self::assertSame(array_keys(Episciences_Review::SETTINGS_FORM_SECTIONS), array_keys($form->getDisplayGroups()));

        foreach (Episciences_Review::SETTINGS_FORM_SECTIONS as $id => $section) {
            self::assertSame($section['elements'], array_keys($form->getDisplayGroup($id)->getElements()), $id);
            self::assertSame($section['legend'], $form->getDisplayGroup($id)->getLegend());
        }
    }

    /**
     * Every setting of the form is shown in a section: none is left out of the page.
     */
    public function testEverySettingOfTheFormIsInASection(): void
    {
        $form = $this->settingsForm();
        $inSections = array_merge(...array_column(Episciences_Review::SETTINGS_FORM_SECTIONS, 'elements'));
        $settingNames = array_keys(array_filter(
            $form->getElements(),
            static fn(Zend_Form_Element $element): bool => !$element->getIgnore()
        ));

        self::assertSame([], array_values(array_diff($settingNames, $inSections)));
        self::assertSame(count($inSections), count(array_unique($inSections)), 'a setting is in a single section');
    }

    public function testTheLicensesAndTheDoiSettingsHaveTheirOwnPage(): void
    {
        $form = $this->settingsForm();

        self::assertNull($form->getElement(Episciences_Review::SETTING_LICENSE_DEFAULT));
        self::assertNull($form->getElement(Episciences_Review::SETTING_LICENSES_ALLOWED));
        self::assertNull($form->getElement(Episciences_Review_DoiSettings::SETTING_DOI_PREFIX));
        self::assertNull($form->getElement(Episciences_Review_DoiSettings::SETTING_DOI_FORMAT));
    }

    public function testTheCodeShownInTheEmailsIsAContactSetting(): void
    {
        $form = $this->settingsForm();

        self::assertArrayHasKey(Episciences_Review::SETTING_MAIL_DISPLAY_CODE, $form->getDisplayGroup('contacts')->getElements());
    }

    /**
     * @dataProvider issnProvider
     */
    public function testIssnFormat(string $issn, bool $valid): void
    {
        $element = $this->settingsForm()->getElement(Episciences_Review::SETTING_ISSN);

        self::assertSame($valid, $element->isValid($issn));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function issnProvider(): array
    {
        return [
            'digits' => ['1234-5678', true],
            'final X' => ['2105-570X', true],
            'final lowercase x' => ['2105-570x', true],
            'surrounding spaces' => [' 1234-5678 ', true],
            'without hyphen' => ['12345678', false],
            'space instead of hyphen' => ['1234 5678', false],
            'letters' => ['ABCD-EFGH', false],
        ];
    }

    /**
     * @dataProvider requiredReviewersProvider
     */
    public function testRequiredReviewersIsANumber(string $value, bool $valid): void
    {
        $element = $this->settingsForm()->getElement(Episciences_Review::SETTING_REQUIRED_REVIEWERS);

        self::assertSame($valid, $element->isValid($value));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function requiredReviewersProvider(): array
    {
        return [
            'none' => ['0', true],
            'two' => ['2', true],
            'negative' => ['-1', false],
            'text' => ['two', false],
            'decimal' => ['1.5', false],
        ];
    }

    /**
     * The three settings forms warn about unsaved changes (public/js/review/settings.js)
     */
    public function testTheSettingsFormsWarnAboutUnsavedChanges(): void
    {
        $this->givenJournal();
        $journal = $this->journal();

        foreach ([
            $journal->settingsForm(),
            $journal->licensesSettingsForm(),
            \Episciences_Review_DoiSettingsManager::getSettingsForm(),
        ] as $form) {
            self::assertSame('1', $form->getAttrib('data-unsaved-warning'), (string)$form->getAttrib('id'));
        }
    }

    public function testDependentSettingsNameTheSettingTheyDependOn(): void
    {
        $form = $this->settingsForm();

        self::assertSame(
            Episciences_Review::SETTING_CAN_PICK_EDITOR,
            $form->getElement(Episciences_Review::SETTING_DO_NOT_ALLOW_EDITOR_IN_CHIEF_SELECTION)->getAttrib('data-depends-on')
        );
        self::assertSame(
            Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED,
            $form->getElement(Episciences_Review::SETTING_SYSTEM_COI_COMMENTS_TO_EDITORS_ENABLED)->getAttrib('data-depends-on')
        );
    }

    // ------------------------------------------------------------------
    // Action
    // ------------------------------------------------------------------

    /**
     * Settings written by the last save.
     * @return array<string, string>
     */
    private function written(): array
    {
        return WrittenReviewSettings::from($this->db);
    }

    /**
     * Saves the settings with a valid post: the save succeeds and the page is reloaded.
     * @param array<string, mixed> $values
     * @return array<string, string> written settings
     */
    private function save(array $values = [], string $controller = ReviewController::class): array
    {
        $result = $this->dispatch($controller, 'settings', $this->postRequest($this->validPost($values), true));

        self::assertSame([], $this->warnings(), 'the form is valid');
        self::assertSame(
            ['<strong>Les modifications ont bien été enregistrées.</strong>'],
            (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace('success')->getCurrentMessages()
        );
        self::assertNotNull($result->redirectUrl(), 'the page is reloaded');

        return $this->written();
    }

    /**
     * Unchecked groups of checkboxes are not posted: they are stored as empty lists, as the checked ones are stored as lists.
     */
    public function testUncheckedGroupsOfCheckboxesAreEmptyLists(): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_SYSTEM_NOTIFICATIONS => json_encode([Episciences_Review::SETTING_SYSTEM_CAN_NOTIFY_SECRETARIES]),
        ]);

        $written = $this->save();

        foreach (ReviewController::MULTI_CHECKBOX_SETTINGS as $setting) {
            self::assertSame('[]', $written[$setting] ?? null, $setting);
        }
    }

    public function testCheckedGroupsOfCheckboxesAreLists(): void
    {
        $this->givenJournal();

        $written = $this->save([
            Episciences_Review::SETTING_SYSTEM_NOTIFICATIONS => [Episciences_Review::SETTING_SYSTEM_CAN_NOTIFY_CHIEF_EDITORS],
        ]);

        self::assertSame(
            json_encode([Episciences_Review::SETTING_SYSTEM_CAN_NOTIFY_CHIEF_EDITORS]),
            $written[Episciences_Review::SETTING_SYSTEM_NOTIFICATIONS] ?? null
        );
    }

    public function testUncheckedCheckboxesAreDisabled(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);

        $written = $this->save();

        self::assertSame('0', $written[Episciences_Review::SETTING_ENCAPSULATE_EDITORS] ?? null);
    }

    public function testCheckedCheckboxesAreEnabled(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '0']);

        $written = $this->save([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);

        self::assertSame('1', $written[Episciences_Review::SETTING_ENCAPSULATE_EDITORS] ?? null);
    }

    public function testAnInvalidIssnIsNotSaved(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_ISSN => '1234-5678']);

        $this->dispatch(ReviewController::class, 'settings', $this->postRequest($this->validPost([
            Episciences_Review::SETTING_ISSN => '12345678',
        ]), true));

        self::assertNotSame([], $this->warnings(), 'the form has errors');
        self::assertSame([], $this->written());
    }

    /**
     * After a refused save, the form shows the refused values and gives the saved ones, field by field
     * as the form shows them, which the unsaved changes warning compares the form with.
     */
    public function testARefusedSaveKeepsTheRefusedValuesAndGivesTheSavedOnes(): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_ISSN => '1234-5678',
            Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1',
            Episciences_Review::SETTING_RATING_DEADLINE => '3 week',
            Episciences_Review::SETTING_SYSTEM_NOTIFICATIONS => json_encode([Episciences_Review::SETTING_SYSTEM_CAN_NOTIFY_SECRETARIES]),
        ]);

        $result = $this->dispatch(ReviewController::class, 'settings', $this->postRequest($this->validPost([
            Episciences_Review::SETTING_ISSN => '12345678',
        ]), true));

        $form = $result->view?->form;
        self::assertInstanceOf(Zend_Form::class, $form);
        self::assertSame([], $this->written(), 'nothing is saved');
        self::assertSame('12345678', $form->getValue(Episciences_Review::SETTING_ISSN));

        $saved = json_decode((string)$form->getAttrib(SavedValues::ATTRIBUTE), true);
        self::assertIsArray($saved);
        self::assertSame('1234-5678', $saved[Episciences_Review::SETTING_ISSN] ?? null);
        self::assertSame('1', $saved[Episciences_Review::SETTING_ENCAPSULATE_EDITORS] ?? null);
        self::assertSame([Episciences_Review::SETTING_SYSTEM_CAN_NOTIFY_SECRETARIES], $saved[Episciences_Review::SETTING_SYSTEM_NOTIFICATIONS] ?? null);
        // a deadline is a number and a unit; a deadline never saved is the default one
        self::assertSame('3', $saved[Episciences_Review::SETTING_RATING_DEADLINE] ?? null);
        self::assertSame('week', $saved[Episciences_Review::SETTING_RATING_DEADLINE_UNIT] ?? null);
        self::assertSame('1', $saved[Episciences_Review::SETTING_INVITATION_DEADLINE] ?? null);
        self::assertSame('month', $saved[Episciences_Review::SETTING_INVITATION_DEADLINE_UNIT] ?? null);

        // every field shown by the form has its saved value
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $form->setView($view);
        preg_match_all('#<(?:input|select|textarea)\b(?![^>]*type="(?:hidden|submit|button)")[^>]*\bname="([^"]+)"#', $form->render(), $fields);
        $names = array_unique(array_map(static fn(string $name): string => preg_replace('/\[\]$/', '', $name) ?? $name, $fields[1]));
        self::assertContains(Episciences_Review::SETTING_RATING_DEADLINE_UNIT, $names);
        self::assertContains(Episciences_Review::SETTING_SYSTEM_NOTIFICATIONS, $names);
        self::assertSame([], array_values(array_diff($names, array_keys($saved))), 'fields without saved value');
    }

    public function testTheFormShownWithTheSavedValuesDoesNotGiveThemAgain(): void
    {
        $this->givenJournal();

        $form = $this->dispatch(ReviewController::class, 'settings', $this->getRequest())->view?->form;

        self::assertInstanceOf(Zend_Form::class, $form);
        self::assertNull($form->getAttrib(SavedValues::ATTRIBUTE));
    }

    /**
     * The licenses have their own page: saving the settings does not write them, and keeps the DOI settings.
     */
    public function testSavingTheSettingsDoesNotWriteTheLicenses(): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_LICENSE_DEFAULT => self::LICENSE,
            Episciences_Review::SETTING_LICENSES_ALLOWED => json_encode([self::LICENSE]),
            Episciences_Review_DoiSettings::SETTING_DOI_PREFIX => self::DOI_PREFIX,
        ]);

        $written = $this->save([
            Episciences_Review::SETTING_LICENSE_DEFAULT => 'MIT',
            Episciences_Review::SETTING_LICENSES_ALLOWED => ['MIT'],
        ]);

        self::assertArrayNotHasKey(Episciences_Review::SETTING_LICENSE_DEFAULT, $written);
        self::assertArrayNotHasKey(Episciences_Review::SETTING_LICENSES_ALLOWED, $written);
        self::assertSame(self::DOI_PREFIX, $written[Episciences_Review_DoiSettings::SETTING_DOI_PREFIX] ?? null);
    }

    // ------------------------------------------------------------------
    // View
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $settings
     */
    private function renderPage(array $settings = [], bool $canEditDoiSettings = false, string $language = 'fr'): string
    {
        $previousTranslate = Zend_Registry::isRegistered('Zend_Translate') ? Zend_Registry::get('Zend_Translate') : null;
        $content = $language === 'en' ? require APPLICATION_PATH . '/languages/en/views.php' : ['x' => 'x'];
        Zend_Registry::set('Zend_Translate', new Zend_Translate(['adapter' => 'array', 'content' => $content, 'locale' => $language]));

        try {
            $this->givenJournal($settings);
            $journal = $this->journal();
            $form = $journal->settingsForm();
            $form->setDefaults($journal->getSettings());
            FieldDescriptions::link($form);

            $view = new Zend_View();
            $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
            $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
            $form->setView($view);
            $view->form = $form;
            $view->sections = Episciences_Review::SETTINGS_FORM_SECTIONS;
            $view->canEditDoiSettings = $canEditDoiSettings;

            return $view->render('review/settings.phtml');
        } finally {
            if ($previousTranslate !== null) {
                Zend_Registry::set('Zend_Translate', $previousTranslate);
            } else {
                Zend_Registry::getInstance()->offsetUnset('Zend_Translate');
            }
        }
    }

    /**
     * The page tells which changes apply to the articles in progress and which ones do not
     */
    public function testThePageExplainsWhenAChangeTakesEffect(): void
    {
        $html = $this->renderPage();

        self::assertStringContainsString('<details class="journal-settings-effects">', $html);
        self::assertStringContainsString('y compris ceux en cours ou déjà publiés', $html);
        self::assertStringContainsString('À la prochaine action concernée', $html);
        self::assertStringContainsString('Jamais rétroactivement', $html);
        self::assertStringNotContainsString('elles ne changent pas les articles déjà traités', $html);
    }

    public function testTheTableOfContentsLinksToEverySection(): void
    {
        $html = $this->renderPage();

        foreach (Episciences_Review::SETTINGS_FORM_SECTIONS as $id => $section) {
            self::assertStringContainsString('href="#fieldset-' . $id . '"', $html);
            self::assertStringContainsString('id="fieldset-' . $id . '"', $html);
        }
    }

    /**
     * The licenses, the submission checklist and the DOI settings are only reached by the tabs:
     * the page does not sum them up
     */
    public function testThePageShowsNoSummaryCard(): void
    {
        $html = $this->renderPage([
            Episciences_Review_DoiSettings::SETTING_DOI_PREFIX => self::DOI_PREFIX,
            Episciences_Review::SETTING_LICENSE_DEFAULT => self::LICENSE,
        ], true);

        self::assertStringNotContainsString('journal-settings-card', $html);
        self::assertStringNotContainsString('<code>' . self::DOI_PREFIX . '</code>', $html);
        self::assertStringNotContainsString('<code>' . self::LICENSE . '</code>', $html);
        // the other pages stay one click away, in the tabs
        self::assertSame(['/review/settings', '/review/licenses', '/submissionchecklist', '/doi/settings'], $this->tabUrls($html));
    }

    public function testEveryCheckboxIsInsideItsLabel(): void
    {
        $html = $this->renderPage();

        self::assertMatchesRegularExpression(
            '#<label[^>]*>\s*<input type="hidden" name="encapsulateEditors" value="0"\s*/?>\s*<input type="checkbox" name="encapsulateEditors"#',
            $html
        );
    }

    public function testNoLabelIsNestedInAnotherLabel(): void
    {
        self::assertDoesNotMatchRegularExpression('#<label[^>]*>\s*<label#', $this->renderPage());
    }

    public function testEveryGroupOfCheckboxesIsNamedByItsLabel(): void
    {
        $html = $this->renderPage();

        foreach (ReviewController::MULTI_CHECKBOX_SETTINGS as $setting) {
            $label = $this->settingsForm()->getElement($setting)->getLabel();
            self::assertStringContainsString('role="group" aria-label="' . htmlspecialchars($label, ENT_COMPAT) . '"', $html, $setting);
            self::assertStringNotContainsString('for="' . $setting . '"', $html, $setting);
        }
    }

    public function testTheFieldsInErrorReferToTheirErrorMessages(): void
    {
        $this->givenJournal();

        $result = $this->dispatch(ReviewController::class, 'settings', $this->postRequest($this->validPost([
            Episciences_Review::SETTING_ISSN => '12345678',
            Episciences_Review::SETTING_RATING_DEADLINE => '0',
        ]), true));

        $form = $result->view->form;
        self::assertInstanceOf(Zend_Form::class, $form);
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $form->setView($view);

        foreach ([Episciences_Review::SETTING_ISSN, Episciences_Review::SETTING_RATING_DEADLINE] as $name) {
            $html = $form->getElement($name)->render();
            self::assertMatchesRegularExpression('#aria-describedby="[^"]*\b' . $name . '-errors"#', $html, $name);
            self::assertStringContainsString('aria-invalid="true"', $html, $name);
            self::assertStringContainsString('id="' . $name . '-errors"', $html, $name);
        }
    }

    public function testThePageIsTranslatedIntoEnglish(): void
    {
        $html = $this->renderPage([], false, 'en');

        foreach (['Journal identity', 'Contents', 'When does a change take effect?', 'Never retroactively', 'Conflicts of interest', 'Statistics start date', 'Forward to the reviewers the rejection message sent to the authors'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringNotContainsString('Identité de la revue', $html);
    }

    /**
     * @dataProvider pagesLinkedToTheSettingsProvider
     * @param list<string> $expectedTabs
     */
    public function testThePagesSummedUpShareTheSettingsTabs(string $script, string $activeUrl, array $expectedTabs): void
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->form = '<form></form>';

        $html = $view->render($script);

        self::assertSame($expectedTabs, $this->tabUrls($html));
        self::assertSame([$activeUrl], $this->activeTabUrls($html));
        self::assertLessThan(strpos($html, 'journal-settings-intro'), strpos($html, 'journal-settings-tabs'), 'the tabs come first');
        self::assertStringContainsString('<p class="journal-settings-unsaved alert alert-warning" role="status" hidden>', $html);
        self::assertContains('/js/review/settings.js', $view->jQuery()->getJavascriptFiles());
    }

    public function testTheLicensesPageShowsTheDoiTabToThoseWhoCanEditTheDoiSettings(): void
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->form = '<form></form>';
        $view->canEditDoiSettings = true;

        self::assertSame(['/review/settings', '/review/licenses', '/submissionchecklist', '/doi/settings'], $this->tabUrls($view->render('review/licenses.phtml')));
    }

    public function testTheSettingsPageShowsTheDoiTabOnlyToThoseWhoCanEditTheDoiSettings(): void
    {
        $html = $this->renderPage();
        self::assertSame(['/review/settings', '/review/licenses', '/submissionchecklist'], $this->tabUrls($html));
        self::assertSame(['/review/settings'], $this->activeTabUrls($html));

        self::assertSame(['/review/settings', '/review/licenses', '/submissionchecklist', '/doi/settings'], $this->tabUrls($this->renderPage([], true)));
    }

    /**
     * @return list<string>
     */
    private function tabUrls(string $html): array
    {
        preg_match('#<nav class="journal-settings-tabs".*?</nav>#s', $html, $nav);
        preg_match_all('#<a href="([^"]+)"#', $nav[0] ?? '', $matches);

        return $matches[1];
    }

    /**
     * @return list<string>
     */
    private function activeTabUrls(string $html): array
    {
        preg_match_all('#<li class="active">\s*<a href="([^"]+)" aria-current="page">#', $html, $matches);

        return $matches[1];
    }

    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function pagesLinkedToTheSettingsProvider(): array
    {
        return [
            // the DOI tab is shown to those who can edit the DOI settings, hence always on the DOI page
            'licenses' => ['review/licenses.phtml', '/review/licenses', ['/review/settings', '/review/licenses', '/submissionchecklist']],
            'DOI settings' => ['doi/settings.phtml', '/doi/settings', ['/review/settings', '/review/licenses', '/submissionchecklist', '/doi/settings']],
        ];
    }

    public function testSettingsFormContainsSessionToken(): void
    {
        $form = $this->settingsForm();
        $tokenElement = $form->getElement('csrf_token');

        self::assertNotNull($tokenElement);
        self::assertSame($this->requestToken(), $tokenElement->getValue());
    }

    public function testPostWithoutTokenIsRejectedWithoutSaving(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_ISSN => '1234-5678']);
        $this->requestToken();

        $result = $this->dispatch(
            ReviewController::class,
            'settings',
            $this->postRequest($this->validPost([Episciences_Review::SETTING_ISSN => '2105-570X']), false)
        );

        self::assertNotNull($result->redirectUrl());
        self::assertSame([], $this->written());
        self::assertNotSame(
            [],
            (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace('danger')->getCurrentMessages()
        );
    }

    public function testPostWithInvalidTokenIsRejectedWithoutSaving(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_ISSN => '1234-5678']);
        $this->requestToken();

        $result = $this->dispatch(
            ReviewController::class,
            'settings',
            $this->postRequest(
                $this->validPost([
                    Episciences_Review::SETTING_ISSN => '2105-570X',
                    'csrf_token' => 'invalid-token',
                ]),
                false
            )
        );

        self::assertNotNull($result->redirectUrl());
        self::assertSame([], $this->written());
        self::assertNotSame(
            [],
            (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace('danger')->getCurrentMessages()
        );
    }

    public function testTheSimilarityCheckIsOffByDefaultWithTheRecommendedExclusions(): void
    {
        $form = $this->settingsForm();

        self::assertSame(
            ['0', '1', '1', '1', '8', '0'],
            array_map(static fn(string $name): string => (string)$form->getElement($name)?->getValue(), [
                Episciences_Review::SETTING_TCA_ENABLED,
                Episciences_Review::SETTING_TCA_EXCLUDE_BIBLIOGRAPHY,
                Episciences_Review::SETTING_TCA_EXCLUDE_QUOTES,
                Episciences_Review::SETTING_TCA_EXCLUDE_PREPRINTS,
                Episciences_Review::SETTING_TCA_EXCLUDE_SMALL_MATCHES,
                Episciences_Review::SETTING_TCA_ADD_TO_INDEX,
            ])
        );
    }

    public function testTheSimilarityCheckSettingsAreSaved(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_TCA_ADD_TO_INDEX => '1']);

        $written = $this->save([
            Episciences_Review::SETTING_TCA_ENABLED => '1',
            Episciences_Review::SETTING_TCA_EXCLUDE_BIBLIOGRAPHY => '1',
            Episciences_Review::SETTING_TCA_EXCLUDE_PREPRINTS => '0',
            Episciences_Review::SETTING_TCA_EXCLUDE_SMALL_MATCHES => '12',
        ]);

        self::assertSame('1', $written[Episciences_Review::SETTING_TCA_ENABLED] ?? null);
        self::assertSame('1', $written[Episciences_Review::SETTING_TCA_EXCLUDE_BIBLIOGRAPHY] ?? null);
        self::assertSame('0', $written[Episciences_Review::SETTING_TCA_EXCLUDE_PREPRINTS] ?? null);
        self::assertSame('12', $written[Episciences_Review::SETTING_TCA_EXCLUDE_SMALL_MATCHES] ?? null);
        self::assertSame('0', $written[Episciences_Review::SETTING_TCA_ADD_TO_INDEX] ?? null, 'unchecked: switched off');
        self::assertSame('0', $written[Episciences_Review::SETTING_TCA_EXCLUDE_QUOTES] ?? null, 'unchecked: switched off');
    }

    /**
     * Without Turnitin configuration the section is not in the form: its checkboxes are not posted, and must not be
     * taken as unchecked.
     */
    public function testWithoutTurnitinConfigurationSavingStoresNoSimilarityCheckSetting(): void
    {
        $this->givenJournal([]);

        $written = $this->save([], UnconfiguredTcaReviewController::class);

        self::assertSame([], array_intersect_key($written, array_flip(JournalSettings::NAMES)));
    }

    public function testWithoutTurnitinConfigurationSavingKeepsTheSimilarityCheckSettings(): void
    {
        $saved = [
            Episciences_Review::SETTING_TCA_ENABLED => '1',
            Episciences_Review::SETTING_TCA_EXCLUDE_PREPRINTS => '1',
            Episciences_Review::SETTING_TCA_EXCLUDE_QUOTES => '0',
            Episciences_Review::SETTING_TCA_EXCLUDE_SMALL_MATCHES => '12',
        ];
        $this->givenJournal($saved);

        $written = $this->save([], UnconfiguredTcaReviewController::class);

        $kept = array_intersect_key($written, $saved);
        ksort($kept);
        ksort($saved);
        self::assertSame($saved, $kept);
        self::assertArrayNotHasKey(Episciences_Review::SETTING_TCA_ADD_TO_INDEX, $written, 'never saved: nothing written');
    }

    public function testSavingAnotherPageNeverStoresEmptySimilarityCheckSettings(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_TCA_EXCLUDE_QUOTES => '0']);
        $journal = $this->journal();

        $journal->save();

        $written = $this->written();
        self::assertSame('0', $written[Episciences_Review::SETTING_TCA_EXCLUDE_QUOTES] ?? null, 'a saved value is written again');
        self::assertArrayNotHasKey(Episciences_Review::SETTING_TCA_EXCLUDE_PREPRINTS, $written, 'never saved: nothing written');
    }

    public function testThePageShowsTheDefaultsOfSettingsSavedEmptyByAnotherPage(): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_TCA_EXCLUDE_PREPRINTS => '',
            Episciences_Review::SETTING_TCA_EXCLUDE_SMALL_MATCHES => '',
            Episciences_Review::SETTING_TCA_EXCLUDE_QUOTES => '0',
        ]);

        $form = $this->dispatch(ReviewController::class, 'settings', $this->getRequest())->view?->form;

        self::assertInstanceOf(Zend_Form::class, $form);
        self::assertSame('1', (string)$form->getElement(Episciences_Review::SETTING_TCA_EXCLUDE_PREPRINTS)?->getValue());
        self::assertSame('8', (string)$form->getElement(Episciences_Review::SETTING_TCA_EXCLUDE_SMALL_MATCHES)?->getValue());
        self::assertSame('0', (string)$form->getElement(Episciences_Review::SETTING_TCA_EXCLUDE_QUOTES)?->getValue(), 'switched off: kept');
    }

    /**
     * @dataProvider smallMatchesProvider
     */
    public function testTheSmallMatchesThresholdIsANumberOfWords(string $value, bool $valid): void
    {
        $element = $this->settingsForm()->getElement(Episciences_Review::SETTING_TCA_EXCLUDE_SMALL_MATCHES);

        self::assertNotNull($element);
        self::assertSame($valid, $element->isValid($value));
    }

    /** @return array<string, array{string, bool}> */
    public static function smallMatchesProvider(): array
    {
        return [
            'none' => ['0', true],
            'default' => ['8', true],
            'upper bound' => ['1000', true],
            'too large' => ['1001', false],
            'negative' => ['-1', false],
            'not a number' => ['eight', false],
            'empty' => ['', false],
        ];
    }

    public function testTheExclusionsTheLicenseDoesNotCoverAreDisabled(): void
    {
        $this->givenJournal();
        $features = FeaturesEnabled::fromPayload(new Payload([
            'similarity' => ['view_settings' => ['exclude_bibliography' => true, 'exclude_quotes' => false, 'exclude_preprints' => true]],
        ]));

        $form = $this->journal()->addSimilarityCheckForm(new Ccsd_Form(), $features);

        foreach ([Episciences_Review::SETTING_TCA_EXCLUDE_QUOTES, Episciences_Review::SETTING_TCA_EXCLUDE_SMALL_MATCHES] as $unlicensed) {
            $element = $form->getElement($unlicensed);
            self::assertNotNull($element, $unlicensed);
            self::assertTrue((bool)$element->getAttrib('disabled'), $unlicensed);
            self::assertSame('Option non couverte par la licence Turnitin de la plateforme.', $element->getDescription());
        }
        self::assertNull($form->getElement(Episciences_Review::SETTING_TCA_EXCLUDE_PREPRINTS)?->getAttrib('disabled'));
        self::assertStringNotContainsString('licence Turnitin', (string)$form->getElement(Episciences_Review::SETTING_TCA_ENABLED)?->getDescription());
    }

    public function testAnUnknownLicenseLeavesEveryOptionSelectableAndSaysSo(): void
    {
        $this->givenJournal();

        $form = $this->journal()->addSimilarityCheckForm(new Ccsd_Form(), null);

        self::assertNull($form->getElement(Episciences_Review::SETTING_TCA_EXCLUDE_QUOTES)?->getAttrib('disabled'));
        self::assertStringContainsString("La licence Turnitin n'a pas pu être vérifiée", (string)$form->getElement(Episciences_Review::SETTING_TCA_ENABLED)?->getDescription());
    }

    public function testTheSimilarityCheckSectionIsTranslated(): void
    {
        $html = $this->renderPage([], false, 'en');

        self::assertStringContainsString('Turnitin similarity check', $html);
        self::assertStringContainsString('Enable the Turnitin similarity check for this journal', $html);
        self::assertStringContainsString('Plagiarism check of the manuscripts by Turnitin', $html);
        self::assertStringContainsString('Each check is billed', $html);
        self::assertStringContainsString('Recommended for an overlay journal', $html);
        self::assertStringContainsString('data-depends-on="' . Episciences_Review::SETTING_TCA_ENABLED . '"', $html);
    }
}
