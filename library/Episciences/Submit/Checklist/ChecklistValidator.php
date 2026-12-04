<?php

declare(strict_types=1);

namespace Episciences\Submit\Checklist;

use JsonException;

/**
 * Checks the checklist posted by the admin page before it is saved.
 *
 * The browser is never trusted: texts are trimmed, lengths are checked,
 * a key must match KEY_PATTERN, and the encoded JSON must fit in the REVIEW_SETTING.VALUE column.
 * A checkbox without key is new: the repository assigns its key. So is a checkbox whose key is no
 * longer in the saved list (e.g. the list was reset to the default one in another tab): refusing it
 * would send the same key back with the errors, and every later save would fail.
 *
 * Errors are translation keys; "item" is the 1-based position of the checkbox concerned, or
 * null for an error about the whole list. The view translates them and links them to the row (aria-describedby).
 *
 */
final class ChecklistValidator
{
    public const MAX_ITEMS = 10;
    public const MAX_LABEL_LENGTH = 2000;     // characters (mb_strlen), formatting marks included, line breaks not counted
    public const MAX_JSON_BYTES = 60000;      // REVIEW_SETTING.VALUE is a TEXT column (65 535 bytes)
    public const KEY_PATTERN = '/^c_[0-9a-f]{6}$/';
    public const LOCALES = ['en', 'fr'];

    public const ERROR_NO_ITEM = 'Add at least one statement';
    public const ERROR_TOO_MANY_ITEMS = 'Too many statements';
    public const ERROR_TOO_LARGE = 'The checklist is too long';
    public const ERROR_INVALID_ITEM = 'Invalid statement';
    public const ERROR_INVALID_KEY = 'Unknown statement';
    public const ERROR_DUPLICATE_KEY = 'This statement appears twice';
    public const ERROR_LABEL_REQUIRED = [
        'en' => 'The English text is required',
        'fr' => 'The French text is required',
    ];
    public const ERROR_LABEL_INVALID_ENCODING = [
        'en' => 'The English text contains invalid characters',
        'fr' => 'The French text contains invalid characters',
    ];
    public const ERROR_LABEL_TOO_LONG = [
        'en' => 'The English text is too long',
        'fr' => 'The French text is too long',
    ];
    public const ERROR_LABEL_INVALID_LINK = [
        'en' => 'English text: each link needs a full address starting with http:// or https://',
        'fr' => 'French text: each link needs a full address starting with http:// or https://',
    ];

    private ?ChecklistLabelRenderer $labelRenderer = null;

    /**
     * @param int $maxJsonBytes lowered in tests only
     * @param list<string> $requiredLocales languages whose text is required: those of the journal
     *        (see locales()); the text of another language may be empty
     */
    public function __construct(
        private readonly int $maxJsonBytes = self::MAX_JSON_BYTES,
        private readonly array $requiredLocales = self::LOCALES,
    ) {
    }

    /**
     * Languages of the checklist a journal fills: its interface languages (Site web > Général,
     * Episciences_Tools::getRequiredLanguages()) among LOCALES, in the order of LOCALES. Both when
     * none is known: a journal without saved languages is shown in both (Episciences_Translation_Plugin),
     * and the registry is empty outside a web request (CLI, tests).
     *
     * @param list<string> $journalLanguages
     * @return list<string>
     */
    public static function locales(array $journalLanguages): array
    {
        return array_values(array_intersect(self::LOCALES, $journalLanguages)) ?: self::LOCALES;
    }

    /**
     * @param array<mixed> $raw decoded JSON posted by the admin form: [{key?, labels: {en, fr}}, ...]
     * @param JournalChecklist|null $current checklist saved for the journal (null if none)
     * @return array{checklist: ?JournalChecklist, errors: list<array{message: string, item: ?int}>}
     */
    public function validate(array $raw, ?JournalChecklist $current): array
    {
        $errors = $this->checkCount($raw);
        $knownKeys = $current?->keys() ?? [];
        $seenKeys = [];
        $items = [];

        foreach (array_values($raw) as $index => $rawItem) {
            $item = $this->validateItem($rawItem, $index + 1, $knownKeys, $seenKeys, $errors);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        if ($errors !== []) {
            return ['checklist' => null, 'errors' => $errors];
        }

        $checklist = new JournalChecklist($items);
        $errors = $this->checkSize($checklist);

        return ['checklist' => $errors === [] ? $checklist : null, 'errors' => $errors];
    }

    /**
     * 1 to MAX_ITEMS checkboxes.
     *
     * @param array<mixed> $raw
     * @return list<array{message: string, item: ?int}>
     */
    private function checkCount(array $raw): array
    {
        if ($raw === []) {
            return [self::error(self::ERROR_NO_ITEM)];
        }

        if (count($raw) > self::MAX_ITEMS) {
            return [self::error(self::ERROR_TOO_MANY_ITEMS)];
        }

        return [];
    }

    /**
     * @param list<string> $knownKeys keys saved for the journal
     * @param list<string> $seenKeys keys already met in this POST (updated)
     * @param list<array{message: string, item: ?int}> $errors (updated)
     */
    private function validateItem(mixed $rawItem, int $position, array $knownKeys, array &$seenKeys, array &$errors): ?ChecklistItem
    {
        if (!is_array($rawItem)) {
            $errors[] = self::error(self::ERROR_INVALID_ITEM, $position);
            return null;
        }

        $errorCount = count($errors);
        $key = $this->validateKey($rawItem['key'] ?? null, $position, $knownKeys, $seenKeys, $errors);
        $labels = $this->validateLabels($rawItem['labels'] ?? null, $position, $errors);

        if ($labels === null || count($errors) > $errorCount) {
            return null;
        }

        return new ChecklistItem($key, $labels);
    }

    /**
     * No key, or a key missing from the saved list = new checkbox (null). Otherwise the key must
     * match KEY_PATTERN and appear only once.
     *
     * @param list<string> $knownKeys
     * @param list<string> $seenKeys (updated)
     * @param list<array{message: string, item: ?int}> $errors (updated)
     */
    private function validateKey(mixed $key, int $position, array $knownKeys, array &$seenKeys, array &$errors): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        if (!is_string($key) || !preg_match(self::KEY_PATTERN, $key)) {
            $errors[] = self::error(self::ERROR_INVALID_KEY, $position);
            return null;
        }

        if (!in_array($key, $knownKeys, true)) {
            return null;
        }

        if (in_array($key, $seenKeys, true)) {
            $errors[] = self::error(self::ERROR_DUPLICATE_KEY, $position);
            return null;
        }

        $seenKeys[] = $key;

        return $key;
    }

    /**
     * @param list<array{message: string, item: ?int}> $errors (updated)
     * @return array{en: string, fr: string}|null null when a label is missing or invalid
     */
    private function validateLabels(mixed $rawLabels, int $position, array &$errors): ?array
    {
        if (!is_array($rawLabels)) {
            $rawLabels = [];
        }

        $labels = [];
        foreach (self::LOCALES as $locale) {
            $label = $this->validateLabel($rawLabels[$locale] ?? null, $locale, $position, $errors);
            if ($label !== null) {
                $labels[$locale] = $label;
            }
        }

        if (!isset($labels['en'], $labels['fr'])) {
            return null;
        }

        return ['en' => $labels['en'], 'fr' => $labels['fr']];
    }

    /**
     * Text stored as typed (Markdown subset, see ChecklistLabelRenderer): spaces trimmed, not empty
     * in a required language (empty otherwise allowed),
     * valid UTF-8, at most MAX_LABEL_LENGTH characters (marks included, line breaks not counted, see
     * textLength()), links to http(s) URLs only.
     * No strip_tags(): it would cut "less than <30 pages" after "than" (a "<" followed by a non-space
     * starts a tag for it). Every output escapes the text, so "<b>" is shown as typed, never as HTML.
     *
     * @param list<array{message: string, item: ?int}> $errors (updated)
     */
    private function validateLabel(mixed $rawLabel, string $locale, int $position, array &$errors): ?string
    {
        $label = is_string($rawLabel) ? trim($rawLabel) : '';

        if ($label === '') {
            // the text of a language the journal does not use is not typed (not shown in the editor)
            if (!in_array($locale, $this->requiredLocales, true)) {
                return '';
            }
            $errors[] = self::error(self::ERROR_LABEL_REQUIRED[$locale], $position);
            return null;
        }

        // Invalid UTF-8 (e.g. a Latin-1 "é" from a legacy source) cannot be encoded in JSON:
        // reported on its row, instead of failing later in checkSize()
        if (!mb_check_encoding($label, 'UTF-8')) {
            $errors[] = self::error(self::ERROR_LABEL_INVALID_ENCODING[$locale], $position);
            return null;
        }

        if (self::textLength($label) > self::MAX_LABEL_LENGTH) {
            $errors[] = self::error(self::ERROR_LABEL_TOO_LONG[$locale], $position);
            return null;
        }

        // A "javascript:" or relative link would only be shown as text: tell the manager
        if ($this->labelRenderer()->invalidLinks($label) !== []) {
            $errors[] = self::error(self::ERROR_LABEL_INVALID_LINK[$locale], $position);
            return null;
        }

        return $label;
    }

    /**
     * Length checked against MAX_LABEL_LENGTH: characters, line breaks not counted (same count as
     * the counter of the editor, editor.js checklistTextLength()).
     */
    public static function textLength(string $label): int
    {
        return mb_strlen(str_replace(["\r\n", "\r", "\n"], '', $label));
    }

    private function labelRenderer(): ChecklistLabelRenderer
    {
        return $this->labelRenderer ??= new ChecklistLabelRenderer();
    }

    /**
     * The encoded JSON (accents escaped as é, 6 bytes each) must fit in the column.
     *
     * @return list<array{message: string, item: ?int}>
     */
    private function checkSize(JournalChecklist $checklist): array
    {
        try {
            $bytes = strlen($checklist->toJson());
        } catch (JsonException) {
            // Not a size problem: labels are checked (UTF-8) before, so this should not happen
            return [self::error(self::ERROR_INVALID_ITEM)];
        }

        return $bytes > $this->maxJsonBytes ? [self::error(self::ERROR_TOO_LARGE)] : [];
    }

    /**
     * @return array{message: string, item: ?int}
     */
    private static function error(string $message, ?int $item = null): array
    {
        return ['message' => $message, 'item' => $item];
    }
}
