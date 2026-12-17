<?php

declare(strict_types=1);

namespace unit\library\Episciences\Form;

use Episciences\Form\SavedValues;
use PHPUnit\Framework\TestCase;
use Zend_Form;

/**
 * @covers \Episciences\Form\SavedValues
 */
final class SavedValuesTest extends TestCase
{
    private function form(): Zend_Form
    {
        $form = new Zend_Form();
        $form->addElement('text', 'prefix');
        $form->addElement('multiselect', 'licenses', ['multiOptions' => ['a' => 'A', 'b' => 'B']]);
        $form->addElement('checkbox', 'enabled');

        return $form;
    }

    /**
     * @return array<string, mixed>
     */
    private static function saved(Zend_Form $form): array
    {
        $saved = json_decode((string)$form->getAttrib(SavedValues::ATTRIBUTE), true);
        self::assertIsArray($saved);

        return $saved;
    }

    public function testTheValuesAreGivenAsStringsAndListsOfStrings(): void
    {
        $form = $this->form();

        SavedValues::set($form, ['prefix' => '10.12345', 'licenses' => ['x' => 'a', 'y' => 'b'], 'enabled' => 1]);

        self::assertSame(['prefix' => '10.12345', 'licenses' => ['a', 'b'], 'enabled' => '1'], self::saved($form));
    }

    public function testTheValuesOfUnknownFieldsAreLeftOut(): void
    {
        $form = $this->form();

        SavedValues::set($form, ['prefix' => '10.12345', 'other' => 'x']);

        self::assertSame(['prefix' => '10.12345'], self::saved($form));
    }

    public function testAValueThatIsNotAScalarIsEmpty(): void
    {
        $form = $this->form();

        SavedValues::set($form, ['prefix' => null, 'licenses' => [null, 'a']]);

        self::assertSame(['prefix' => '', 'licenses' => ['', 'a']], self::saved($form));
    }

    public function testTheValuesAreEscapedInTheFormTag(): void
    {
        $form = $this->form();
        $form->setView(new \Zend_View());

        SavedValues::set($form, ['prefix' => '"><script>']);

        self::assertStringContainsString(
            'data-saved-values="{&quot;prefix&quot;:&quot;\&quot;&gt;&lt;script&gt;&quot;}"',
            $form->render()
        );
    }
}
