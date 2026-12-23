<?php

declare(strict_types=1);

namespace unit\library\Episciences;

use Ccsd_DOMDocument;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences_Csrf_Helper;
use Episciences_Paper;
use Episciences_User;
use PHPUnit\Framework\TestCase;
use XSLTProcessor;
use Zend_Auth;
use Zend_Auth_Storage_Interface;
use Zend_Auth_Storage_NonPersistent;
use Zend_Registry;
use Zend_Translate;

/**
 * On the full paper page, the author of a submission that has not been handled yet
 * can delete it: the button opens a confirmation dialog, whose form posts the session
 * request token.
 */
final class PaperXslRemoveSubmissionTest extends TestCase
{
    private const AUTHOR_UID = 100;
    private const OTHER_UID = 7;

    private const OWN_SUBMISSION = [
        'status' => Episciences_Paper::STATUS_SUBMITTED,
        'uid' => self::AUTHOR_UID,
        'hasOtherVersions' => 0,
    ];

    /** French source strings of the dialog, which need an English translation */
    private const DIALOG_STRINGS = [
        'Supprimer la soumission',
        'Voulez-vous vraiment supprimer cette soumission ?',
        'Cette action est irréversible.',
        'La revue ne traitera plus cet article, et les relecteurs et rédacteurs qui y sont assignés en seront retirés.',
        'Annuler',
        'Fermer',
        'Supprimer définitivement',
    ];

    /** @var array<string, mixed> registry entries present before the test */
    private array $previousRegistry = [];

    private ?Zend_Auth_Storage_Interface $previousAuthStorage = null;

    protected function setUp(): void
    {
        $auth = Zend_Auth::getInstance();
        $this->previousAuthStorage = $auth->getStorage();
        $auth->setStorage(new Zend_Auth_Storage_NonPersistent());
        $auth->getStorage()->write(new Episciences_User(['UID' => self::AUTHOR_UID]));

        $this->previousRegistry = [];

        foreach (['Zend_Translate', 'lang'] as $key) {
            if (Zend_Registry::isRegistered($key)) {
                $this->previousRegistry[$key] = Zend_Registry::get($key);
            }
        }

        Zend_Registry::set('lang', 'en');
        Zend_Registry::set('Zend_Translate', new Zend_Translate([
            'adapter' => 'array',
            'content' => require APPLICATION_PATH . '/languages/en/views.php',
            'locale' => 'en',
            'disableNotices' => true,
        ]));
    }

    protected function tearDown(): void
    {
        if ($this->previousAuthStorage !== null) {
            Zend_Auth::getInstance()->setStorage($this->previousAuthStorage);
        }

        foreach (['Zend_Translate', 'lang'] as $key) {
            if (array_key_exists($key, $this->previousRegistry)) {
                Zend_Registry::set($key, $this->previousRegistry[$key]);
            } elseif (Zend_Registry::isRegistered($key)) {
                Zend_Registry::getInstance()->offsetUnset($key);
            }
        }
    }

    public function testButtonOpensTheConfirmationDialog(): void
    {
        $xpath = $this->xpath($this->render(self::OWN_SUBMISSION));

        $button = $xpath->query('//button[@id="remove-submission-button"]')->item(0);
        self::assertInstanceOf(DOMElement::class, $button);
        self::assertSame('button', $button->getAttribute('type'), 'the button itself deletes nothing');
        self::assertSame('modal', $button->getAttribute('data-toggle'));
        self::assertSame('#remove-submission-modal', $button->getAttribute('data-target'));
        self::assertStringContainsString('Delete the submission', $button->textContent);

        self::assertSame(1, $xpath->query('//div[@id="remove-submission-modal"][contains(@class, "modal")]')->length);
    }

    public function testButtonIsShownWhenZerosAreWrittenInTheXml(): void
    {
        $episciences = '<status>0</status><uid>' . self::AUTHOR_UID . '</uid><hasOtherVersions>0</hasOtherVersions>';
        $xpath = $this->xpath($this->transform($this->record($episciences)));

        self::assertSame(1, $xpath->query('//button[@id="remove-submission-button"]')->length);
    }

    public function testDialogNamesThePaperAndTheConsequences(): void
    {
        $xpath = $this->xpath($this->render(self::OWN_SUBMISSION));
        $dialog = $xpath->query('//div[@id="remove-submission-modal"]')->item(0);

        self::assertInstanceOf(DOMElement::class, $dialog);
        self::assertSame('remove-submission-modal-title', $dialog->getAttribute('aria-labelledby'));
        self::assertStringContainsString('Delete the submission', $this->text($xpath, '//*[@id="remove-submission-modal-title"]'));

        $description = $this->text($xpath, '//*[@id="remove-submission-modal-description"]');
        self::assertStringContainsString('Do you really want to delete this submission?', $description);
        self::assertStringContainsString('A paper title', $description);
        self::assertStringContainsString('This action cannot be undone.', $description);
        self::assertStringContainsString('will be removed from it', $description);

        $cancel = $xpath->query('//*[@id="remove-submission-modal"]//button[@data-dismiss="modal"][not(@aria-label)]')->item(0);
        self::assertInstanceOf(DOMElement::class, $cancel);
        self::assertSame('Cancel', trim($cancel->textContent));
    }

    public function testIconsAreHiddenFromAssistiveTechnologies(): void
    {
        $xpath = $this->xpath($this->render(self::OWN_SUBMISSION));
        $icons = '//*[@id="remove-submission-button" or @id="remove-submission-modal"]//span[contains(@class, "glyphicon")]';

        self::assertSame(3.0, $xpath->evaluate('count(' . $icons . ')'));
        self::assertSame(0.0, $xpath->evaluate('count(' . $icons . '[not(@aria-hidden="true")])'));
    }

    public function testWarningIsOnlyReadAsTheDescriptionOfTheDialog(): void
    {
        $xpath = $this->xpath($this->render(self::OWN_SUBMISSION));

        self::assertSame(
            1.0,
            $xpath->evaluate('count(//*[@id="remove-submission-modal-description"]//*[contains(@class, "alert-warning")])')
        );
        self::assertSame(0.0, $xpath->evaluate('count(//*[@id="remove-submission-modal"]//*[@role="alert"])'));
    }

    public function testDialogTitleDoesNotSkipAHeadingLevel(): void
    {
        $xpath = $this->xpath($this->render(self::OWN_SUBMISSION));

        self::assertSame('h2', $xpath->evaluate('name(//*[@id="remove-submission-modal-title"])'));
    }

    public function testDialogFormPostsTheRequestToken(): void
    {
        $xpath = $this->xpath($this->render(self::OWN_SUBMISSION));
        $form = $xpath->query('//*[@id="remove-submission-modal"]//form[@id="remove-submission"]')->item(0);

        self::assertInstanceOf(DOMElement::class, $form);
        self::assertSame('/dev/paper/remove/id/42', $form->getAttribute('action'));
        self::assertSame('post', $form->getAttribute('method'));

        $token = $xpath->query('.//input[@type="hidden"][@name="csrf_token"]', $form)->item(0);
        self::assertInstanceOf(DOMElement::class, $token);
        self::assertSame(Episciences_Csrf_Helper::getSessionToken(), $token->getAttribute('value'));

        $submit = $xpath->query('.//button[@type="submit"]', $form)->item(0);
        self::assertInstanceOf(DOMElement::class, $submit);
        self::assertSame('Delete permanently', trim($submit->textContent));
    }

    public function testDialogStringsAreTranslatedInEnglish(): void
    {
        $translations = require APPLICATION_PATH . '/languages/en/views.php';

        foreach (self::DIALOG_STRINGS as $string) {
            self::assertArrayHasKey($string, $translations);
        }
    }

    /**
     * @return array<string, array{array<string, int>}>
     */
    public static function otherRecordsProvider(): array
    {
        return [
            'paper with other versions' => [['hasOtherVersions' => 1] + self::OWN_SUBMISSION],
            'paper of another user' => [['uid' => self::OTHER_UID] + self::OWN_SUBMISSION],
            'paper already handled' => [['status' => Episciences_Paper::STATUS_ACCEPTED] + self::OWN_SUBMISSION],
        ];
    }

    /**
     * @param array<string, int> $episciences
     * @dataProvider otherRecordsProvider
     */
    public function testNeitherButtonNorDialogForOtherRecords(array $episciences): void
    {
        $xpath = $this->xpath($this->render($episciences));

        self::assertSame(0, $xpath->query('//*[@id="remove-submission-button"]')->length);
        self::assertSame(0, $xpath->query('//*[@id="remove-submission-modal"]')->length);
    }

    /**
     * Render the page with the values written as Episciences_Paper::updateXml() does: by Ccsd_DOMDocument,
     * which writes 0 as an empty element
     * @param array<string, int> $episciences
     */
    private function render(array $episciences): string
    {
        $record = new Ccsd_DOMDocument();
        $record->loadXML((string)$this->record('')->saveXML());
        $node = $record->getElementsByTagName('episciences')->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        foreach ($episciences as $name => $value) {
            $element = $record->createElement($name, (string)$value);
            self::assertInstanceOf(DOMElement::class, $element);
            $node->appendChild($element);
        }

        return $this->transform($record);
    }

    private function record(string $episciences): DOMDocument
    {
        $record = new DOMDocument();
        $record->loadXML(
            '<record><episciences><id>42</id><prefixUrl>/dev/</prefixUrl>' . $episciences . '</episciences><metadata>'
            . '<oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . '<dc:title xml:lang="en">A paper title</dc:title>'
            . '</oai_dc:dc></metadata></record>'
        );

        return $record;
    }

    private function transform(DOMDocument $record): string
    {
        $xsl = new DOMDocument();
        $xsl->load(APPLICATION_PATH . '/../public/xsl/full_paper.xsl');

        $processor = new XSLTProcessor();
        $processor->registerPHPFunctions();
        $processor->importStylesheet($xsl);

        return (string)$processor->transformToXml($record);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);

        return new DOMXPath($document);
    }

    private function text(DOMXPath $xpath, string $query): string
    {
        $node = $xpath->query($query)->item(0);
        self::assertNotNull($node, $query . ' is rendered');

        return preg_replace('/\s+/', ' ', (string)$node->textContent);
    }
}
