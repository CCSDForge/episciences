<?php

declare(strict_types=1);

namespace Episciences\Form;

use Zend_Form;

/**
 * Saved values of a settings form shown again with refused values, for the unsaved changes warning
 * (public/js/review/settings.js): the form keeps the refused values, so that they can be fixed,
 * and is compared with the saved ones, given in its data-saved-values attribute.
 */
final class SavedValues
{
    public const ATTRIBUTE = 'data-saved-values';

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $values saved value(s) of the fields, by name; the values of
     *        unknown fields are left out, a list is the values of a multiple field
     * @param list<string> $otherFields fields rendered by the view script of an element, which are
     *        not elements of the form (e.g. the unit of a deadline)
     */
    public static function set(Zend_Form $form, array $values, array $otherFields = []): void
    {
        $saved = [];

        foreach ($values as $name => $value) {
            if ($form->getElement($name) === null && !in_array($name, $otherFields, true)) {
                continue;
            }

            $saved[$name] = is_array($value)
                ? array_values(array_map(static fn(mixed $item): string => is_scalar($item) ? (string)$item : '', $value))
                : (is_scalar($value) ? (string)$value : '');
        }

        $form->setAttrib(self::ATTRIBUTE, (string)json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
