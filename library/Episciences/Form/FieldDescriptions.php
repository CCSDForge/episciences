<?php

declare(strict_types=1);

namespace Episciences\Form;

use Zend_Form;
use Zend_Form_Decorator_Abstract;
use Zend_Form_Element;
use Zend_Form_Element_MultiCheckbox;

/**
 * Ties the help text and the error messages of the fields of a form to their field (WCAG 1.3.1, 3.3.1):
 * the field refers to them with aria-describedby, and a field in error is flagged with aria-invalid.
 * A group of checkboxes is a group named after its label and described as a whole.
 * Fields rendered by a view script tie their messages themselves.
 * To call after the validation of the form, before rendering it.
 */
final class FieldDescriptions
{
    private function __construct()
    {
    }

    public static function link(Zend_Form $form): void
    {
        foreach ($form->getElements() as $element) {
            if ($element instanceof Zend_Form_Element && $element->getDecorator('ViewScript') === false) {
                self::linkElement($element);
            }
        }

        foreach ($form->getSubForms() as $subForm) {
            self::link($subForm);
        }
    }

    public static function helpId(Zend_Form_Element $element): string
    {
        return $element->getId() . '-help';
    }

    public static function errorsId(Zend_Form_Element $element): string
    {
        return $element->getId() . '-errors';
    }

    private static function linkElement(Zend_Form_Element $element): void
    {
        $ids = [];

        $description = $element->getDecorator('Description');
        if ($description instanceof Zend_Form_Decorator_Abstract && trim((string)$element->getDescription()) !== '') {
            $description->setOption('id', self::helpId($element));
            $ids[] = self::helpId($element);
        }

        $errors = $element->getDecorator('Errors');
        if ($errors instanceof Zend_Form_Decorator_Abstract && $element->hasErrors()) {
            $errors->setOption('id', self::errorsId($element));
            $ids[] = self::errorsId($element);
            $element->setAttrib('aria-invalid', 'true');
        }

        if ($element instanceof Zend_Form_Element_MultiCheckbox) {
            self::describeGroup($element, $ids);
            return;
        }

        if ($ids !== []) {
            $element->setAttrib('aria-describedby', self::mergeIds($element->getAttrib('aria-describedby'), $ids));
        }
    }

    /**
     * @param list<string> $ids ids of the help text and of the error messages
     */
    private static function describeGroup(Zend_Form_Element_MultiCheckbox $element, array $ids): void
    {
        $group = $element->getDecorator('HtmlTag');
        if (!$group instanceof Zend_Form_Decorator_Abstract) {
            return;
        }

        $group->setOption('role', 'group');
        // the label of the group is not tied to a single box: it names the group (already translated)
        $label = trim(strip_tags((string)$element->getLabel()));
        if ($label !== '') {
            $group->setOption('aria-label', $label);
        }
        if ($ids !== []) {
            $group->setOption('aria-describedby', implode(' ', $ids));
        }
    }

    /**
     * @param list<string> $ids
     */
    private static function mergeIds(mixed $current, array $ids): string
    {
        $existing = is_string($current) ? preg_split('/\s+/', trim($current), -1, PREG_SPLIT_NO_EMPTY) : [];

        return implode(' ', array_values(array_unique(array_merge($existing ?: [], $ids))));
    }
}
