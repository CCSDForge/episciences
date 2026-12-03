<?php

declare(strict_types=1);

namespace unit\library\Episciences\Submit\Checklist;

use Ccsd_Form;
use Episciences\Submit\Checklist\ChecklistFormBuilder;
use Episciences\Submit\Checklist\ChecklistItem;
use Episciences\Submit\Checklist\ChecklistProvider;
use Episciences\Submit\Checklist\ChecklistRepository;
use Episciences\Submit\Checklist\DefaultChecklist;
use Episciences\Submit\Checklist\JournalChecklist;
use PHPUnit\Framework\TestCase;
use Zend_View;

require_once __DIR__ . '/ChecklistTestDatabase.php';

/**
 * Checklist checkboxes added to the submission forms: default ones unchanged, or the journal ones.
 *
 * @covers \Episciences\Submit\Checklist\ChecklistFormBuilder
 */
final class ChecklistFormBuilderTest extends TestCase
{
    private const RVID = 3;

    private ?ChecklistRepository $repository = null;
    private ?ChecklistFormBuilder $builder = null;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is required');
        }

        $counter = 0;
        $this->repository = new ChecklistRepository(
            ChecklistTestDatabase::create(),
            static function () use (&$counter): string {
                return sprintf('c_%06x', ++$counter);
            }
        );
        $this->builder = new ChecklistFormBuilder(new ChecklistProvider($this->repository));
    }

    public function testDefaultChecklistKeepsTheCurrentElements(): void
    {
        [$form, $group] = $this->build();

        self::assertSame(['disclaimer1', 'disclaimer2'], $group);
        foreach (DefaultChecklist::ELEMENTS as $name => $label) {
            $element = $form->getElement($name);
            self::assertNotNull($element);
            self::assertTrue($element->isRequired());
            self::assertSame($label, $element->getLabel());
            self::assertSame('disclaimers-' . $name, $element->getId());
        }
    }

    public function testStoredDefaultListReplacesTheCodeFallback(): void
    {
        $this->repository->save(ChecklistProvider::DEFAULT_RVID, new JournalChecklist([self::item('Default box')]));

        [$form, $group] = $this->build();

        self::assertSame(['disclaimer_c_000001'], $group);
        self::assertNull($form->getElement('disclaimer1'));
    }

    public function testJournalChecklistAddsOneElementPerItem(): void
    {
        $this->repository->save(self::RVID, new JournalChecklist([
            self::item('First box'),
            self::item('Second box'),
        ]));

        [$form, $group] = $this->build();

        self::assertSame(['disclaimer_c_000001', 'disclaimer_c_000002'], $group);
        // Every checkbox of a checklist is required
        self::assertTrue($form->getElement('disclaimer_c_000001')?->isRequired());
        self::assertTrue($form->getElement('disclaimer_c_000002')?->isRequired());
    }

    public function testElementNameAndIdKeepTheStoredKeyUnchanged(): void
    {
        $this->repository->save(self::RVID, new JournalChecklist([self::item('Box')]));

        $html = $this->render();

        self::assertStringContainsString('name="disclaimers[disclaimer_c_000001]"', $html);
        self::assertStringContainsString('id="disclaimers-disclaimer_c_000001"', $html);
    }

    public function testLabelIsShownInTheRequestedLocale(): void
    {
        $this->repository->save(self::RVID, new JournalChecklist([self::item('Box')]));

        self::assertStringContainsString('Box FR', $this->render('fr'));
        self::assertStringNotContainsString('Box FR', $this->render('en'));
    }

    public function testCheckboxesCarryTheJavascriptHooks(): void
    {
        $this->repository->save(self::RVID, new JournalChecklist([
            self::item('First box'),
            self::item('Second box'),
        ]));

        self::assertSame(2, preg_match_all('/<input[^>]*class="js-submission-checklist"/', $this->render()));
    }

    public function testDefaultCheckboxesCarryTheJavascriptHooks(): void
    {
        self::assertSame(2, preg_match_all('/<input[^>]*class="js-submission-checklist"/', $this->render()));
    }

    public function testLabelIsEscaped(): void
    {
        $this->repository->save(self::RVID, new JournalChecklist([self::item('<script>alert(1)</script>')]));

        $html = $this->render();

        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;</label>', $html);
    }

    public function testAccentsAndQuotesAreShownOnce(): void
    {
        $this->repository->save(self::RVID, new JournalChecklist([self::item("I'm the author é")]));

        // Rendered once by the Markdown renderer: no double escaping ("&amp;#039;")
        self::assertStringContainsString("I'm the author é</label>", $this->render());
    }

    public function testBoldItalicAndLinksAreShownToAuthors(): void
    {
        $this->repository->save(self::RVID, new JournalChecklist([
            self::item('I accept the **AI policy**, *see* [our rules](https://journal.example.org/ai)'),
        ]));

        self::assertStringContainsString(
            'I accept the <strong>AI policy</strong>, <em>see</em> <a href="https://journal.example.org/ai" target="_blank" rel="noreferrer noopener">our rules</a></label>',
            $this->render()
        );
    }

    public function testUnsafeLinkAndRawHtmlAreNotRendered(): void
    {
        $this->repository->save(self::RVID, new JournalChecklist([
            self::item('[click](javascript:alert(1)) <img src=x onerror=alert(1)>'),
        ]));

        $html = $this->render();

        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('click &lt;img src=x onerror=alert(1)&gt;</label>', $html);
    }

    public function testMissingBoxRefusesTheForm(): void
    {
        $this->repository->save(self::RVID, new JournalChecklist([
            self::item('First box'),
            self::item('Second box'),
        ]));

        [$form] = $this->build();

        self::assertFalse($form->isValid(['disclaimers' => ['disclaimer_c_000002' => '1']]));
    }

    public function testEveryBoxTickedIsAccepted(): void
    {
        $this->repository->save(self::RVID, new JournalChecklist([
            self::item('First box'),
            self::item('Second box'),
        ]));

        [$form] = $this->build();

        self::assertTrue($form->isValid(['disclaimers' => ['disclaimer_c_000001' => '1', 'disclaimer_c_000002' => '1']]));
    }

    public function testMissingDefaultBoxRefusesTheForm(): void
    {
        // one form per isValid() call: Ccsd_Form::isValid() adds a filter and refuses a second call
        [$incomplete] = $this->build();
        [$complete] = $this->build();

        self::assertFalse($incomplete->isValid(['disclaimers' => ['disclaimer1' => '1']]));
        self::assertTrue($complete->isValid(['disclaimers' => ['disclaimer1' => '1', 'disclaimer2' => '1']]));
    }

    /**
     * @return array{0: Ccsd_Form, 1: list<string>}
     */
    private function build(string $locale = 'en'): array
    {
        $form = new Ccsd_Form();
        $group = [];
        $this->builder->addElements($form, $group, self::RVID, $locale);

        return [$form, $group];
    }

    private function render(string $locale = 'en'): string
    {
        [$form] = $this->build($locale);

        return $form->setView(new Zend_View())->render();
    }

    private static function item(string $label): ChecklistItem
    {
        return new ChecklistItem(null, ['en' => $label, 'fr' => $label . ' FR']);
    }
}
