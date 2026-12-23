<?php

declare(strict_types=1);

namespace Episciences\Tca\Request;

/**
 * A chief editor of the journal, listed in metadata.group_context.owners of a submission (spec §4.4.1).
 * These details are already public on the journal website.
 */
final readonly class JournalOwner
{
    public function __construct(
        public int $uid,
        public string $givenName,
        public string $familyName,
        public string $email
    ) {
    }

    /** @return array{id: string, given_name: string, family_name: string, email: string} */
    public function toArray(): array
    {
        return [
            'id' => (string)$this->uid,
            'given_name' => $this->givenName,
            'family_name' => $this->familyName,
            'email' => $this->email,
        ];
    }
}
