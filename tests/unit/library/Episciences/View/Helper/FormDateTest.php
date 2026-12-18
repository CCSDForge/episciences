<?php

declare(strict_types=1);

namespace unit\library\Episciences\View\Helper;

use Ccsd_Form;
use DOMDocument;
use DOMElement;
use Episciences\View\Helper\FormDate;
use PHPUnit\Framework\TestCase;
use Zend_View;

/**
 * @covers \Episciences\View\Helper\FormDate
 * @covers \Ccsd_Form_Decorator_Date
 */
final class FormDateTest extends TestCase
{
    private function view(): Zend_View
    {
        $view = new Zend_View();
        $view->addHelperPath('Ccsd/View/Helper', 'Ccsd_View_Helper');
        $view->addHelperPath('Episciences/View/Helper', 'Episciences_View_Helper');
        $view->addHelperPath('Episciences/View/Helper', 'Episciences\\View\\Helper\\');

        return $view;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function renderDateElement(array $options, ?string $value = null): DOMElement
    {
        $form = new Ccsd_Form();
        $form->setView($this->view());
        $form->addElement('date', 'deadline', $options);
        if ($value !== null) {
            $form->getElement('deadline')->setValue($value);
        }

        $html = (string)$form->getElement('deadline')->render();

        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR);
        $input = $document->getElementsByTagName('input')->item(0);
        self::assertInstanceOf(DOMElement::class, $input);

        return $input;
    }

    public function testTheHelperIsFoundByTheView(): void
    {
        self::assertInstanceOf(FormDate::class, $this->view()->getHelper('formDate'));
    }

    public function testADateElementIsANativeDateField(): void
    {
        $input = $this->renderDateElement(['label' => 'Deadline'], '2026-12-31');

        self::assertSame('date', $input->getAttribute('type'));
        self::assertSame('deadline', $input->getAttribute('name'));
        self::assertSame('2026-12-31', $input->getAttribute('value'));
    }

    public function testTheDatepickerBoundsBecomeMinAndMax(): void
    {
        $input = $this->renderDateElement([
            'attr-mindate' => '2026-12-18',
            'attr-maxdate' => '2027-02-18',
        ]);

        self::assertSame('2026-12-18', $input->getAttribute('min'));
        self::assertSame('2027-02-18', $input->getAttribute('max'));
        self::assertFalse($input->hasAttribute('attr-mindate'));
        self::assertFalse($input->hasAttribute('attr-maxdate'));
    }

    public function testTheJqueryUiAndTextAttributesAreNotRendered(): void
    {
        $input = $this->renderDateElement([
            'pattern' => '[A-Za-z]{3}',
            'placeholder' => 'Optional',
            'class' => 'form-control',
        ]);

        foreach (['onclick', 'pattern', 'placeholder', 'attr-trigger', 'attr-changemonth', 'attr-changeyear'] as $attribute) {
            self::assertFalse($input->hasAttribute($attribute), $attribute);
        }
        self::assertSame('date', $input->getAttribute('type'));
    }

    public function testAnIdIsGivenToTheField(): void
    {
        self::assertSame('deadline-id', $this->renderDateElement([])->getAttribute('id'));
        self::assertSame('custom', $this->renderDateElement(['id' => 'custom'])->getAttribute('id'));
    }

    public function testADateTimeKeepsItsDateOnly(): void
    {
        self::assertSame('2026-12-31', $this->renderDateElement([], '2026-12-31 23:59:59')->getAttribute('value'));
    }

    public function testAValueThatIsNotAnIsoDateIsNotRendered(): void
    {
        self::assertSame('', $this->renderDateElement([], '31/12/2026')->getAttribute('value'));
    }

    public function testTheValueIsEscaped(): void
    {
        self::assertSame('', FormDate::toIsoDate('2026-12-31"><script>'));
    }

    public function testAnInvalidBoundIsNotRendered(): void
    {
        self::assertSame(['class' => 'x'], FormDate::toDateAttributes(['attr-mindate' => 'today', 'class' => 'x']));
    }
}
