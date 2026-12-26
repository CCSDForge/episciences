<?php

declare(strict_types=1);

namespace Episciences\Reviewer;

/**
 * Table cells shared by the pages about the reviews (HTML).
 */
final class StatsCell
{
    private function __construct()
    {
    }

    /**
     * Empty cell: a dash for the eye, a text for the screen readers, which would spell it out as "dash".
     *
     * @param string $label translated text, escaped here
     */
    public static function empty(string $label): string
    {
        return '<span aria-hidden="true">-</span><span class="sr-only">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
    }

    /**
     * Day of a database date, $emptyCell without a valid date.
     */
    public static function date(?string $date, string $emptyCell): string
    {
        $timestamp = $date === null || $date === '' ? false : strtotime($date);

        return $timestamp === false ? $emptyCell : sprintf('<time datetime="%1$s">%1$s</time>', date('Y-m-d', $timestamp));
    }
}
