<?php

declare(strict_types=1);

namespace unit\library\Episciences\Form;

use Episciences\Form\FieldDescriptions;
use PHPUnit\Framework\TestCase;
use Zend_Form;
use Zend_View;

/**
 * @covers \Episciences\Form\FieldDescriptions
 */
final class FieldDescriptionsTest extends TestCase
{
    private function form(): Zend_Form
    {
        $form = new Zend_Form();
        $form->setView(new Zend_View());
        $form->addElement('text', 'code', [
            'label' => 'Code',
            'description' => 'Four digits',
            'validators' => [['Digits', true], ['StringLength', true, ['min' => 4, 'max' => 4]]],
            'decorators' => ['ViewHelper', ['Description', ['tag' => 'p']], 'Errors', 'Label'],
        ]);
        $form->addElement('text', 'name', [
            'label' => 'Name',
            'decorators' => ['ViewHelper', ['Description', ['tag' => 'p']], 'Errors', 'Label'],
        ]);
        $form->addElement('multiCheckbox', 'roles', [
            'label' => 'Roles',
            'description' => 'Who is notified',
            'multiOptions' => ['a' => 'Administrators', 'e' => 'Editors'],
            'decorators' => [
                'ViewHelper',
                ['Description', ['tag' => 'p']],
                'Errors',
                ['HtmlTag', ['tag' => 'div']],
                ['Label', ['disableFor' => true]],
            ],
        ]);

        return $form;
    }

    public function testAFieldRefersToItsHelpText(): void
    {
        $form = $this->form();

        FieldDescriptions::link($form);
        $html = $form->getElement('code')->render();

        self::assertStringContainsString('aria-describedby="code-help"', $html);
        self::assertMatchesRegularExpression('#<p id="code-help"[^>]*>Four digits</p>#', $html);
        self::assertStringNotContainsString('aria-invalid', $html);
    }

    public function testAFieldInErrorRefersToItsErrorMessages(): void
    {
        $form = $this->form();
        $form->isValid(['code' => '12a']);

        FieldDescriptions::link($form);
        $html = $form->getElement('code')->render();

        self::assertStringContainsString('aria-describedby="code-help code-errors"', $html);
        self::assertStringContainsString('aria-invalid="true"', $html);
        self::assertMatchesRegularExpression('#<[a-z]+ id="code-errors"[^>]*>\'12a\' must contain only digits#', $html);
    }

    public function testAFieldWithoutHelpNorErrorIsLeftAsIs(): void
    {
        $form = $this->form();

        FieldDescriptions::link($form);

        self::assertStringNotContainsString('aria-', $form->getElement('name')->render());
    }

    public function testTheIdsAlreadyReferredToAreKept(): void
    {
        $form = $this->form();
        $form->getElement('code')->setAttrib('aria-describedby', 'other code-help');

        FieldDescriptions::link($form);

        self::assertStringContainsString('aria-describedby="other code-help"', $form->getElement('code')->render());
    }

    public function testAGroupOfCheckboxesIsNamedByItsLabel(): void
    {
        $form = $this->form();

        FieldDescriptions::link($form);
        $html = $form->getElement('roles')->render();

        self::assertMatchesRegularExpression('#<div role="group" aria-label="Roles"[^>]*>#', $html);
        self::assertStringContainsString('aria-describedby="roles-help"', $html);
        self::assertStringNotContainsString('for="roles"', $html);
    }

    public function testTheFieldsOfASubFormAreLinked(): void
    {
        $form = new Zend_Form();
        $form->setView(new Zend_View());
        $subForm = $this->form();
        $form->addSubForm($subForm, 'details');

        FieldDescriptions::link($form);

        self::assertStringContainsString('aria-describedby="code-help"', $subForm->getElement('code')->render());
    }
}
