<?php

declare(strict_types=1);

namespace Episciences\Tca\Submission;

use Episciences_Tools;

/**
 * Title of a paper version sent to Turnitin, chosen from the metadata of the paper.
 *
 * Episciences_Paper::getTitle() cannot be used by the worker: it falls back on the language of the user interface,
 * read from Zend_Translate, which is only registered for web requests (TypeError in a console process).
 * Order: a title in a language of the paper, then in English, then the first title. Empty when the paper has none:
 * SubmissionRequest then sends "<journal code> <docid>".
 */
final class PaperTitle
{
    private const string FALLBACK_LANGUAGE = 'en';

    /**
     * @param mixed $titles metadata "title": a string, or the titles keyed by language (or by position)
     * @param mixed $languages metadata "language": a language code, a list of codes, or nothing
     */
    public static function choose(mixed $titles, mixed $languages): string
    {
        if (!is_array($titles)) {
            return self::clean($titles);
        }

        $candidates = array_filter(array_map(self::clean(...), $titles), static fn(string $title): bool => $title !== '');
        $preferred = [...array_filter((array)$languages, is_string(...)), self::FALLBACK_LANGUAGE];

        foreach ($preferred as $language) {
            if (isset($candidates[$language])) {
                return $candidates[$language];
            }
        }

        return (string)(reset($candidates) ?: '');
    }

    private static function clean(mixed $title): string
    {
        return is_string($title) ? trim(Episciences_Tools::decodeLatex($title)) : '';
    }
}
