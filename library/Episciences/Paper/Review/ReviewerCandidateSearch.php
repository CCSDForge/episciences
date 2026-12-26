<?php

declare(strict_types=1);

namespace Episciences\Paper\Review;

use Ccsd_User_Models_UserMapper;
use Episciences\Http\PositiveId;
use Episciences\Paper\AssignmentEligibilityService;
use Episciences\User\AccountSuggestions;
use Episciences\User\EmailPolicy;
use Episciences_Paper;
use Episciences_User_Assignment;
use Episciences_User_UserMapper;
use Zend_Db_Statement_Exception;
use Zend_Db_Table_Rowset_Abstract;

/**
 * Searches the accounts of the directory to invite as reviewers of a paper, and keeps the accounts that may be invited
 * (ReviewerCandidateFilter). The collaborators are injectable for testability and default to the real implementations.
 */
final class ReviewerCandidateSearch
{
    /** @var callable(string): list<array<string, mixed>> */
    private $emailLookup;

    /** @var callable(string): list<array<string, mixed>> */
    private $lastnameLookup;

    /** @var callable(Episciences_Paper, list<int>, bool): list<int> */
    private $ineligibleUids;

    /** @var callable(Episciences_Paper): list<int> */
    private $invitedUids;

    /** @var callable(string): list<int> */
    private $uidsByEmail;

    /** @var list<string> */
    private array $ignoredEmails;

    /**
     * @param list<string>|null $ignoredEmails
     */
    public function __construct(
        ?callable $emailLookup = null,
        ?callable $lastnameLookup = null,
        ?callable $ineligibleUids = null,
        ?callable $invitedUids = null,
        ?array $ignoredEmails = null,
        ?callable $uidsByEmail = null,
    ) {
        $this->emailLookup = $emailLookup ?? self::accountsByEmail(...);
        $this->lastnameLookup = $lastnameLookup ?? self::accountsByLastname(...);
        $this->ineligibleUids = $ineligibleUids ?? self::ineligibleReviewerUids(...);
        $this->invitedUids = $invitedUids ?? AssignmentEligibilityService::ongoingReviewerInvitationUids(...);
        $this->ignoredEmails = $ignoredEmails ?? AccountSuggestions::ignoredEmails();
        $this->uidsByEmail = $uidsByEmail ?? self::allUidsByEmail(...);
    }

    /**
     * Active accounts with this address. Without any, the address of an account not activated yet that may not review
     * the paper is answered as the one of an active account: its invitation would be refused once the mail is written.
     */
    public function byEmail(Episciences_Paper $paper, string $email, bool $conflictsEnabled): ReviewerCandidateSearchResult
    {
        $result = $this->select($paper, ($this->emailLookup)($email), $conflictsEnabled);
        if ($result->selection->found || !$this->isAddressOfIneligibleAccount($paper, $email, $conflictsEnabled)) {
            return $result;
        }

        return new ReviewerCandidateSearchResult(
            new ReviewerCandidateSelection(true, [], EmptyCandidateListReason::Ineligible),
            []
        );
    }

    /**
     * Whether an account with this address, activated or not, may not review the paper (contributor, co-author,
     * declared conflict of interest)
     */
    public function isAddressOfIneligibleAccount(Episciences_Paper $paper, string $email, bool $conflictsEnabled): bool
    {
        $uids = ($this->uidsByEmail)($email);

        return $uids !== [] && ($this->ineligibleUids)($paper, $uids, $conflictsEnabled) !== [];
    }

    public function byLastname(Episciences_Paper $paper, string $lastname, bool $conflictsEnabled): ReviewerCandidateSearchResult
    {
        return $this->select($paper, ($this->lastnameLookup)($lastname), $conflictsEnabled);
    }

    /**
     * The accounts found that may be invited to review the paper
     * @param iterable<mixed> $rows accounts found (UID and EMAIL columns at least)
     */
    public function select(Episciences_Paper $paper, iterable $rows, bool $conflictsEnabled): ReviewerCandidateSearchResult
    {
        $accounts = [];
        foreach ($rows as $row) {
            $uid = is_array($row) ? PositiveId::from($row['UID'] ?? null) : null;
            if ($uid !== null) {
                $accounts[$uid] = $row;
            }
        }

        $uids = array_keys($accounts);
        $filter = new ReviewerCandidateFilter(
            (int)$paper->getUid(),
            $this->ignoredEmails,
            $uids === [] ? [] : ($this->ineligibleUids)($paper, $uids, $conflictsEnabled),
            $uids === [] ? [] : ($this->invitedUids)($paper)
        );
        $selection = $filter->apply(array_map(
            static fn(array $account): string => is_string($account['EMAIL'] ?? null) ? $account['EMAIL'] : '',
            $accounts
        ));

        return new ReviewerCandidateSearchResult(
            $selection,
            array_intersect_key($accounts, array_flip($selection->offeredUids))
        );
    }

    /**
     * @param list<int> $uids
     * @return list<int>
     * @throws Zend_Db_Statement_Exception
     */
    private static function ineligibleReviewerUids(Episciences_Paper $paper, array $uids, bool $conflictsEnabled): array
    {
        return AssignmentEligibilityService::ineligibleUids($paper, $uids, $uids, Episciences_User_Assignment::ROLE_REVIEWER, $conflictsEnabled);
    }

    /**
     * Active accounts with this e-mail address. An account not activated yet does not prevent the invitation of a new
     * temporary account: the invitation page offers its owner a new activation link.
     * @return list<array<string, mixed>>
     */
    private static function accountsByEmail(string $email): array
    {
        $mapper = new Ccsd_User_Models_UserMapper();
        $accounts = [];
        foreach (self::rows($mapper->findLoginByEmail($email)) as $login) {
            $details = self::rows($mapper->findByUsernameOrUID($login['USERNAME'] ?? ''));
            if ($details !== []) {
                $accounts[] = $details[0];
            }
        }

        return $accounts;
    }

    /**
     * Every account with this e-mail address, activated or not
     * @return list<int>
     */
    private static function allUidsByEmail(string $email): array
    {
        return array_values((new Ccsd_User_Models_UserMapper())->findUidsByEmail(EmailPolicy::normalize($email)));
    }

    /**
     * Valid accounts with this last name
     * @return list<array<string, mixed>>
     */
    private static function accountsByLastname(string $lastname): array
    {
        return self::rows((new Episciences_User_UserMapper())->findUserByFirstNameAndName($lastname));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(?Zend_Db_Table_Rowset_Abstract $rowSet): array
    {
        return $rowSet === null ? [] : array_values($rowSet->toArray());
    }
}
