<?php

declare(strict_types=1);

namespace Episciences\User\Form;

use Ccsd_Form_Decorator_GroupErrors;
use Ccsd_Form_Element_MultiText;
use Zend_Form_Decorator_Abstract;
use Zend_Form_Decorator_Errors;
use Zend_Form_Element;

/**
 * Multi-value fields (WEB_SITES, AFFILIATIONS) only carry the GroupErrors decorator, which renders the
 * "not same" group errors and nothing else: their validation messages were never shown next to the field
 * and the "<name>-errors" id referenced by aria-describedby did not exist (WCAG 1.3.1, 3.3.1).
 * This adds a regular errors list, with that id, right after GroupErrors.
 */
final class MultiTextErrors
{
    public const DECORATOR = 'MultiTextErrors';

    public static function attach(Zend_Form_Element $element, string $errorsId): void
    {
        if (!$element instanceof Ccsd_Form_Element_MultiText || $element->getDecorator(self::DECORATOR)) {
            return;
        }

        $decorators = [];
        $attached = false;
        foreach ($element->getDecorators() as $name => $decorator) {
            $decorators[$name] = $decorator;
            if (!$attached && $decorator instanceof Ccsd_Form_Decorator_GroupErrors) {
                // Only one element may carry the id
                $decorator->removeOption('id');
                $decorators[self::DECORATOR] = self::errorsDecorator($errorsId);
                $attached = true;
            }
        }

        // Without GroupErrors the layout is unknown: leave the element untouched
        if ($attached) {
            $element->setDecorators($decorators);
        }
    }

    private static function errorsDecorator(string $errorsId): Zend_Form_Decorator_Abstract
    {
        return new Zend_Form_Decorator_Errors([
            'placement' => Zend_Form_Decorator_Abstract::PREPEND,
            'id' => $errorsId,
            'class' => 'errors help-block',
        ]);
    }
}
