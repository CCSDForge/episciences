<?php

/**
 * Helper for formatting a DOI as link
 */
class Episciences_View_Helper_DoiAsLink extends Zend_View_Helper_Abstract
{
    /**
     * @param string|null|false $doi
     * @param string $text link label, defaults to the DOI URL
     * @param bool $asHtml false returns the bare URL (not escaped)
     */
    public static function DoiAsLink($doi = '', $text = '', $asHtml = true): string
    {
        if (!$doi) {
            return '';
        }
        if ($asHtml) {
            // A DOI may hold quotes or angle brackets: escape it for the attribute and the text.
            $escapedDoi = htmlspecialchars((string) $doi, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $label = $text
                ? htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                : 'https://doi.org/' . $escapedDoi;
            return sprintf('<a rel="noopener noreferrer" href="https://doi.org/%s">%s</a>', $escapedDoi, $label);
        } else {
            $format = 'https://doi.org/%s';
            return sprintf($format, $doi);
        }
    }
}
