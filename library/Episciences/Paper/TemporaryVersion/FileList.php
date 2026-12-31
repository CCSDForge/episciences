<?php

declare(strict_types=1);

namespace Episciences\Paper\TemporaryVersion;

use Episciences\Upload\SafeFileName;

/**
 * Files attached to a temporary version, read from its identifier.
 *
 * The identifier is "{paperid}/" followed by the JSON list of the file names, or by a single file name for the
 * oldest versions. Versions recorded before the names were reindexed hold a JSON object instead of a list
 * ({"1":"article.pdf"} when the first upload failed): only the names count.
 */
final readonly class FileList
{
    /**
     * @param list<string> $names
     */
    private function __construct(
        public int $paperId,
        public array $names
    ) {
    }

    /**
     * @return self|null null when the identifier is malformed or a name has a directory part
     */
    public static function fromIdentifier(string $identifier): ?self
    {
        [$paperId, $files] = array_pad(explode('/', $identifier, 2), 2, '');

        if (!ctype_digit($paperId) || (int) $paperId <= 0 || $files === '') {
            return null;
        }

        $isJson = (str_starts_with($files, '[') || str_starts_with($files, '{')) && json_validate($files);
        $decoded = $isJson ? json_decode($files, true) : [$files];
        $names = [];

        foreach (is_array($decoded) ? $decoded : [] as $name) {
            // The name is joined to a directory: no directory part allowed
            if (!is_string($name) || !SafeFileName::isBare($name)) {
                return null;
            }

            $names[] = $name;
        }

        return new self((int) $paperId, $names);
    }

    public function has(string $name): bool
    {
        return in_array($name, $this->names, true);
    }

    public function hasSeveralFiles(): bool
    {
        return count($this->names) > 1;
    }
}
