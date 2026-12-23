<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

use DOMDocument;
use DOMNode;
use DOMNodeList;
use DOMXPath;

/**
 * Reads the XML answers of the HAL SWORD API. The elements are found by their local name: the namespaces
 * differ between the documentation and the answers.
 */
final class SwordResponseReader
{
    private const int MAX_DETAIL_LENGTH = 1000;

    private function __construct(private readonly string $body, private readonly ?DOMXPath $xpath)
    {
    }

    public static function read(string $body): self
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = trim($body) !== '' && $document->loadXML($body, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            return new self($body, null);
        }

        return new self($body, new DOMXPath($document));
    }

    /**
     * @param string $location Location header, read when the entry does not give the identifier
     */
    public function receipt(string $location = ''): DepositReceipt
    {
        $url = $this->text('/*[local-name()="entry"]/*[local-name()="link"][@rel="alternate"]/@href');
        $url = $url === '' ? $location : $url;
        $id = $this->text('/*[local-name()="entry"]/*[local-name()="id"]');
        $document = HalId::tryParse($id) ?? HalId::findInUrl($id) ?? HalId::findInUrl($url);
        $version = $this->text('/*[local-name()="entry"]/*[local-name()="version"]');

        if ($document !== null && preg_match('/^[1-9]\d{0,5}$/D', $version) === 1) {
            $document = $document->withVersion((int)$version);
        }

        $password = $this->text('/*[local-name()="entry"]/*[local-name()="password"]');

        return new DepositReceipt($document, $password === '' ? null : $password, $url === '' ? null : $url);
    }

    public function status(): ?StatusReport
    {
        $status = DocumentStatus::tryFrom($this->text('/*[local-name()="document"]/*[local-name()="status"]'));

        return $status === null
            ? null
            : new StatusReport($status, $this->text('/*[local-name()="document"]/*[local-name()="comment"]'));
    }

    public function isDuplicate(): bool
    {
        return array_key_exists('duplicate-entry', $this->verboseJson());
    }

    /**
     * Document HAL already holds. The entry is either an object whose keys are HAL identifiers,
     * or a text with a link to the document.
     */
    public function duplicateDocument(): ?HalId
    {
        $entry = $this->verboseJson()['duplicate-entry'] ?? null;

        if (is_array($entry)) {
            foreach (array_keys($entry) as $key) {
                $document = HalId::tryParse((string)$key);

                if ($document !== null) {
                    return $document;
                }
            }

            return null;
        }

        return is_string($entry) ? $this->documentOfText($entry) : null;
    }

    /**
     * Explanation given by HAL, as plain text
     */
    public function errorDetail(): string
    {
        foreach ([$this->verboseDescription(), $this->text('//*[local-name()="summary"]'), $this->body] as $text) {
            $plain = trim((string)preg_replace('/\s+/u', ' ', strip_tags($text)));

            if ($plain !== '') {
                return mb_substr($plain, 0, self::MAX_DETAIL_LENGTH);
            }
        }

        return '';
    }

    private function documentOfText(string $text): ?HalId
    {
        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $document = HalId::findInUrl($decoded);

        if ($document !== null) {
            return $document;
        }

        foreach (preg_split('/[^a-z0-9_-]+/i', strip_tags($decoded)) ?: [] as $word) {
            $document = HalId::tryParse($word);

            if ($document !== null) {
                return $document;
            }
        }

        return null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function verboseJson(): array
    {
        $verbose = $this->verboseDescription();

        foreach ([$verbose, html_entity_decode($verbose, ENT_QUOTES | ENT_XML1, 'UTF-8')] as $candidate) {
            $json = json_decode($candidate, true);

            if (is_array($json)) {
                return $json;
            }
        }

        return [];
    }

    private function verboseDescription(): string
    {
        return $this->text('//*[local-name()="verboseDescription"]');
    }

    private function text(string $expression): string
    {
        $nodes = $this->xpath?->query($expression);
        $node = $nodes instanceof DOMNodeList ? $nodes->item(0) : null;

        return $node instanceof DOMNode ? trim($node->textContent) : '';
    }
}
