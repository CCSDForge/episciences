<?php

declare(strict_types=1);

namespace Episciences\Mail;

use Episciences_Acl;
use Episciences_Tools;
use Zend_Validate_EmailAddress;

/**
 * Checks the recipients posted by the mail form (hidden_to, hidden_cc, hidden_bcc JSON fields).
 *
 * - the JSON structure is validated, as well as every address and the number of recipients;
 * - a recipient is only kept as a known user (uid) when the account belongs to the journal and has this address;
 *   an address typed by hand is resolved to the matching account of the journal;
 * - when the mail is about a paper, a reviewer of the paper cannot be in To or Cc while one of its authors is a
 *   recipient, in any field: every recipient, Bcc included, sees the To and Cc of the mail (one message is sent,
 *   only its Bcc header is removed). A reviewer in Bcc stays possible: nobody sees the Bcc recipients.
 *   Checked whoever the sender is. Participants are recognized by their account and by their address (an address
 *   shared by several accounts is not resolved to an account).
 */
final class RecipientListValidator
{
    public const FIELDS = ['to', 'cc', 'bcc'];
    public const MAX_PER_FIELD = 100;
    public const MAX_TOTAL = 100;
    /** Above this number of recipients, the form warns that the mail goes to many people at once */
    public const WARNING_ABOVE = 50;

    public const ERROR_MISSING = 'Veuillez saisir au moins un destinataire';
    public const ERROR_INVALID_LIST = 'La liste des destinataires est invalide.';
    public const ERROR_INVALID_EMAIL = 'Adresse e-mail invalide : %s';
    public const ERROR_TOO_MANY = 'Trop de destinataires (%d au maximum).';
    public const ERROR_ANONYMITY = "Un relecteur de cet article ne peut pas être en À ou Cc quand un de ses auteurs est destinataire, même en Cci : placez le ou les relecteurs en Cci.";
    /** Same refusal, for a sender who may not know the reviewers of the paper: it does not tell who they are */
    public const ERROR_ANONYMITY_UNDISCLOSED = "Ces destinataires ne peuvent pas recevoir ensemble ce message sur cet article, même en Cci : placez en Cci les destinataires autres que les auteurs.";

    private const AUTHOR_ROLES = [Episciences_Acl::ROLE_AUTHOR, Episciences_Acl::ROLE_CO_AUTHOR];

    public function __construct(
        private readonly RecipientDirectory $directory,
        private readonly int $rvid
    ) {
    }

    /**
     * @param array<string, mixed> $post
     * @param bool $strict the main recipient (To) is required
     * @param ?int $paperId paper the mail is about, if any
     * @param bool $mayKnowReviewers the sender may know the reviewers of the paper: the refusal may name them
     * @return array{recipients: array{to: list<array{key: string, value: string, uid: ?int}>, cc: list<array{key: string, value: string, uid: ?int}>, bcc: list<array{key: string, value: string, uid: ?int}>}, errors: list<array{message: string, argument: string|int|null}>, isDetectedErrors: bool}
     */
    public function validate(array $post, bool $strict = true, ?int $paperId = null, bool $mayKnowReviewers = true): array
    {
        $recipients = ['to' => [], 'cc' => [], 'bcc' => []];
        $errors = [];

        foreach (self::FIELDS as $field) {
            $decoded = self::decode($post['hidden_' . $field] ?? null);

            if ($decoded === null) {
                $errors[] = self::error(self::ERROR_INVALID_LIST);
                continue;
            }

            $recipients[$field] = $decoded;
        }

        $errors = array_merge($errors, $this->checkCounts($recipients), $this->checkAddresses($recipients));

        if ($errors === []) {
            $recipients = $this->resolveUsers($recipients);

            if ($paperId !== null && $this->isAnonymityBroken($recipients, $paperId)) {
                $errors[] = self::error($mayKnowReviewers ? self::ERROR_ANONYMITY : self::ERROR_ANONYMITY_UNDISCLOSED);
            }
        }

        $isMissing = $strict
            ? $recipients['to'] === []
            : ($recipients['to'] === [] && $recipients['cc'] === [] && $recipients['bcc'] === []);

        if ($isMissing) {
            array_unshift($errors, self::error(self::ERROR_MISSING));
        }

        return [
            'recipients' => $recipients,
            'errors' => $errors,
            'isDetectedErrors' => $errors !== [],
        ];
    }

    /**
     * The recipients were refused because a reviewer of the paper would be seen by an author
     * @param list<array{message: string, argument: string|int|null}> $errors errors of validate()
     */
    public static function isAnonymityRefused(array $errors): bool
    {
        $messages = array_column($errors, 'message');

        return in_array(self::ERROR_ANONYMITY, $messages, true) || in_array(self::ERROR_ANONYMITY_UNDISCLOSED, $messages, true);
    }

    /**
     * Email address of a posted recipient ("Name <email>", "<email>" or "email", possibly HTML-encoded)
     */
    public static function emailOf(string $value): string
    {
        return mb_strtolower(trim((string)Episciences_Tools::postMailValidation($value)['email']));
    }

    /**
     * @return ?list<array{key: string, value: string, uid: ?int}> null when the JSON is not a list of recipients
     */
    private static function decode(mixed $json): ?array
    {
        if ($json === null || $json === '') {
            return [];
        }

        if (!is_string($json)) {
            return null;
        }

        try {
            $decoded = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($decoded) || !array_is_list($decoded)) {
            return null;
        }

        $recipients = [];

        foreach ($decoded as $item) {
            if (!is_array($item) || !isset($item['value']) || !is_string($item['value']) || trim($item['value']) === '') {
                return null;
            }

            $uid = $item['uid'] ?? null;

            $recipients[] = [
                'key' => is_scalar($item['key'] ?? null) ? (string)$item['key'] : '',
                'value' => $item['value'],
                'uid' => is_numeric($uid) && (int)$uid > 0 ? (int)$uid : null,
            ];
        }

        return $recipients;
    }

    /**
     * @param array<string, list<array{key: string, value: string, uid: ?int}>> $recipients
     * @return list<array{message: string, argument: string|int|null}>
     */
    private function checkCounts(array $recipients): array
    {
        $total = 0;

        foreach ($recipients as $list) {
            if (count($list) > self::MAX_PER_FIELD) {
                return [self::error(self::ERROR_TOO_MANY, self::MAX_PER_FIELD)];
            }

            $total += count($list);
        }

        return $total > self::MAX_TOTAL ? [self::error(self::ERROR_TOO_MANY, self::MAX_TOTAL)] : [];
    }

    /**
     * @param array<string, list<array{key: string, value: string, uid: ?int}>> $recipients
     * @return list<array{message: string, argument: string|int|null}>
     */
    private function checkAddresses(array $recipients): array
    {
        $validator = new Zend_Validate_EmailAddress();
        $errors = [];

        foreach ($recipients as $list) {
            foreach ($list as $recipient) {
                $email = self::emailOf($recipient['value']);

                if (!$validator->isValid($email)) {
                    $errors[] = self::error(self::ERROR_INVALID_EMAIL, $email !== '' ? $email : $recipient['value']);
                }
            }
        }

        return $errors;
    }

    /**
     * @param array{to: list<array{key: string, value: string, uid: ?int}>, cc: list<array{key: string, value: string, uid: ?int}>, bcc: list<array{key: string, value: string, uid: ?int}>} $recipients
     * @return array{to: list<array{key: string, value: string, uid: ?int}>, cc: list<array{key: string, value: string, uid: ?int}>, bcc: list<array{key: string, value: string, uid: ?int}>}
     */
    private function resolveUsers(array $recipients): array
    {
        $claimedUids = [];
        $emails = [];

        foreach ($recipients as $list) {
            foreach ($list as $recipient) {
                $emails[] = self::emailOf($recipient['value']);

                if ($recipient['uid'] !== null) {
                    $claimedUids[] = $recipient['uid'];
                }
            }
        }

        $emailsByUid = $this->directory->reviewUserEmails($this->rvid, $claimedUids);
        $uidsByEmail = $this->directory->resolveEmails($this->rvid, $emails);

        foreach ($recipients as $field => $list) {
            foreach ($list as $index => $recipient) {
                $email = self::emailOf($recipient['value']);
                $isConfirmed = $recipient['uid'] !== null && ($emailsByUid[$recipient['uid']] ?? null) === $email;
                $recipients[$field][$index]['uid'] = $isConfirmed ? $recipient['uid'] : ($uidsByEmail[$email] ?? null);
            }
        }

        return $recipients;
    }

    /**
     * A reviewer of the paper is in To or Cc, and another recipient, in any field, is one of its authors (a Bcc
     * recipient sees the To and Cc of the mail)
     *
     * @param array{to: list<array{key: string, value: string, uid: ?int}>, cc: list<array{key: string, value: string, uid: ?int}>, bcc: list<array{key: string, value: string, uid: ?int}>} $recipients
     */
    private function isAnonymityBroken(array $recipients, int $paperId): bool
    {
        $paperRoles = $this->directory->paperRoles($this->rvid, $paperId, true);
        [$authorEmails, $reviewerEmails] = $this->participantEmails($paperRoles, $paperId);
        $authors = [];
        $visibleReviewers = [];

        foreach ($recipients as $field => $list) {
            foreach ($list as $index => $recipient) {
                $role = $recipient['uid'] !== null ? ($paperRoles[$recipient['uid']] ?? null) : null;
                $email = self::emailOf($recipient['value']);
                $position = $field . ':' . $index;

                if (in_array($role, self::AUTHOR_ROLES, true) || in_array($email, $authorEmails, true)) {
                    $authors[] = $position;
                }

                $isReviewer = $role === Episciences_Acl::ROLE_REVIEWER || in_array($email, $reviewerEmails, true);

                if ($isReviewer && $field !== 'bcc') {
                    $visibleReviewers[] = $position;
                }
            }
        }

        // One recipient only, author and reviewer at once (a shared mailbox): nobody else learns anything
        $isSameSingleRecipient = count($authors) === 1 && $authors === $visibleReviewers;

        return $authors !== [] && $visibleReviewers !== [] && !$isSameSingleRecipient;
    }

    /**
     * Addresses of the authors and of the reviewers of the paper (accounts, and reviewers invited without account)
     *
     * @param array<int, string> $paperRoles UID => role in the paper
     * @return array{0: list<string>, 1: list<string>}
     */
    private function participantEmails(array $paperRoles, int $paperId): array
    {
        $emailsByUid = $this->directory->accountEmails(array_keys($paperRoles));
        $authorEmails = [];
        $reviewerEmails = $this->directory->temporaryReviewerEmails($this->rvid, $paperId);

        foreach ($paperRoles as $uid => $role) {
            $email = $emailsByUid[$uid] ?? '';

            if ($email !== '' && in_array($role, self::AUTHOR_ROLES, true)) {
                $authorEmails[] = $email;
            } elseif ($email !== '' && $role === Episciences_Acl::ROLE_REVIEWER) {
                $reviewerEmails[] = $email;
            }
        }

        return [$authorEmails, $reviewerEmails];
    }

    /**
     * @return array{message: string, argument: string|int|null}
     */
    private static function error(string $message, string|int|null $argument = null): array
    {
        return ['message' => $message, 'argument' => $argument];
    }
}
