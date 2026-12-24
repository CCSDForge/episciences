<?php

declare(strict_types=1);

namespace unit\library\Episciences\Mail;

use Episciences\Mail\RefusalType;
use Episciences\Mail\TemplateVariantManager;
use Episciences_Mail_Template;
use Episciences_Tools;
use FilesystemIterator;
use InvalidArgumentException;
use OverflowException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use unit\modules\support\RecordingDbAdapter;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;
use Zend_Locale;
use Zend_Registry;

require_once __DIR__ . '/JournalFolderTemplate.php';
require_once dirname(__DIR__, 3) . '/modules/support/ArrayStatement.php';
require_once dirname(__DIR__, 3) . '/modules/support/RecordingDbAdapter.php';

/**
 * Variants of a template: lookup limited to the journal, creation (row and files), and files of a deleted template.
 */
final class TemplateVariantManagerTest extends TestCase
{
    private const int PARENT_ID = 60;
    private const int JOURNAL_ID = 3;

    private RecordingDbAdapter $db;

    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;

    private string $folder = '';

    protected function setUp(): void
    {
        if (!Zend_Registry::isRegistered('Zend_Locale')) {
            Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        }
        if (!Zend_Registry::isRegistered('languages')) {
            Zend_Registry::set('languages', ['en', 'fr']);
        }

        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->db = new RecordingDbAdapter();
        Zend_Db_Table_Abstract::setDefaultAdapter($this->db);

        // build/ of the project: ignored by git, and writable by the test user (see make test-php)
        $this->folder = dirname(__DIR__, 5) . '/build/phpunit-template-variants-' . bin2hex(random_bytes(6)) . '/';
        self::assertTrue(mkdir($this->folder, 0777, true), 'temporary folder created');
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);

        if (!is_dir($this->folder)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            /** @var \SplFileInfo $entry */
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->folder);
    }

    private function template(string $key = 'paper_refused', ?int $parentId = null): JournalFolderTemplate
    {
        $template = new JournalFolderTemplate();
        $template->journalFolder = $this->folder;
        $template->setId(self::PARENT_ID)->setParentid($parentId)->setKey($key)->setType('paper_final_decision');

        return $template;
    }

    /**
     * @return array{name: array<string, string>, subject: array<string, string>, body: array<string, string>}
     */
    private static function texts(): array
    {
        return [
            'name' => ['en' => 'Out of scope', 'fr' => 'Hors périmètre'],
            'subject' => ['en' => 'Your article', 'fr' => 'Votre article'],
            'body' => ['en' => '<p>Dear author</p>', 'fr' => '<p>Bonjour</p>'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function variantRow(int $id): array
    {
        return [
            'ID' => $id, 'PARENTID' => self::PARENT_ID, 'IS_VARIANT' => 1, 'RVID' => self::JOURNAL_ID, 'RVCODE' => 'journal',
            'KEY' => 'custom_paper_refused_v' . $id, 'TYPE' => 'paper_final_decision', 'REFUSAL_TYPE' => 'desk_reject', 'POSITION' => null,
        ];
    }

    /**
     * @param array<string, string> $texts
     */
    private function givenTranslations(string $lang, array $texts): void
    {
        Episciences_Tools::writeTranslations([$lang => $texts], $this->folder, 'mails.php');
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function translations(): array
    {
        return Episciences_Tools::getTranslations($this->folder, 'mails.php');
    }

    public function testVariantsAreLimitedToTheJournalAndToTheDefaultTemplate(): void
    {
        $this->db->respondTo('/MAIL_TEMPLATE/', [self::variantRow(41), self::variantRow(42)]);

        $variants = (new TemplateVariantManager($this->db))->findForJournal('paper_refused', self::JOURNAL_ID);

        self::assertSame([41, 42], array_map(static fn(Episciences_Mail_Template $variant): int => (int)$variant->getId(), $variants));
        self::assertTrue($variants[0]->isVariant());
        self::assertSame(RefusalType::DeskReject, $variants[0]->getRefusalType());
        $sql = $this->db->selects()[0];
        self::assertStringContainsString('variant.RVID = 3', $sql);
        self::assertStringContainsString('variant.IS_VARIANT = 1', $sql);
        self::assertStringContainsString("parent.`KEY` = 'paper_refused'", $sql);
        self::assertStringContainsString('parent.RVID IS NULL', $sql);
    }

    public function testVariantOfAnotherJournalIsNotFound(): void
    {
        self::assertNull((new TemplateVariantManager($this->db))->findOneForJournal(42, 'paper_refused', self::JOURNAL_ID));

        $sql = $this->db->selects()[0];
        self::assertStringContainsString('variant.ID = 42', $sql);
        self::assertStringContainsString('variant.RVID = 3', $sql);
    }

    public function testCreationWritesTheRowThenTheTextsBeforeTheCommit(): void
    {
        $this->givenTranslations('en', ['custom_paper_accepted_tpl_name' => 'Accepted']);

        $variant = (new TemplateVariantManager($this->db))
            ->create($this->template(), self::JOURNAL_ID, 'journal', RefusalType::DeskReject, self::texts());

        self::assertSame('custom_paper_refused_v1', $variant->getKey());
        self::assertSame([
            'PARENTID' => self::PARENT_ID,
            'IS_VARIANT' => 1,
            'RVID' => self::JOURNAL_ID,
            'RVCODE' => 'journal',
            'KEY' => 'custom_paper_refused_v0',
            'TYPE' => 'paper_final_decision',
            'REFUSAL_TYPE' => 'desk_reject',
        ], $this->db->inserts()[0]['values']);
        self::assertSame(['KEY' => 'custom_paper_refused_v1'], $this->db->updates()[0]['values']);
        self::assertSame(['begin', 'commit'], $this->db->transactions());
        self::assertStringContainsString('FOR UPDATE', $this->db->selects()[0], 'simultaneous creations wait for each other');

        $translations = $this->translations();
        self::assertSame('Out of scope', $translations['en']['custom_paper_refused_v1_tpl_name']);
        self::assertSame('Votre article', $translations['fr']['custom_paper_refused_v1_mail_subject']);
        self::assertSame('Accepted', $translations['en']['custom_paper_accepted_tpl_name'], 'the other templates are kept');
        self::assertStringEqualsFile($this->folder . 'fr/emails/custom_paper_refused_v1.phtml', '<p>Bonjour</p>');
    }

    public function testCreationIsRefusedAboveTheLimit(): void
    {
        $this->db->respondTo('/IS_VARIANT/', array_map(self::variantRow(...), range(1, TemplateVariantManager::MAX_VARIANTS)));

        try {
            (new TemplateVariantManager($this->db))->create($this->template(), self::JOURNAL_ID, 'journal', RefusalType::Other, self::texts());
            self::fail('the limit is reached');
        } catch (OverflowException) {
            self::assertSame(['begin', 'rollback'], $this->db->transactions());
            self::assertSame([], $this->db->inserts());
            self::assertSame([], $this->translations());
        }
    }

    public function testCreationIsCancelledWhenAFileCannotBeWritten(): void
    {
        $this->givenTranslations('en', ['custom_paper_accepted_tpl_name' => 'Accepted']);
        mkdir($this->folder . 'fr');
        // A file where the folder of the mails is expected
        file_put_contents($this->folder . 'fr/emails', '');
        set_error_handler(static fn(): bool => true);

        try {
            (new TemplateVariantManager($this->db))->create($this->template(), self::JOURNAL_ID, 'journal', RefusalType::Other, self::texts());
            self::fail('the French text cannot be written');
        } catch (RuntimeException) {
            self::assertSame(['begin', 'rollback'], $this->db->transactions());
            self::assertSame(['custom_paper_accepted_tpl_name' => 'Accepted'], $this->translations()['en']);
            self::assertFileDoesNotExist($this->folder . 'en/emails/custom_paper_refused_v1.phtml');
        } finally {
            restore_error_handler();
        }
    }

    public function testOnlyTheDefaultRefusalTemplateHasVariants(): void
    {
        self::assertTrue(TemplateVariantManager::acceptsVariants($this->template()));
        self::assertFalse(TemplateVariantManager::acceptsVariants($this->template('paper_accepted')));
        self::assertFalse(TemplateVariantManager::acceptsVariants($this->template('custom_paper_refused', self::PARENT_ID)));

        $this->expectException(InvalidArgumentException::class);
        (new TemplateVariantManager($this->db))->create($this->template('paper_accepted'), self::JOURNAL_ID, 'journal', RefusalType::Other, self::texts());
    }

    public function testDeletionOnlyRemovesTheTextsOfTheTemplate(): void
    {
        $keys = ['custom_paper_refused', 'custom_paper_refused_v1', 'custom_paper_refused_v10', 'custom_paper_refused_editors_copy'];
        $texts = [];
        mkdir($this->folder . 'en/emails', 0777, true);
        foreach ($keys as $key) {
            $texts[$key . '_tpl_name'] = 'Name';
            $texts[$key . '_mail_subject'] = 'Subject';
            file_put_contents($this->folder . 'en/emails/' . $key . '.phtml', 'Body');
        }
        $this->givenTranslations('en', $texts);

        self::assertTrue($this->template('custom_paper_refused_v1', self::PARENT_ID)->delete());

        unset($texts['custom_paper_refused_v1_tpl_name'], $texts['custom_paper_refused_v1_mail_subject']);
        ksort($texts);
        $kept = $this->translations()['en'];
        ksort($kept);
        self::assertSame($texts, $kept);
        self::assertFileDoesNotExist($this->folder . 'en/emails/custom_paper_refused_v1.phtml');
        self::assertFileExists($this->folder . 'en/emails/custom_paper_refused_v10.phtml');
        self::assertFileExists($this->folder . 'en/emails/custom_paper_refused.phtml');
        self::assertFileExists($this->folder . 'en/emails/custom_paper_refused_editors_copy.phtml');
    }

    public function testSavingADefaultTemplateCreatesItsCustomisedVersion(): void
    {
        $template = $this->template()->setRvid(self::JOURNAL_ID)->setRvcode('journal');
        $template->setOptions(self::texts());

        self::assertTrue($template->save());

        self::assertSame([
            'PARENTID' => self::PARENT_ID,
            'RVID' => self::JOURNAL_ID,
            'RVCODE' => 'journal',
            'KEY' => 'custom_paper_refused',
            'TYPE' => 'paper_final_decision',
        ], $this->db->inserts()[0]['values']);
        self::assertStringEqualsFile($this->folder . 'en/emails/custom_paper_refused.phtml', '<p>Dear author</p>');
    }

    public function testSavingACustomTemplateStoresItsRefusalType(): void
    {
        $template = $this->template('custom_paper_refused_v7', self::PARENT_ID)->setRvid(self::JOURNAL_ID)->setRvcode('journal');
        $template->setOptions(self::texts());
        $template->setRefusalType(RefusalType::AfterReview);

        self::assertTrue($template->save());

        self::assertSame([], $this->db->inserts());
        self::assertSame(['REFUSAL_TYPE' => 'after_review'], $this->db->updates()[0]['values']);
        self::assertSame(['ID = ?' => self::PARENT_ID, 'RVID = ?' => self::JOURNAL_ID], $this->db->updates()[0]['where']);
    }

    public function testSavingAnotherCustomTemplateDoesNotTouchItsRow(): void
    {
        $template = $this->template('custom_paper_accepted', 1)->setRvid(self::JOURNAL_ID)->setRvcode('journal');
        $template->setOptions(self::texts());

        self::assertTrue($template->save());

        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->inserts());
    }
}
