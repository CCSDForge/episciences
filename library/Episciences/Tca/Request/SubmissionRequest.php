<?php

declare(strict_types=1);

namespace Episciences\Tca\Request;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Body of POST /submissions (spec §4.4.1).
 *
 * Data minimization: Turnitin only needs an opaque owner id, so no personal data of the authors is sent.
 * owner and submitter are Episciences UIDs; metadata.owners and metadata.submitter are left out on purpose.
 * metadata.custom carries the correlation ids, sent back in every webhook body.
 */
final readonly class SubmissionRequest
{
    /** Turnitin crops longer titles; counted in Unicode characters, not in UTF-8 bytes. */
    public const int TITLE_MAX_LENGTH = 500;
    public const string PERMISSION_SET = 'EDITOR';
    public const string GROUP_TYPE = 'FOLDER';
    /** Group of the papers outside any volume: "<rvcode>-no-volume". */
    public const string NO_VOLUME_GROUP_SUFFIX = '-no-volume';

    /**
     * @param int $ownerUid UID of the corresponding author
     * @param int|null $submitterUid UID of the editorial user who started the check; null once erased (the submitter
     *                               is optional for Turnitin)
     * @param list<JournalOwner> $chiefEditors
     * @param DateTimeImmutable $originalSubmittedTime submission date of the paper version
     */
    public function __construct(
        public int $ownerUid,
        public ?int $submitterUid,
        public string $title,
        public int $paperId,
        public int $docId,
        public string $journalCode,
        public string $journalName,
        public array $chiefEditors,
        public DateTimeImmutable $originalSubmittedTime,
        public ?int $volumeId = null,
        public ?string $volumeName = null
    ) {
        if ($ownerUid <= 0 || ($submitterUid !== null && $submitterUid <= 0)) {
            throw new InvalidArgumentException('The owner and submitter UIDs must be positive integers.');
        }

        if ($paperId <= 0 || $docId <= 0) {
            throw new InvalidArgumentException('The PAPERID and DOCID must be positive integers.');
        }

        if ($journalCode === '') {
            throw new InvalidArgumentException('The journal code must not be empty.');
        }
    }

    /** Title as sent: trimmed, defaulted, cropped to 500 characters. */
    public function sentTitle(): string
    {
        $title = trim($this->title);

        if ($title === '') {
            $title = sprintf('%s %d', $this->journalCode, $this->docId);
        }

        return mb_substr($title, 0, self::TITLE_MAX_LENGTH, 'UTF-8');
    }

    /** JSON string of metadata.custom, e.g. {"paperid":1234,"docid":5678,"rvcode":"jtcam"}. */
    public function custom(): string
    {
        return json_encode(
            ['paperid' => $this->paperId, 'docid' => $this->docId, 'rvcode' => $this->journalCode],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $metadata = [
            // Always sent: Turnitin only saves group_context when a group comes with it
            'group' => $this->group(),
            'original_submitted_time' => $this->originalSubmittedTime
                ->setTimezone(new DateTimeZone('UTC'))
                ->format(DateTimeInterface::RFC3339_EXTENDED),
            'custom' => $this->custom(),
        ];

        // group_context.owners is mandatory for Turnitin: without a chief editor the whole sub-field is left out
        if ($this->chiefEditors !== []) {
            $metadata['group_context'] = [
                'id' => $this->journalCode,
                'name' => $this->journalName(),
                'owners' => array_map(static fn(JournalOwner $owner): array => $owner->toArray(), $this->chiefEditors),
            ];
        }

        $body = [
            'owner' => (string)$this->ownerUid,
            'title' => $this->sentTitle(),
            'owner_default_permission_set' => self::PERMISSION_SET,
            'metadata' => $metadata,
        ];

        if ($this->submitterUid !== null) {
            $body += ['submitter' => (string)$this->submitterUid, 'submitter_default_permission_set' => self::PERMISSION_SET];
        }

        return self::validUtf8($body);
    }

    /**
     * Legacy titles and names may hold invalid UTF-8, which json_encode refuses: such bytes are replaced by "?"
     * instead of failing the billed check before it is sent.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function validUtf8(array $values): array
    {
        array_walk_recursive($values, static function (mixed &$value): void {
            if (is_string($value)) {
                $value = mb_scrub($value, 'UTF-8');
            }
        });

        return $values;
    }

    /**
     * metadata.group: the volume of the paper, or a per-journal folder for the papers outside any volume
     * (most papers under review).
     *
     * @return array{id: string, name: string, type: string}
     */
    private function group(): array
    {
        if ($this->volumeId === null || $this->volumeId <= 0) {
            return [
                'id' => $this->journalCode . self::NO_VOLUME_GROUP_SUFFIX,
                'name' => sprintf('%s (no volume)', $this->journalName()),
                'type' => self::GROUP_TYPE,
            ];
        }

        return [
            'id' => sprintf('%s-vol-%d', $this->journalCode, $this->volumeId),
            'name' => $this->volumeName !== null && $this->volumeName !== '' ? $this->volumeName : sprintf('Volume %d', $this->volumeId),
            'type' => self::GROUP_TYPE,
        ];
    }

    private function journalName(): string
    {
        return $this->journalName !== '' ? $this->journalName : $this->journalCode;
    }

    /**
     * Same body with the names and emails of the chief editors removed, for the logs.
     *
     * @return array<string, mixed>
     */
    public function toLogArray(): array
    {
        $body = $this->toArray();

        if (isset($body['metadata']['group_context'])) {
            $body['metadata']['group_context']['owners'] = array_map(
                static fn(JournalOwner $owner): array => ['id' => (string)$owner->uid],
                $this->chiefEditors
            );
        }

        return $body;
    }
}
