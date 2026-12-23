<?php

declare(strict_types=1);

namespace Episciences\Mail\Template;

use Episciences_Mail_TemplatesManager as TemplatesManager;

/**
 * Category, recipients and rank of the mail templates, from their base key (without "custom_").
 * A new template type is added here, at its place in its category: a key which is not listed is
 * displayed last, in the category "Other".
 */
final class TemplateClassification
{
    /** @var array<string, array{TemplateCategory, list<TemplateAudience>}> in display order */
    private const array TEMPLATES = [
        TemplatesManager::TYPE_PAPER_SUBMISSION_AUTHOR_COPY => [TemplateCategory::Submission, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_SUBMISSION_EDITOR_COPY => [TemplateCategory::Submission, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_SUBMISSION_OTHERS_RECIPIENT_COPY => [TemplateCategory::Submission, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_SUBMISSION_UPDATED_AUTHOR_COPY => [TemplateCategory::Submission, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_SUBMISSION_UPDATED_EDITOR_COPY => [TemplateCategory::Submission, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_INBOX_PAPER_SUBMISSION_AUTHOR_COPY => [TemplateCategory::Submission, [TemplateAudience::Author]],
        TemplatesManager::TYPE_INBOX_ANTICIPATED_VERSION_AUTHOR_COPY => [TemplateCategory::Submission, [TemplateAudience::Author]],
        TemplatesManager::TYPE_INBOX_ANTICIPATED_VERSION_EDITOR_COPY => [TemplateCategory::Submission, [TemplateAudience::EditorialTeam, TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_NEW_CONTRIBUTOR_NOTIFICATION => [TemplateCategory::Submission, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_FORMER_CONTRIBUTOR_NOTIFICATION => [TemplateCategory::Submission, [TemplateAudience::Author]],

        TemplatesManager::TYPE_PAPER_EDITOR_ASSIGN => [TemplateCategory::Editors, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_SECTION_EDITOR_ASSIGN => [TemplateCategory::Editors, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_VOLUME_EDITOR_ASSIGN => [TemplateCategory::Editors, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_SUGGESTED_EDITOR_ASSIGN => [TemplateCategory::Editors, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_EDITOR_UNASSIGN => [TemplateCategory::Editors, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_EDITOR_REFUSED_MONITORING => [TemplateCategory::Editors, [TemplateAudience::EditorialTeam, TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_COI_UNASSIGN_CHIEF_EDITOR_COPY => [TemplateCategory::Editors, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_COI_UNASSIGN_OTHER_EDITORS_COPY => [TemplateCategory::Editors, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_ASK_OTHER_EDITORS => [TemplateCategory::Editors, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_SUGGEST_ACCEPTATION => [TemplateCategory::Editors, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_SUGGEST_REFUSAL => [TemplateCategory::Editors, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_SUGGEST_NEW_VERSION => [TemplateCategory::Editors, [TemplateAudience::EditorialTeam]],

        TemplatesManager::TYPE_PAPER_REVIEWER_INVITATION_KNOWN_REVIEWER => [TemplateCategory::Reviewing, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_PAPER_REVIEWER_INVITATION_KNOWN_USER => [TemplateCategory::Reviewing, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_PAPER_REVIEWER_INVITATION_NEW_USER => [TemplateCategory::Reviewing, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_PAPER_REVIEWER_ACCEPTATION_REVIEWER_COPY => [TemplateCategory::Reviewing, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_PAPER_REVIEWER_ACCEPTATION_EDITOR_COPY => [TemplateCategory::Reviewing, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_REVIEWER_REFUSAL_REVIEWER_COPY => [TemplateCategory::Reviewing, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_PAPER_REVIEWER_REFUSAL_EDITOR_COPY => [TemplateCategory::Reviewing, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_REVIEWER_REMOVAL => [TemplateCategory::Reviewing, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_PAPER_UPDATED_RATING_DEADLINE => [TemplateCategory::Reviewing, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_PAPER_REVIEWED_REVIEWER_COPY => [TemplateCategory::Reviewing, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_PAPER_REVIEWED_EDITOR_COPY => [TemplateCategory::Reviewing, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_NEW_VERSION_REVIEWER_REINVITATION => [TemplateCategory::Reviewing, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_PAPER_TMP_VERSION_REVIEWER_REASSIGN => [TemplateCategory::Reviewing, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_REVIEWER_PAPER_ACCEPTED_STOP_PENDING_REVIEWING => [TemplateCategory::Reviewing, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_REVIEWER_PAPER_REVISION_REQUEST_STOP_PENDING_REVIEWING => [TemplateCategory::Reviewing, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_REVIEWER_PAPER_REFUSED_REQUEST_STOP_PENDING_REVIEWING => [TemplateCategory::Reviewing, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_REVIEWER_PAPER_PUBLISHED_REQUEST_STOP_PENDING_REVIEWING => [TemplateCategory::Reviewing, [TemplateAudience::Reviewer]],

        TemplatesManager::TYPE_PAPER_REVISION_REQUEST => [TemplateCategory::Revision, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_MINOR_REVISION_REQUEST => [TemplateCategory::Revision, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_MAJOR_REVISION_REQUEST => [TemplateCategory::Revision, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_REVISION_ANSWER => [TemplateCategory::Revision, [TemplateAudience::EditorialTeam, TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_TMP_VERSION_SUBMITTED => [TemplateCategory::Revision, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_NEW_VERSION_TEMPORARY_SUBMISSION_AUTHOR => [TemplateCategory::Revision, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_NEW_VERSION_SUBMITTED => [TemplateCategory::Revision, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_NEW_VERSION_SUBMISSION_AUTHOR => [TemplateCategory::Revision, [TemplateAudience::Author]],

        TemplatesManager::TYPE_PAPER_ACCEPTED => [TemplateCategory::Decision, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_ACCEPTED_EDITORS_COPY => [TemplateCategory::Decision, [TemplateAudience::EditorialTeam, TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_ACCEPTED_TMP_VERSION => [TemplateCategory::Decision, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_ACCEPTED_TMP_VERSION_MANAGERS_COPY => [TemplateCategory::Decision, [TemplateAudience::EditorialTeam, TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_ACCEPTED_ASK_FINAL_AUTHORS_VERSION => [TemplateCategory::Decision, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_REFUSED => [TemplateCategory::Decision, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_REFUSED_EDITORS_COPY => [TemplateCategory::Decision, [TemplateAudience::EditorialTeam, TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_PUBLISHED_AUTHOR_COPY => [TemplateCategory::Decision, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_PUBLISHED_EDITOR_COPY => [TemplateCategory::Decision, [TemplateAudience::EditorialTeam, TemplateAudience::CopyEditor]],

        TemplatesManager::TYPE_PAPER_COPY_EDITOR_ASSIGN => [TemplateCategory::CopyEditing, [TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_COPY_EDITOR_ASSIGN_EDITOR_COPY => [TemplateCategory::CopyEditing, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_COPY_EDITOR_ASSIGN_AUTHOR_COPY => [TemplateCategory::CopyEditing, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_COPY_EDITOR_UNASSIGN => [TemplateCategory::CopyEditing, [TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_CE_WAITING_FOR_AUTHOR_SOURCES_AUTHOR_COPY => [TemplateCategory::CopyEditing, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_CE_WAITING_FOR_AUTHOR_SOURCES_EDITOR_COPY => [TemplateCategory::CopyEditing, [TemplateAudience::EditorialTeam, TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_CE_AUTHOR_SOURCES_DEPOSED_RESPONSE_AUTHOR_COPY => [TemplateCategory::CopyEditing, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_CE_AUTHOR_SOURCES_DEPOSED_RESPONSE_COPYEDITORS_AND_EDITORS_COPY => [TemplateCategory::CopyEditing, [TemplateAudience::EditorialTeam, TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_CE_WAITING_FOR_AUTHOR_FORMATTING_AUTHOR_COPY => [TemplateCategory::CopyEditing, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_CE_WAITING_FOR_AUTHOR_FORMATTING_EDITOR_AND_COPYEDITOR_COPY => [TemplateCategory::CopyEditing, [TemplateAudience::EditorialTeam, TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_CE_AUTHOR_VERSION_FINALE_DEPOSED_AUTHOR_COPY => [TemplateCategory::CopyEditing, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_CE_AUTHOR_VERSION_FINALE_DEPOSED_EDITOR_AND_COPYEDITOR_COPY => [TemplateCategory::CopyEditing, [TemplateAudience::EditorialTeam, TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_CE_ACCEPTED_FINAL_VERSION_AUTHOR_COPY => [TemplateCategory::CopyEditing, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_CE_ACCEPTED_FINAL_VERSION_COPYEDITOR_AND_EDITOR_COPY => [TemplateCategory::CopyEditing, [TemplateAudience::EditorialTeam, TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_CE_REVIEW_FORMATTING_DEPOSED_AUTHOR_COPY => [TemplateCategory::CopyEditing, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_CE_REVIEW_FORMATTING_DEPOSED_EDITOR_AND_COPYEDITOR_COPY => [TemplateCategory::CopyEditing, [TemplateAudience::EditorialTeam, TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_FORMATTED_BY_JOURNAL_WAITING_AUTHOR_VALIDATION => [TemplateCategory::CopyEditing, [TemplateAudience::Author]],

        TemplatesManager::TYPE_PAPER_COMMENT_FROM_REVIEWER_TO_CONTRIBUTOR_AUTHOR_COPY => [TemplateCategory::Messages, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_COMMENT_FROM_REVIEWER_TO_CONTRIBUTOR_EDITOR_COPY => [TemplateCategory::Messages, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_COMMENT_ANSWER_REVIEWER_COPY => [TemplateCategory::Messages, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_PAPER_COMMENT_ANSWER_EDITOR_COPY => [TemplateCategory::Messages, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_COMMENT_FROM_EDITOR_TO_AUTHOR_AUTHOR_COPY => [TemplateCategory::Messages, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_COMMENT_FROM_AUTHOR_TO_EDITOR_EDITOR_COPY => [TemplateCategory::Messages, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_COMMENT_FROM_AUTHOR_TO_EDITOR_COAUTHOR_COPY => [TemplateCategory::Messages, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_COMMENT_BY_EDITOR_EDITOR_COPY => [TemplateCategory::Messages, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_AUTHOR_COMMENT_EDITOR_COPY => [TemplateCategory::Messages, [TemplateAudience::EditorialTeam]],

        TemplatesManager::TYPE_PAPER_DELETED_AUTHOR_COPY => [TemplateCategory::Withdrawal, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_DELETED_EDITOR_COPY => [TemplateCategory::Withdrawal, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_DELETED_REVIEWER_COPY => [TemplateCategory::Withdrawal, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_PAPER_ABANDON_PUBLICATION_BY_AUTHOR_AUTHOR_COPY => [TemplateCategory::Withdrawal, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_ABANDON_PUBLICATION_AUTHOR_COPY => [TemplateCategory::Withdrawal, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_ABANDON_PUBLICATION_EDITOR_COPY => [TemplateCategory::Withdrawal, [TemplateAudience::EditorialTeam, TemplateAudience::CopyEditor]],
        TemplatesManager::TYPE_PAPER_ABANDON_PUBLICATION_NO_ASSIGNED_EDITORS => [TemplateCategory::Withdrawal, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_PAPER_ABANDON_PUBLICATION_REVIEWER_REMOVAL => [TemplateCategory::Withdrawal, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_PAPER_CONTINUE_PUBLICATION_AUTHOR_COPY => [TemplateCategory::Withdrawal, [TemplateAudience::Author]],
        TemplatesManager::TYPE_PAPER_CONTINUE_PUBLICATION_EDITOR_COPY => [TemplateCategory::Withdrawal, [TemplateAudience::EditorialTeam]],

        TemplatesManager::TYPE_REMINDER_UNANSWERED_REVIEWER_INVITATION_REVIEWER_VERSION => [TemplateCategory::Reminders, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_REMINDER_UNANSWERED_REVIEWER_INVITATION_EDITOR_VERSION => [TemplateCategory::Reminders, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_REMINDER_EXPIRED_REVIEWER_INVITATION_EDITOR_VERSION => [TemplateCategory::Reminders, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_REMINDER_BEFORE_RATING_DEADLINE_REVIEWER_VERSION => [TemplateCategory::Reminders, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_REMINDER_BEFORE_RATING_DEADLINE_EDITOR_VERSION => [TemplateCategory::Reminders, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_REMINDER_AFTER_RATING_DEADLINE_REVIEWER_VERSION => [TemplateCategory::Reminders, [TemplateAudience::Reviewer]],
        TemplatesManager::TYPE_REMINDER_AFTER_RATING_DEADLINE_EDITOR_VERSION => [TemplateCategory::Reminders, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_REMINDER_BEFORE_REVISION_DEADLINE_AUTHOR_VERSION => [TemplateCategory::Reminders, [TemplateAudience::Author]],
        TemplatesManager::TYPE_REMINDER_BEFORE_REVISION_DEADLINE_EDITOR_VERSION => [TemplateCategory::Reminders, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_REMINDER_AFTER_REVISION_DEADLINE_AUTHOR_VERSION => [TemplateCategory::Reminders, [TemplateAudience::Author]],
        TemplatesManager::TYPE_REMINDER_AFTER_REVISION_DEADLINE_EDITOR_VERSION => [TemplateCategory::Reminders, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_REMINDER_NOT_ENOUGH_REVIEWERS_EDITOR_VERSION => [TemplateCategory::Reminders, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_REMINDER_SUBMITTED_ARTICLE_CHIEF_EDITOR_VERSION => [TemplateCategory::Reminders, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_REMINDER_REVIEWED_ARTICLE_CHIEF_EDITOR_VERSION => [TemplateCategory::Reminders, [TemplateAudience::EditorialTeam]],
        TemplatesManager::TYPE_REMINDER_ARTICLE_BLOCKED_IN_ACCEPTED_STATE_CHIEF_EDITOR_VERSION => [TemplateCategory::Reminders, [TemplateAudience::EditorialTeam]],

        TemplatesManager::TYPE_USER_REGISTRATION => [TemplateCategory::Accounts, [TemplateAudience::AccountOwner]],
        TemplatesManager::TYPE_USER_LOST_LOGIN => [TemplateCategory::Accounts, [TemplateAudience::AccountOwner]],
        TemplatesManager::TYPE_USER_LOST_PASSWORD => [TemplateCategory::Accounts, [TemplateAudience::AccountOwner]],
        TemplatesManager::TYPE_USER_PASSWORD_CHANGED => [TemplateCategory::Accounts, [TemplateAudience::AccountOwner]],
        TemplatesManager::TYPE_USER_EMAIL_CHANGE_CONFIRMATION => [TemplateCategory::Accounts, [TemplateAudience::AccountOwner]],
        TemplatesManager::TYPE_USER_EMAIL_CHANGE_REQUESTED => [TemplateCategory::Accounts, [TemplateAudience::AccountOwner]],
        TemplatesManager::TYPE_USER_EMAIL_CHANGED => [TemplateCategory::Accounts, [TemplateAudience::AccountOwner]],
        TemplatesManager::TYPE_USER_EMAIL_CHANGED_BY_ADMINISTRATOR => [TemplateCategory::Accounts, [TemplateAudience::AccountOwner]],
        TemplatesManager::TYPE_USER_EMAIL_CHANGED_NEW_ADDRESS => [TemplateCategory::Accounts, [TemplateAudience::AccountOwner]],
    ];

    public static function categoryOf(string $baseKey): TemplateCategory
    {
        return self::TEMPLATES[$baseKey][0] ?? TemplateCategory::Other;
    }

    /**
     * @return list<TemplateAudience>
     */
    public static function audiencesOf(string $baseKey): array
    {
        return self::TEMPLATES[$baseKey][1] ?? [];
    }

    public static function rankOf(string $baseKey): int
    {
        $rank = array_search($baseKey, array_keys(self::TEMPLATES), true);

        return $rank === false ? count(self::TEMPLATES) : $rank;
    }
}
