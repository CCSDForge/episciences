<?php

declare(strict_types=1);

namespace Episciences\View\Helper;

use Zend_View_Helper_FormElement;

/**
 * Native date field (<input type="date">), rendered by Ccsd_Form_Decorator_Date.
 *
 * - The value is sent and displayed in ISO format (YYYY-MM-DD): any other value would be
 *   ignored by the browser, so it is not rendered. A date-time keeps its date only.
 * - The legacy jQuery UI datepicker bounds (attr-mindate, attr-maxdate) become min and max.
 * - The attributes of the jQuery UI datepicker, and those that a date field does not accept
 *   (pattern, placeholder, size, maxlength), are not rendered.
 */
final class FormDate extends Zend_View_Helper_FormElement
{
    private const string ISO_DATE_PATTERN = '/^(\d{4}-\d{2}-\d{2})(?:[ T].*)?$/';

    /** Legacy datepicker bound attributes => native attributes */
    private const array BOUND_ATTRIBUTES = [
        'attr-mindate' => 'min',
        'attr-maxdate' => 'max',
    ];

    private const array DROPPED_ATTRIBUTES = [
        'attr-trigger',
        'attr-changemonth',
        'attr-changeyear',
        'onclick',
        'pattern',
        'placeholder',
        'size',
        'maxlength',
        'type',
    ];

    /**
     * @param string|array<string, mixed> $name
     * @param mixed $value
     * @param array<string, mixed>|null $attribs
     */
    public function formDate(string|array $name, mixed $value = null, ?array $attribs = null): string
    {
        $info = $this->_getInfo($name, $value, $attribs);

        $attributes = self::toDateAttributes(is_array($info['attribs']) ? $info['attribs'] : []);
        $disabled = $info['disable'] ? ' disabled="disabled"' : '';

        return '<input type="date"'
            . ' name="' . self::escape($info['name']) . '"'
            . ' id="' . self::escape($info['id']) . '"'
            . ' value="' . self::escape(self::toIsoDate($info['value'])) . '"'
            . $disabled
            . (string)$this->_htmlAttribs($attributes)
            . $this->getClosingBracket();
    }

    private static function escape(mixed $value): string
    {
        return htmlspecialchars(is_scalar($value) ? (string)$value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param mixed $value
     * @return string YYYY-MM-DD, or '' if the value is not an ISO date
     */
    public static function toIsoDate(mixed $value): string
    {
        if (!is_string($value) || preg_match(self::ISO_DATE_PATTERN, trim($value), $matches) !== 1) {
            return '';
        }

        return $matches[1];
    }

    /**
     * @param array<string, mixed> $attribs
     * @return array<string, mixed>
     */
    public static function toDateAttributes(array $attribs): array
    {
        foreach (self::BOUND_ATTRIBUTES as $legacy => $native) {
            if (!array_key_exists($legacy, $attribs)) {
                continue;
            }
            $bound = self::toIsoDate($attribs[$legacy]);
            unset($attribs[$legacy]);
            if ($bound !== '') {
                $attribs[$native] = $bound;
            }
        }

        foreach (self::DROPPED_ATTRIBUTES as $dropped) {
            unset($attribs[$dropped]);
        }

        return $attribs;
    }
}
