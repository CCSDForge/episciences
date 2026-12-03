<?php

declare(strict_types=1);

namespace Episciences\User\Form;

use Zend_Form;
use Zend_Form_Decorator_Abstract;
use Zend_Form_Element;
use Zend_Form_Element_Hash;
use Zend_Form_Element_Hidden;

/**
 * Accessibility of the fields of the account forms (creation, edition, password, e-mail address, lost login and
 * password), subforms included (WCAG 1.3.1, 3.3.1): each visible field refers to its help text and, once in error,
 * to its error messages, and exposes the HTML5 required semantics. Ids are derived from the field name.
 *
 * Episciences\Form\FieldDescriptions does the same for the settings forms, without the "required" attribute
 * (the browser would then block their submission) and without the multi-value fields of the account forms.
 */
final class AccountFieldsAccessibility
{
    private function __construct()
    {
    }

    /**
     * To call once the fields are added, before validation
     */
    public static function configure(Zend_Form $form): void
    {
        foreach (self::visibleElements($form) as $element) {
            if ($element->isRequired()) {
                $element->setAttrib('required', 'required');
            }
            self::describeElement($element);
        }
    }

    /**
     * Gives the help text and the error messages of a field their ids, and makes the field refer to its help text;
     * without the "required" attribute, for the forms that only use the ids (see NewPasswordFields)
     */
    public static function describeElement(Zend_Form_Element $element): void
    {
        $description = $element->getDecorator('Description');
        if ($description instanceof Zend_Form_Decorator_Abstract) {
            $description->setOption('id', self::helpId($element));
        }

        $errors = $element->getDecorator('Errors');
        if ($errors instanceof Zend_Form_Decorator_Abstract) {
            $errors->setOption('id', self::errorsId($element));
        }
        MultiTextErrors::attach($element, self::errorsId($element));

        if ((string)$element->getDescription() !== '' && !$element->getAttrib('aria-describedby')) {
            $element->setAttrib('aria-describedby', self::helpId($element));
        }
    }

    /**
     * Flags the fields in error with aria-invalid, a reference to their error messages and the Bootstrap
     * has-error class; to call after validation, or after adding an error to a field
     */
    public static function flagErrors(Zend_Form $form): void
    {
        foreach (self::visibleElements($form) as $element) {
            if ($element->hasErrors()) {
                self::flagElement($element);
            }
        }
    }

    /**
     * Errors of the form, subforms included, for an error summary
     *
     * Each entry links to its field ('id'), except the errors of the form token, whose field is hidden ('id' is null).
     *
     * @return list<array{id: string|null, label: string, message: string}>
     */
    public static function errorSummary(Zend_Form $form): array
    {
        $summary = [];
        foreach (self::allElements($form) as $element) {
            $messages = $element->getMessages();
            if ($messages === [] || $element instanceof Zend_Form_Element_Hidden) {
                continue;
            }

            $message = (string)reset($messages);
            if ($element instanceof Zend_Form_Element_Hash) {
                $summary[] = ['id' => null, 'label' => '', 'message' => $message];
                continue;
            }

            $label = trim((string)$element->getLabel());
            $summary[] = [
                'id' => $element->getId(),
                'label' => $label !== '' ? $label : $element->getName(),
                'message' => $message,
            ];
        }

        return $summary;
    }

    /**
     * Whether the page must explain the required marker itself: Ccsd_Form_Decorator_FormRequired only explains it
     * when one of the direct fields of the form is required, never for the fields of its subforms (account edition)
     */
    public static function needsRequiredNotice(Zend_Form $form): bool
    {
        $hasRequired = static fn(array $elements): bool => array_filter(
            $elements,
            static fn($element): bool => $element instanceof Zend_Form_Element && $element->isRequired()
        ) !== [];

        if ($form->getDecorator('FormRequired') && $hasRequired($form->getElements())) {
            return false;
        }

        return $hasRequired(self::visibleElements($form));
    }

    public static function helpId(Zend_Form_Element $element): string
    {
        return $element->getName() . '-help';
    }

    public static function errorsId(Zend_Form_Element $element): string
    {
        return $element->getName() . '-errors';
    }

    /**
     * Flags a field in error: aria-invalid, a reference to its error messages (help text kept) and has-error
     */
    public static function flagElement(Zend_Form_Element $element): void
    {
        $element->setAttrib('aria-invalid', 'true');

        $describedBy = trim((string)$element->getAttrib('aria-describedby'));
        $ids = $describedBy === '' ? [] : (preg_split('/\s+/', $describedBy) ?: []);
        if (!in_array(self::errorsId($element), $ids, true)) {
            $ids[] = self::errorsId($element);
        }
        $element->setAttrib('aria-describedby', implode(' ', $ids));

        $htmlTag = $element->getDecorator('HtmlTag');
        if ($htmlTag instanceof Zend_Form_Decorator_Abstract) {
            $class = (string)$htmlTag->getOption('class');
            if (!str_contains($class, 'has-error')) {
                $htmlTag->setOption('class', trim($class . ' has-error'));
            }
        }
    }

    /**
     * @return list<Zend_Form_Element>
     */
    private static function visibleElements(Zend_Form $form): array
    {
        return array_values(array_filter(
            self::allElements($form),
            static fn(Zend_Form_Element $element): bool => !$element instanceof Zend_Form_Element_Hidden
                && !$element instanceof Zend_Form_Element_Hash
        ));
    }

    /**
     * @return list<Zend_Form_Element>
     */
    private static function allElements(Zend_Form $form): array
    {
        $elements = array_values(array_filter(
            $form->getElements(),
            static fn($element): bool => $element instanceof Zend_Form_Element
        ));
        foreach ($form->getSubForms() as $subForm) {
            array_push($elements, ...self::allElements($subForm));
        }

        return $elements;
    }
}
