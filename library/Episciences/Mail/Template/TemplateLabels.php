<?php

declare(strict_types=1);

namespace Episciences\Mail\Template;

use Episciences_Mail_TemplatesManager as TemplatesManager;
use Zend_Translate;

/**
 * Name and subject of a mail template: those of the customised template or, when the journal has
 * no text for it, those of the default template.
 */
final readonly class TemplateLabels
{
    public function __construct(private Zend_Translate $translator)
    {
    }

    /**
     * @param string $key template key, with or without the prefix of the customised templates
     * @param string|null $locale null: the current language
     */
    public function name(string $key, ?string $locale = null): ?string
    {
        return $this->find($key, TemplatesManager::SUFFIX_TPL_NAME, $locale);
    }

    public function subject(string $key, ?string $locale = null): ?string
    {
        return $this->find($key, TemplatesManager::SUFFIX_TPL_SUBJECT, $locale);
    }

    private function find(string $key, string $suffix, ?string $locale): ?string
    {
        $adapter = $this->translator->getAdapter();

        foreach ([$key, TemplatesManager::baseKey($key)] as $candidate) {
            $messageId = $candidate . $suffix;

            if (!$adapter->isTranslated($messageId, false, $locale)) {
                continue;
            }

            $label = trim($adapter->translate($messageId, $locale));

            if ($label !== '') {
                return $label;
            }
        }

        return null;
    }
}
