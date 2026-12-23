<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

use DOMDocument;
use LibXMLError;

/**
 * Checks a TEI against the local copy of the HAL schema, without network access
 */
final class AofrValidator
{
    private const string SCHEMA = __DIR__ . '/schema/aofr-sword.xsd';

    /**
     * @return list<string> errors, empty when the TEI is valid
     */
    public function validate(string $teiXml): array
    {
        if (trim($teiXml) === '') {
            return ['The TEI is empty'];
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $document = new DOMDocument();

            if ($document->loadXML($teiXml, LIBXML_NONET) && $document->schemaValidate(self::SCHEMA)) {
                return [];
            }

            $errors = array_map(
                static fn(LibXMLError $error): string => sprintf('Line %d: %s', $error->line, trim($error->message)),
                libxml_get_errors()
            );

            return $errors === [] ? ['The TEI is not valid'] : $errors;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
