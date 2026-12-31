# Change Log

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/)
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

<!--
### Added
### Changed
### Deprecated
### Fixed
### Removed
### Security
### Performances
-->

## Archives

- [2025](changelogs/CHANGELOG-2025.md)
- [2024](changelogs/CHANGELOG-2024.md)
- [2023](changelogs/CHANGELOG-2023.md)
- [2022](changelogs/CHANGELOG-2022.md)
- [2021](changelogs/CHANGELOG-2021.md)

## Unreleased

### Added

- Temporary versions: the files are listed in the "Files" panel, on the same pages as those of a version from a repository, and the manuscript can be designated among them, whatever its format (from the page of the paper or its management page; `Episciences\Paper\TemporaryVersion\ManuscriptDesignation`). The header of the paper has a "Download manuscript" button, like the "Download article" one of the other versions, instead of the list of the files. The files are only linked for the users who may read them. The only file of a version is its manuscript; among several files without a choice, there is none. The manuscript lookup prepared for the similarity check (`episciences:manuscript:probe`) returns the designated manuscript instead of nothing for these versions. User guide: `docs/user-guide-main-file.en.md` (and `.fr.md`).
- [#1207](https://github.com/CCSDForge/episciences/pull/1207): Reviewer statistics dashboards (`Episciences\Reviewer\StatsQuery`), linked from the user dashboard:
  - `/reviewersstats` for the journal managers: one row per reviewer (grouped by e-mail across registered and account-less invitations) with pending invitations, reviews in progress, completed and overdue reviews, maximum delay, reminders sent, last invitation and report dates, response and acceptance rates, and average review time. Sortable, paginated, limited to a rolling history of 24 months at most (GDPR), and filterable by name/e-mail (with reviewer suggestions opening the reviewer's page), period, pending invitations, reviews in progress, overdue reviews and "only the papers I am responsible for". Editors when `encapsulateEditors` is on, and users who are only guest editors, only see the reviewers of the papers they are currently assigned to. Nobody sees the reviewers of the papers they submitted or co-author and, when conflicts of interest are enabled, editorial staff only see the papers they confirmed having no conflict with (administrators without an editorial role: every paper except those they declared a conflict with).
  - A per-reviewer detail page: the reviewer's account (shared profile card) and every invitation grouped by paper and version, with replaced attempts hidden behind a toggle.
  - `/myreviewstats` for reviewers: their own statistics in the journal, over their whole history and over the 24 months the journal sees, with how each figure is computed and who can see these statistics.
  - `/paper/ratings` (My reviews): simplified for reviewers. Tabs (all, to do, completed, and the statistics page above) replace the filter panel, the table is reduced to the paper, the review with its delay or the date of the report, the deadline and the next action, with a link to the published article; search and pages only appear beyond 10 rows. Its next pages no longer repeat the first one, and the "Reviews in progress" menu entry also lists the reviews to start.
  - User dashboard: the "My reviews" panel lists what is left to do first, with the number of overdue reviews, the labels of the list and a button to the reviews to do; the link to the reviewer statistics joins the "Assigned articles" panel of the editors who do not manage the journal.
  - User guide: `docs/user-guide-reviewer-statistics.en.md` (and `.fr.md`).
  - Data-model pitfalls behind these numbers (stale statuses, invitation rows inserted on every state change, reports not tied to an assignment attempt) are documented in `docs/reviewer-assignments-data-model.md`.
- [#1207](https://github.com/CCSDForge/episciences/pull/1207): Shared user profile card (`user/profile_card.phtml`, view model `Episciences\User\ProfileCard`), used by the profile page, the profile dialog, the "My account" dashboard panel and the reviewer statistics detail page: avatar (photo, else initials), ORCID, affiliations, web sites, social media and roles in the journal; e-mail, language, registration date and biography are only shown to the person themself and to the secretaries, chief editors, administrators and (unless `encapsulateEditors` is on) editors of a journal they hold a role in; never to guest editors.
- [#1582](https://github.com/CCSDForge/episciences/pull/1582): Accessibility statement page (`/accessibility`) on journal websites, rendered from Markdown in French and English, linked from the journal footer ("Accessibility: non-compliant").
- [#1544](https://github.com/CCSDForge/episciences/pull/1544): User profiles: a profile link opens the profile card in a dialog (photo, ORCID, roles, affiliations, web sites) instead of a new tab; a modified click (Ctrl, Cmd, middle button) still opens the profile page. Profile links and photos use the public identifier of the account, and are shown only to the visitors who may see the profile.
- COAR Notify inbox (`notify:process-inbox`): a new version deposited on an open archive while the article is being processed, before the journal has asked for it, is no longer marked as outdated. The notification gets a new status, `Notification::STATUS_UNSOLICITED` (-3): the version is not imported and the notification is never processed again, as an anticipated version is not necessarily the one the journal will expect. While the paper is still processed by the journal, two new automatic templates tell the author (co-authors in copy) that the version was not taken into account, and the editors and copy editors of the paper (according to the journal's notification settings) that an anticipated version exists on the open archive: `inbox_anticipated_version_author_copy` and `inbox_anticipated_version_editor_copy`. The author is invited to contact the journal, and the editors to contact the author, or the Episciences support team to have the version taken into account (new mail tag `%%EPISCIENCES_SUPPORT_EMAIL%%`, filled from `EPISCIENCES_SUPPORT`). `STATUS_OUTDATED` is now kept for versions that are not newer than the journal's one. Run `src/mysql/2026-11-27-insert-inbox-anticipated-version-mail-templates.sql`. See `docs/user-guide-anticipated-version.en.md`.
- `doi:manage --all`: registers (`--request`) or checks (`--check`) the pending DOIs of every active journal in a single process, for a cron run every minute under `flock`. A failing journal does not stop the next ones; the exit code is `1` as soon as one journal fails. Every log line carries the code of the journal. Each journal is processed under a lock per action, so a manual `--rvcode X --request --force` and the cron never send the same DOIs twice. `--all` refuses to run with the `RVCODE` environment variable set.
- `doi:manage --force`: skips the confirmation asked above 20 DOIs (`--request`, `--update`, `--retry-failed`). Without it, a non-interactive run (cron) leaves these DOIs pending and logs a warning at every run.
- [#1473](https://github.com/CCSDForge/episciences/pull/1473): Proceedings volume DOIs are deposited to Crossref: `doi:manage --request --volumes` sends the volumes whose DOI is assigned (conference and proceedings metadata, without the papers) and `doi:manage --check --volumes` marks them registered once Crossref confirms them; both work with `--all` and `--force`, for a cron run. The DOI is claimed under a journal-wide lock shared with the volume form, then checked with the same journal and prefix rules as a paper registration (`DoiDepositGuard::checkProceedingsDoi()`): a refused, failed or rejected deposit is logged as an error and makes the run exit with code 1, without stopping the other volumes and journals. The volume form can no longer change a DOI once it is saved (`assigned`, `requested`, `public`). A deposit refused before the upload or rejected by Crossref becomes `failed` (new status, shown as "Dépôt à reprendre"): the cron no longer sends it, the form unlocks the DOI, saving the volume queues it again. A failed upload goes back to `assigned` for the next run. A DOI that Crossref still does not know one hour after its claim (process stopped before the upload) is sent again. Run `src/mysql/2026-12-02-alter-doi_queue_volumes-failed-status.sql` before deploying and before enabling the cron: it sets aside as `failed` the DOIs queued by the former volume form, so that they are not deposited without a decision. The XML (`Episciences\Volume\CrossrefVolumeExporter`, schema 5.3.1) is the one of `/volume/export/id/{vid}`, now with the XML declaration, the landing page of the current front-end, the journal publisher and its location, the title language and the volume editors; the public export no longer shows the depositor email.
- [#1473](https://github.com/CCSDForge/episciences/pull/1473): Volume form, proceedings: conference fields and DOI grouped in a fieldset, server-side checks (name and dates required, end date not before the start date, DOI suffix limited to Crossref-safe characters and unique in the journal), errors next to each field and in a summary at the top of the form, live preview of the DOI with its deposit status, link to preview the Crossref XML. `public/js/volume/confproceeding.js` rewritten without jQuery.
- Paper license: the license form offers "No license (protected by copyright)", for a paper that the journal publishes without license (e.g. a copyright notice of the publisher only). The choice is recorded in the paper history; the license of the repository no longer replaces it, the paper is displayed and exported without license (the repository rights are no longer shown in its place), and the "missing license" alert is no longer shown; the paper management page shows "No license (protected by copyright)" as plain text, not a link, which tells it apart from a missing license. Choosing a license afterwards replaces it. The HAL copyright notice is shown the same way on the paper management page, but keeps the "missing license" alert, which says that the repository states "protected by copyright".
- [#426](https://github.com/CCSDForge/episciences/issues/426), [#1537](https://github.com/CCSDForge/episciences/pull/1537), [#1593](https://github.com/CCSDForge/episciences/pull/1593): Configurable submission checklist per journal. Journal settings > Submission checklist: a journal keeps the default checklist (the two statements shown until now, stored once for the portal in `REVIEW_SETTING`, `RVID = 0`) or writes its own (up to 10 statements, with a required text in each language of the journal among English and French, 2000 characters per text, line breaks not counted; authors see the text of the interface language, or the other one when it is empty, e.g. after a language was added to the journal), stored as JSON in `REVIEW_SETTING` (`submissionChecklist`), no new table. Authors must tick every statement to submit a paper or a new version. The editor shows a live preview of the list as authors will see it, where the order is changed (drag handle, or up / down arrows from the keyboard); its blocks fold (Bootstrap collapse) and open on errors; each text has a character counter; deleting a statement asks for confirmation and shows its first words. Statements can contain **bold**, *italic* and links (formatting buttons; small Markdown subset stored as typed, rendered by `league/commonmark` then filtered by HTMLPurifier: only `<strong>`, `<em>` and http(s) links, opened in a new tab; typed HTML is shown as text, other links are refused). Deleting every statement, or saving a list identical to the default one, goes back to the default checklist. Run `src/mysql/2026-11-27-submission-checklist-default.sql` once to store the default checklist; without it, the same two statements are read from the code and translation files.
- [#480](https://github.com/CCSDForge/episciences/issues/480): Automatic reminders: new "Expired reviewer invitation" type (`Episciences_Mail_Reminder::TYPE_EXPIRED_INVITATION`), sent to the editorial team when a reviewer invitation has expired without an answer (neither accepted, declined nor cancelled), so that they invite the reviewer again or someone else. It is sent a given number of days after the expiration date of the invitation (at least 1 day), then every *n* days if a repetition is set, as long as the editorial team has not acted on the expired invitation: re-invited the reviewer ("Re-invite this reviewer" in the reviewer menu; the same reviewer invited under another identity, a new temporary account or the account created since, counts as another reviewer), removed them (the reviewer menu now offers "Remove this reviewer" on an expired invitation) or accepted the invitation on their behalf. The expired invitation of a reviewer invited again since stays displayed, but its menu no longer offers to re-invite the reviewer, accept the invitation on their behalf or remove them: these actions are on the newer invitation; its removal, which would cancel the new invitation or the review, and its acceptance on the reviewer's behalf, which would bypass the new invitation, are refused. Another reviewer invited on the paper does not stop it: they may be an additional reviewer as well as a replacement. When the paper is already reviewed (enough reports), only the first reminder is sent. Only submitted, waiting for reviewing, being reviewed and reviewed papers are reminded, and an invitation is reminded at most 90 days after its expiration date, so that a journal that turns the reminder on is not sent a reminder for every invitation that expired long ago; a delay of more than 90 days never sends a reminder, as the delay help and the reminder name in the reminders list say. The recipient is chosen per reminder: the editors assigned to the paper, the chief editors or the editorial secretaries of the journal (create one reminder per role to notify several of them); chief editors and secretaries who are authors or co-authors of the paper, or who have not declared "no conflict" when conflicts of interest are enabled, are left out, and a person holding several roles receives it only once. No reviewer copy is sent, the invitation link being no longer valid; the invited reviewer who is also an assigned editor, a chief editor or a secretary receives it in that role (nothing is asked of them as a reviewer anymore), unlike the other reminders about a reviewer. The mail gives the reviewer, the invitation and expiration dates, and a link to the paper management page; its template, `reminder_expired_reviewer_invitation_editor_version`, is shared by the three roles. Run `src/mysql/2026-12-08-insert-expired-reviewer-invitation-reminder-template.sql`.
- [#1576](https://github.com/CCSDForge/episciences/issues/1576): Refusal mail templates: a journal can add up to 10 variants of its refusal template (Mails > Templates), each with a refusal type (after review, desk reject, other). The refusal form then offers the choice of the template, which fills in the subject and the message, and the refusal type and the name of the variant are recorded in the paper history. **Migration to run before the deployment**: `src/mysql/2026-12-23-alter-mail-template-refusal-variants.sql`.

### Changed

- [#518](https://github.com/CCSDForge/episciences/issues/518): Paper management: a co-author who also has an editorial role in the journal follows the same rules as the submitter, whether or not the journal uses conflicts of interest. The paper management page and the paper history send them to the paper page, and the paper list and its filters, the files and the rating reports are aligned. The rule applies to every version of the paper. A co-author still sees the volume and the section of the paper in the list, as on the paper page, without being able to change them.
- Answer to a revision request with a temporary version: at least one file is now required. Without any, nothing is recorded: the form says so and keeps the comment. The other answers do not change.
- Files of a paper: the primary file is chosen in one click in the list of files, instead of a form in a popover, and is shown by a text label, also for a file without a checksum; without a choice, the label is on the largest PDF, the one already used. The result is announced to screen readers. `public/js/paper/edit_master_file.js` rewritten without jQuery; the `paper/getmasterfileform` action and the `masterFileFormSelect` view helper are removed.
- [#1405](https://github.com/CCSDForge/episciences/pull/1405): Cancelling a reviewer assignment and its invitation (paper accepted, publication abandoned, reviewer removed) is done in one place, in one transaction: a failure no longer leaves the invitation cancelled without its assignment (`Episciences_User_AssignmentsManager::cancelReviewerAssignment()`).
- Statistics page, charts: each indicator has its own colour, instead of a colour given by its position: accepted, refused and published papers have the colour of their status in the application, the delays have two others. Submissions by repository: HAL, arXiv and Zenodo keep the same colour in every journal, bioRxiv and medRxiv have two shades of the same one; beyond 10 repositories, the smallest ones are added up as "Others"; the page of a year shows a sorted bar by repository with submissions. The table view and the CSV export still list every repository. A chart without any data is replaced by the message "No data available."; the panel of the delays is always shown, and gives the values above the bars, clear of the legend, when there is a single year (a delay of 0 day has no visible bar).
- Journals that encapsulate their editors but not their copy editors: a user with both roles now only accesses the files, the review reports and the pages of the papers assigned to them, as already on the paper management page. To give them access to another paper, assign it to them.
- Review report attachments: the author of a paper follows the author rules, whatever their other roles in the journal, as on the paper page.
- [#1207](https://github.com/CCSDForge/episciences/pull/1207): The profile page and the "My account" dashboard panel now use the shared profile card: the ORCID iD is shown in full and users without a photo get their initials instead of a placeholder.
- [#1207](https://github.com/CCSDForge/episciences/pull/1207): Add an `AID_SENDING_DATE` index on `USER_INVITATION` (`AID`, `SENDING_DATE`), the join column to `USER_ASSIGNMENT`: run `src/mysql/2026-07-12-add-user-invitation-aid-index.sql` when deploying.
- Exports (TEI, Dublin Core, Crossref) and volume pages: the names of the contributor and of the volume editors are read from the local `USER` table, no longer from the CAS database. A contributor without a local account is no longer named in the exports.
- Crossref metadata updates: when the bibliographic reference API gives no usable answer (timeout, connection error, HTTP 5xx, access refused, unreadable answer), the update is held back instead of being sent without the references. The worker retries it 5 times, then keeps it in `messenger_failed`; an update sent with `doi:manage --update` must be run again.
- zbJATS export: the references follow the `BIBLIOREF` `ENABLE` setting and the PDF URL of the new front-end, like the Crossref export; they are only requested for a paper published or ready to publish.
- [#1664](https://github.com/CCSDForge/episciences/pull/1664): Reviewer invitation: the account search (by e-mail address or by name) and the account suggestions list the accounts that can be invited to review the paper; the search field has a label, results are announced to screen readers, the rows of the account lists can be selected with the keyboard, and a failed search shows a translated message in the form. An account not activated yet is not offered, and does not prevent the invitation of its owner as a new reviewer. A new reviewer is only invited once the search of the e-mail address has found no active account, and a late answer to a search no longer applies to values changed since.
- [#1695](https://github.com/CCSDForge/episciences/pull/1695): Email templates and available tags (`administratemail/templates`, `administratemail/tagslist`): both pages show the same templates of the journal, grouped by step of the workflow, with a table of contents, a search, filters (recipient, customised templates) kept in the URL, and tabs leading from one to the other without losing the filters. A template can also be edited from the tags page. The tabs of the journal settings are now a shared component: the front-end assets must be rebuilt.
- [#1576](https://github.com/CCSDForge/episciences/issues/1576): Mail template form (Mails > Templates): languages named in full, without flag, and no tab for a journal with one language; tabs usable with the keyboard, fields with the usual style, labels and editor announced by assistive technologies, available tags copied with one click, layout adapted to small screens.
- [#1660](https://github.com/CCSDForge/episciences/pull/1660): Mail attachments open for the user writing the mail, for the editorial team members who see the mail in the mail history, and for the users who manage the paper the mail was sent from.
- [#1289](https://github.com/CCSDForge/episciences/pull/1289): The assignment checks on a previous version no longer load the whole latest version (only its identifiers), and are skipped for anonymous visitors.
- [#1661](https://github.com/CCSDForge/episciences/pull/1661): Paper files and the removal of a submission look the paper up in the current journal, in every context.
- [#1637](https://github.com/CCSDForge/episciences/pull/1637): Paper license form: the current license of the paper, offered even when it is neither recommended nor allowed by the journal so that it is not lost, is now labelled "current license, outside the offered licenses".
- [#1630](https://github.com/CCSDForge/episciences/pull/1630): Paper management, website, export and public feeds: editorial decisions, reviewer invitations, conflict-of-interest declarations, volumes, sections, co-authors, linked data and graphical abstracts follow the editorial rules and journal scope of the paper; website translations, custom page files, background style uploads, navigation links and types, menu resets and news validate submitted values and escape menu output; the TEI export omits the contributor e-mail address; OAI-PMH filters list published records only with strict calendar dates, search restricts sort fields and page numbers, public sitemap and arXiv feeds are cached, and unused guest access entries are removed.
- [#1628](https://github.com/CCSDForge/episciences/pull/1628): Adding an account from the directory is reserved to user managers; mail templates accept the journal languages and template fields only; journal headers keep image logos only; new custom page permalinks use lowercase letters, digits and hyphens; reviewers write their rating report from their own invitation; authors edit their cover letter from the paper page; document attachments of a paper are handled by its author and its editorial staff.
- "Cited by": citing works now also come from OpenAlex (including citations of the arXiv preprint), merged with OpenCitations without duplicates (`enrichment:citations`). A preprint and its published version count once, while a conference paper and its extended journal version stay two works. When one of the two sources fails, the other one is used alone and never shortens the stored list. The type of the citing works (journal article, proceedings article, book chapter) is filled again, so proceedings get their event place.
- Journal settings page (`review/settings`): the settings are grouped in thematic sections (journal identity, contacts and emails, submission, reviewing, editorial decisions, conflicts of interest, notifications, volumes and special issues, copy editing, statistics…), each with a description, and every field shows its help text under it instead of a tooltip. The page explains when a change takes effect, has a table of contents, a sticky save button, a warning before leaving with unsaved changes and a focus on the first field in error; settings without effect given the value of the setting they depend on are dimmed. The ISSN format and the minimum number of reviews are validated, and a group of checkboxes left unchecked is saved as an empty list. The page sums up the DOI settings and the licenses (allowed licenses listed by name), and is linked to the DOI settings and licenses pages with tabs; those pages also get the unsaved changes warning. DOI settings: the DOI prefix is validated, a DOI format is required, every tag is listed with an example and the DOI built with the format being typed is previewed. See `docs/user-guide-journal-settings.en.md`.
- Paper page: the "Delete the submission" button opens a confirmation dialog naming the paper and the consequences of the deletion, which cannot be undone; the removal action has tighter request checks.
- Mail forms (paper management modals, mailing page): recipients (To, Cc, Bcc) are searched on the server as you type (from 2 characters, by name, username or email address), instead of being loaded with the page. The participants of the paper are suggested first, then the editorial team; the suggested users follow the role of the sender and the journal settings. Addresses can be typed or pasted (separated by commas, semicolons or new lines) and are checked when the mail is sent (at most 100 recipients in all; above 50, the form warns that the mail goes to many people at once), where an address of a journal user is recognized as this user. A click in an empty field, its arrow or the Down arrow key opens the same list on the participants of the paper and the editorial groups; a group lists its members, which can be added one by one or all at once (a group too large to be listed whole says so, and is not offered whole), and the list stays open to add several recipients. The recipients already chosen are shown as such. The former "Choose" button and its contacts window are removed. A warning, with a button moving the reviewers to Bcc, is shown when an author and a reviewer of the paper are both in To or Cc; such a mail is not sent, and its send button stays without effect while the warning is shown. A field refuses a recipient beyond these limits, with a message. In the modal of the paper page, a mail that cannot be sent keeps the form as typed, with the reasons above it; a sent mail closes the modal without asking for a confirmation and is confirmed by a notification, the paper history being refreshed. Closing the modal no longer reloads the page. The recipients fields, the suggestions, the chosen recipients and their remove buttons can be used with the keyboard and screen readers. The suggestions show the roles with the colors of the users list. The recipient given by a "Contact" link is prefilled only when the sender may find them with the search, and a mail about a paper is only sent by a user who may manage this paper. The mails of the paper status modals get the same checks of their Cc and Bcc recipients; when they do not pass, the mail goes to its main recipient only, and a message tells the sender why the copies were not sent. In French, the Bcc field is named "Cci".
- Role tags (users list, mail recipients, mailing lists): the colors of the chief editor, administrator, editor, guest editor, secretary, copy editor, webmaster, editorial board, handling editor, former member and guest tags are adjusted so that their text is readable (contrast of at least 4.5:1).
- Account passwords: a new password (account creation, change from the profile, reset link) must have at least 12 characters (was 7), must not contain the username, the e-mail address (or a long part of it) nor the site name, and must be hard to guess: zxcvbn score 4 (`bjeavons/zxcvbn-php`), which refuses "common word + year + punctuation" passwords and accepts a phrase of a few words or 12 random characters; existing passwords keep working. A live strength meter shows the rules with their state, a strength level and advice while typing, and whether the confirmation matches; it is computed in the browser only (`@zxcvbn-ts`, loaded on first use; its word lists differ from the server's, so it is a guide and the server decides), the password is never sent nor stored, and screen readers are told the result once typing pauses. The password fields tell browsers and password managers whether they expect a new or the current password, tie their help and error messages to the field, and get a show/hide button. The reset page names the account the link is for, gives its username to password managers, and leads to the login page once done or to a new link when the link no longer works. Changing the password from the profile shows its errors on the field concerned, and refuses a new password identical to the current one. On the password change page, the strength meter also shows the rule "different from the current password" and checks it while typing; the error on a wrong current password is translated in English.
- Forms protected by a CSRF token: an expired or missing token now gives "This form has expired for security reasons. Please submit it again." instead of "The two given tokens do not match".
- Account passwords: once the password of an account has been changed, from the profile, with a reset link or with an account setup link of an account already active, a notice is sent to the address of the account in its language (new `user_password_changed` template: date, IP address, link to request a new password, support address of the journal). Migration: `src/mysql/2026-11-28-insert-password-changed-mail-template.sql`.
- Journal sites: the papers feed (`/rss/papers`) is now the RSS feed of the Episciences API (`/api/feed/rss/{journal code}`), served unchanged under the journal URL, and a new `/rss/atom` URL serves its Atom feed (`/api/feed/atom/{journal code}`); both are cached for three hours; when the API cannot provide a feed (error, timeout, answer that is not a feed of the expected format), the last valid copy is served for 30 days, the API being asked again every ten minutes, and the URL answers 503 only when no copy is left. `/feed/atom` now redirects to `/rss/atom` instead of `/rss/papers`. The news feed (`/rss/news`) is still built by the application, the API having none (`RssController`, `Episciences\Api\FeedApiClient`).
- [#1538](https://github.com/CCSDForge/episciences/pull/1538): Journal administration menu: the users list ("Users") is now directly at the top of "Manage the journal" instead of the two-level "Users > List" submenu; the `/administrate/users` submenu page is removed. Access rights are unchanged.
- E-mail address change: the account owner now confirms the new address from a single-use link sent to it (valid 24 hours by default, `USER_TOKEN.EMAIL_CHANGE_TTL` in `pwd.json`; the mail gives the configured validity); the current address is notified of the request (with its date, IP address and a link to cancel it) and the former one once it is confirmed. A change made by a root on another account stays immediate and notifies both addresses. The notices give the journal technical support address, or the platform one. Five new mail templates, in French and English, sent in the language of the account: run `src/mysql/2026-11-28-insert-email-change-mail-templates.sql`. The profile page shows the address as text with an "Edit" button instead of a read-only field, and the change page has an empty field with its current address shown, errors linked to the field and a button saying what happens.
- Paper management page: the ORCID and affiliations of the authors can be edited by the same users as the linked data of the paper (secretaries, editors of the paper and, until publication, its owner and co-authors); the affiliations panel is shown only to them.
- `doi:manage`: the Crossref deposits (`--request`, `--update`) are built locally at sending time instead of being read from the API export, so that Crossref no longer rejects them as older than the previous deposit. Before each deposit, the paper is checked again (published version, DOI of the journal prefix, DOI status, XML holding the expected DOI and article page): a paper that does not pass is not sent and keeps its DOI status, and the command exits with a failure code. The former DOI prefixes of a journal can be listed in `config/pwd.json` (`DOI.LEGACY_PREFIXES`) to allow the metadata updates of the DOIs registered with them. `--request` lists the DOIs to register before sending them, each deposit is written to the paper history, and the `doi_queue` table gets the statuses and columns for the upcoming deposit failure handling (apply `src/mysql/2026-11-30-alter-doi_queue-statuses-and-tracking.sql` before deploying: the new code writes the `update-pending` status, missing from the former schema). See `docs/doi-management-workflow.md`.
- `doi:manage`: a deposit rejected by Crossref no longer stays stuck. `--check` moves a rejected registration to the new `failed` status (shown in red on the paper page) and a rejected metadata update to `update-failed`, and keeps the Crossref message in `doi_queue.last_error`; the rejection is logged as an error and `--check` exits with code 1 (also when a status cannot be read or saved), the other papers being checked anyway; a DOI whose update is pending or was rejected is still registered, so the paper page shows it as public. The new `--retry-failed` option (with `--paperid` and `--dry-run`) sends the rejected deposits again; it is meant to be run by hand once the cause is fixed, never in a cron. `--update --paperid` also re-sends a paper whose update is pending or was rejected. See `docs/doi-management-workflow.md`.
- Crossref DOIs: the metadata changes of a published paper can be sent to Crossref automatically. When the metadata are reloaded from the repository and anything changed, a paper whose DOI is registered at Crossref is queued on the new `crossref_deposit` Messenger queue; its worker generates the Crossref XML at sending time and sends it as a metadata update, with the same deposit rules as `doi:manage`, and sends nothing when it is identical to the last deposit sent (`doi_queue.last_deposit_hash`). A first registration (billed) is never automatic. Off unless `DOI.AUTO_UPDATE_ENABLED` is set to `true` in `config/pwd.json`; then run `episciences:queue --transport=crossref_deposit --setup` once, enable the `episciences-worker@crossref_deposit` systemd instance and keep `doi:manage --check` scheduled, which confirms these deposits. See `docs/doi-management-workflow.md` and `docs/messenger-and-queues.md`.
- Crossref DOIs: automatic metadata updates (`DOI.AUTO_UPDATE_ENABLED`) are also queued when the volume, section, publication date, license, author ORCID or affiliations, or linked data of a published paper are changed from the journal pages, and when `enrichment:creators` changes its authors (ORCID, affiliations), `enrichment:funding` its fundings, or `enrichment:licences` / `papers:licenses` its license. Only the papers whose data changed are queued, not every paper processed by the commands. See `docs/doi-management-workflow.md`.
- `doi:manage` refuses inconsistent options instead of ignoring them silently: exactly one action, exactly one of `--all`, `--rvcode` and `--rvid`, `--paperid` only with `--update` or `--retry-failed`, and `--fetch-journals` alone. A call that combined several actions now fails.
- GeoIP database update (`geoip:update`): once a new database is installed, only the previous database is kept as a backup (`GeoLite2-City.mmdb.YYYYmmdd_HHiiss`); older dated backups are deleted.
- Dependencies: `composer.json` declares the `zlib` PHP extension, which `stats:import-logs` needs to read compressed (`.gz`) Apache logs.
- [#1577](https://github.com/CCSDForge/episciences/pull/1577): Paper management page: when the session has expired or the page stayed open too long, assigning, saving or cancelling a DOI explains it, offers to reload the page and no longer offers to retry.
- [#1583](https://github.com/CCSDForge/episciences/pull/1583): Account creation and profile editing forms: improved UX, accessibility (ARIA attributes, error summary linking to invalid fields, accessible affiliations combobox) and client-side validation.
- [#1584](https://github.com/CCSDForge/episciences/pull/1584): Navigation bar, user menu, footer, avatars and account recovery forms (lost login, lost password, change e-mail, change password): improved UX and accessibility (keyboard navigation, ARIA attributes, harmonized info callouts, consistent initials avatars, validated journal contact links).
- Paper license: the repository licenses outside the SPDX list (arXiv non-exclusive license to distribute, arXiv assumed license of the 1991-2003 submissions, HAL authorisation v1) get a license code in the SPDX format of such licenses (`LicenseRef-arXiv-nonexclusive-distrib-1.0`, `LicenseRef-arXiv-assumed-1991-2003`, `LicenseRef-HAL-authorisation-1.0`) instead of being reported as an unrecognized license; their reference stays the repository URL. They are not offered in the license forms (not open licenses). Run the migration `src/mysql/2026-12-08-insert-license-repository-refs.sql`, then `php scripts/console.php papers:licenses --resolve` for the existing papers (papers without license code only).
- Paper license: the HAL copyright notice ("Copyright - All rights reserved") is no longer shown nor exported as the license of a paper, as it grants no license to the readers, and the paper pages no longer show it from the repository record in place of a license. It is still stored as returned by HAL, so that a license chosen later in HAL replaces it; the "missing license" alert asks the editorial staff to set one. `papers:licenses --resolve` ignores it.
- [#1610](https://github.com/CCSDForge/episciences/pull/1610): Paper page, "Cited by": the references of the citing works no longer show the ORCID of their authors, and the citation enrichment (`enrichment:citations`) no longer stores it. New command `citations:remove-orcids [--dry-run] [--docid=] [--update-document]` removes it from the citations already stored; with `--update-document`, it also regenerates `PAPERS.DOCUMENT` (`cited_by`) for the modified papers. Run it once after deployment.

### Deprecated

- `scripts/getDoi.php`: use the Symfony command `php scripts/console.php doi:manage` (same options); the legacy script prints a deprecation warning and will be removed.
- `doi:manage --fetch-journals` and the cron scripts `run_getDoi_request.sh` / `run_getDoi_check.sh`: use `doi:manage --all --request` and `doi:manage --all --check`.

### Fixed

- Paper page, copy editing: the badge of each request and answer now has the colour of the matching paper status (e.g. sources requested, final version submitted). It had the colour of an unrelated status, such as published or abandoned.
- Paper statuses: the text of the badges, and the initials of the status icons in the paper lists, are black when white is not readable enough on the colour of the status (WCAG 2.1 AA). The colours of the statuses do not change. The icon files are named after their content (`paper-status/<status>.<language>.<hash>.svg`): the former ones are no longer used and can be deleted. Run `yarn build` when deploying.
- Paper management list: the status icon has the status of the paper as alternative text, instead of "statusSvg", so that screen readers can read it.
- Document withdrawn from its open archive (OAI-PMH record with the `deleted` status): updating the metadata of the paper no longer replaces them with an empty record; they are kept, and the user is told that the document was withdrawn. The date of the withdrawal is no longer offered as a new version (Cryptology ePrint): the version editing form says that the document was withdrawn. It also says when the open archive could not be read, instead of reporting the current version as the most recent one. Finally, the submission of a withdrawn document is refused with a clear message.
- Cryptology ePrint: the author can answer a revision request with a new version again. The form reported the document as already submitted and could not be sent.
- Cryptology ePrint: the repository link of a paper could lead to a page that does not exist. It now leads to the submitted revision when a later one replaced it, otherwise to the general page of the paper, which shows its latest version (paper pages, mails, exports). The first version always leads to the general page, even when it was revised since. A revision is known once the metadata of that version are updated: updating the latest version does not change the link of the previous ones. For the papers already submitted, run `papers:update-document` to refresh the link in the JSON document read by the API.
- `papers:update-document --update-record`: the JSON document is built from the metadata just read from the repository, instead of the previous ones.
- `papers:update-document`: every selected paper is processed once. Papers could be skipped from one page to the next, notably with a filter on a column that the command updates (`--sqlwhere "DOCUMENT IS NULL"`).
- Solr indexing and Crossref deposit workers: the journal settings, volumes, sections and user names kept in memory are cleared before each message, so that a change is not missed until the worker restarts.
- [#1707](https://github.com/CCSDForge/episciences/pull/1707): Paper page: the title of the paper is now the main heading of the page, for screen readers. Its appearance does not change.
- [#1700](https://github.com/CCSDForge/episciences/pull/1700): Login button: the page to return to is given only once in the URL, and is kept when the button is used again from the login page.
- [#1701](https://github.com/CCSDForge/episciences/pull/1701): Accessibility: the error pages, the login form displayed in place of a page, the page of a section and the preview of a rating grid have a title (WCAG 2.4.2).
- [#1710](https://github.com/CCSDForge/episciences/pull/1710): Reviewer invitation: a new temporary account is no longer created for the e-mail address of an active account; the editor is asked to choose this account. The address of an account that may not review the paper (author, co-author, declared conflict of interest) is refused as soon as it is typed, or when the reviewer is invited again, even when this account is not activated yet.
- [#1705](https://github.com/CCSDForge/episciences/pull/1705): Mail forms: searching for a recipient with an emoji no longer fails, it finds nobody; sending a mail to an address with a character that cannot be stored no longer fails either. Same fix for the login, lost password and lost login forms, which answer as for an unknown account.
- [#1697](https://github.com/CCSDForge/episciences/pull/1697): User accounts: a name with a character that cannot be stored (e.g. an emoji) is refused with an error on the field, instead of an error page.
- [#1696](https://github.com/CCSDForge/episciences/pull/1696): Lists of papers: the search accepts punctuation and emoji; `%` and `_` are searched as typed.
- [#1698](https://github.com/CCSDForge/episciences/pull/1698): All the results are requested from Solr in JSON (search, volumes, sections, author list, latest papers, sitemap, OAI-PMH); the former PHP format is deprecated in Solarium 7 and showed a PHP message on the search page when error display is on.
- [#1702](https://github.com/CCSDForge/episciences/pull/1702): Accessibility: in the section form and the API password form, the help texts and the error messages are tied to their field (WCAG 1.3.1, 3.3.1); when the API password cannot be saved, its form is shown again with the error message instead of an error page.
- [#1703](https://github.com/CCSDForge/episciences/pull/1703): Accessibility: the buttons and links that only show an icon have a name (lists of papers and of users, paper page, search filters), the search filters announce whether they are folded, and removing a co-author is possible with the keyboard (WCAG 2.1.1, 2.4.4, 4.1.2).
- [#1704](https://github.com/CCSDForge/episciences/pull/1704): Social media handles: the paper page and the profile card recognise Mastodon, Bluesky and X accounts in the same way, from a handle (with or without its first `@`) or a profile URL; only X accounts are mentioned when sharing on X; the title of the paper is no longer cut in the sharing links when it contains `&` or `#`; the social media and sharing links have an accessible name; the account forms explain which characters are accepted.
- [#1662](https://github.com/CCSDForge/episciences/pull/1662): The copy editors assigned to a volume are loaded again (the list was never read): in the copy editors form of a paper of the volume, a copy editor of the volume already assigned to the paper stays displayed after declaring a conflict of interest. The editors of a volume whose account is not valid can no longer be assigned to a paper (assignment and reassignment forms, automatic assignment, editors suggested at submission); they are still displayed as editors of the volume and kept in the exports.
- [#1709](https://github.com/CCSDForge/episciences/pull/1709): Paper management page: the "Co-author" heading is now a subsection of the contributor panel, no longer a second main heading.
- [#1706](https://github.com/CCSDForge/episciences/pull/1706): Lists of volumes and of sections: the title of the browser tab no longer shows HTML markup.
- [#1699](https://github.com/CCSDForge/episciences/pull/1699): Rating grids: the page no longer raises a JavaScript error when a search is kept from the last visit; the criteria cannot be sorted while some of them are hidden by the search or on another page, and all of them can be sorted once displayed; a new order is saved only when it lists all the criteria of the grid.
- [#1695](https://github.com/CCSDForge/episciences/pull/1695): Email templates: reverting a template removes its customised texts from the translations of the journal; the customised versions of the templates disabled by the journal settings are no longer listed; customised automatic templates no longer offer the sender tags.
- Paper page: the "Delete the submission" button is shown again to the author of a submission that has not been handled yet; the icons, the title and the warning of its confirmation dialog are better rendered by screen readers.
- [#1576](https://github.com/CCSDForge/episciences/issues/1576): Mail templates: a template can no longer be saved without its name, subject and message in every language of the journal.
- Paper reassigned by its editor: the link to the paper in the mail confirming the end of their assignment is no longer broken, and leads to the paper page (templates using the `%%PAPER_URL%%` tag).
- Paper acceptance: the mail telling a reviewer who had not answered their invitation that reviewing is no longer needed gives the number of the article, missing from its subject and body, and the link to the article.
- [#1672](https://github.com/CCSDForge/episciences/pull/1672): Modal windows: a late answer to a previous opening no longer replaces the content of the last opening, and the OK button is disabled until the content is loaded.
- [#1663](https://github.com/CCSDForge/episciences/pull/1663): The modal accepting a review invitation on behalf of the reviewer hides its OK button when the invitation can no longer be accepted.
- [#1289](https://github.com/CCSDForge/episciences/pull/1289): On the page of a previous version, the editor (or guest editor) assigned to the latest version now also sees the details of the reviews and the rating criteria reserved to editors, whether or not the editors are encapsulated; copy editors still do not see them.
- [#1668](https://github.com/CCSDForge/episciences/pull/1668): Reviewer invitation: several invitations can be prepared in several tabs (the form uses the session token instead of a single-use token shared by all the invitation forms); when the form has expired, the invitation page is displayed again with the chosen reviewer, the subject, the message, CC, BCC and the deadline, instead of an empty page; the reviewer is displayed with the name and e-mail address of the account; the message says that the invitation was not sent, that the message was kept and that the attached files, if any, must be attached again; the send button can only be clicked once.
- [#1654](https://github.com/CCSDForge/episciences/pull/1654): arXiv papers: when the arXiv OAI-PMH server does not answer, the update of the metadata and the editing of the version read the document from DataCite, as the submission already does, and the user is told so; when DataCite does not answer either, the metadata are not changed: the metadata update asks the user to try again later instead of showing an internal error, and the version editing form says that the versions could not be read, instead of "the current version is the most recent version"; a new version saved just before both stop answering is kept, and the user is told that its metadata could not be updated. The record built from DataCite contains the MSC classes supplied by DataCite; the MSC classes stored separately for the paper are not changed.
- [#1651](https://github.com/CCSDForge/episciences/pull/1651): Submission from a repository: a repository limiting the number of requests (HTTP 429) or answering with a request timeout (HTTP 408) is tried again, then the document is read from the fallback source (DataCite for arXiv), as for an unavailable repository; an answer that is not an OAI-PMH document is logged with its HTTP status and content type.
- [#1644](https://github.com/CCSDForge/episciences/pull/1644): Paper license from HAL: HAL gives a license per file; the license of the main file is chosen, instead of the first license listed.
- [#1644](https://github.com/CCSDForge/episciences/pull/1644): Paper license from the repository metadata (Dataverse, DSpace, Cryptology ePrint): when several licenses are cited, a single license is chosen, else the only one matching the document type (software licenses for a software, content and data licenses otherwise), else none and the journal chooses it (a license stored from earlier metadata of the repository is then removed); the type of the paper is read as when it is stored; Dataverse terms of use are read with an HTML parser instead of cutting the text, and the DSpace access right ("open access") is no longer taken for a license.
- [#1644](https://github.com/CCSDForge/episciences/pull/1644): Paper license from the repository: GNU LGPL and AGPL licenses are no longer read as GPL, the current opensource.org license addresses (e.g. `opensource.org/license/mit`) and license names or addresses written as text (e.g. "MIT License", "CC-BY 4.0") are recognized; a GNU license given with its version only is recorded as this version only (`GPL-3.0-only`), "or later" is kept when stated.
- [#1473](https://github.com/CCSDForge/episciences/pull/1473): Proceedings volumes: saving the form no longer erases a DOI already sent to Crossref, nor sets its status back to "assigned"; unchecking "proceedings" no longer leaves hidden required date fields blocking the submit; the DOI queue status is stored without quotes.
- [#1616](https://github.com/CCSDForge/episciences/pull/1616): Paper management page: tighter request checks on its endpoints; a block, dialog or popover that cannot be loaded shows an error instead of loading forever, and closing a form popover with a second click no longer raises a script error.
- [#1618](https://github.com/CCSDForge/episciences/pull/1618): Paper management page: tighter request checks on the DOI, reviewer, reassignment, volume and section endpoints; after a reviewer invitation, the user only goes back to a page of the journal site.
- [#1594](https://github.com/CCSDForge/episciences/pull/1594), [#1595](https://github.com/CCSDForge/episciences/pull/1595), [#1597](https://github.com/CCSDForge/episciences/pull/1597), [#1600](https://github.com/CCSDForge/episciences/pull/1600), [#1601](https://github.com/CCSDForge/episciences/pull/1601), [#1602](https://github.com/CCSDForge/episciences/pull/1602): Journal forms and XHR write endpoints: tighter request checks (POST method, request tokens and paper scope) on journal settings, review, workflow, assignment, paper, comment, conflict-of-interest, linked data and author metadata actions.
- [#1590](https://github.com/CCSDForge/episciences/pull/1590): Volume exports (`doaj:export-volumes`, `volume:merge-pdf`): `--rvcode allJournals` now requests plain JSON (while also accepting `hydra:member`), fetches every journal in a single request (`pagination=false`), fails when no journal is found and rejects non-list API responses cleanly; unchanged cached volumes now skip the per-paper API calls.
- Automatic reminders: the `%%RECIPIENT_EMAIL%%` tag offered by the reminder templates is now filled with the recipient's e-mail address instead of being sent as is.
- JSON-V2 export (`PAPERS.DOCUMENT`): add the SPDX license `name` to all `license_ref` entries (`am`, `vor`, `tdm`) regardless of the position of the `AccessIndicators` program (fixing papers with a `fundref` program before it) and resolve non-SPDX license URLs via `LicenseSpdxResolver`. Run `papers:update-document` to refresh existing papers.
- Paper metadata update ("Update the metadata" button, update to a new version of the repository): `PAPERS.DOCUMENT` (API, JSON export) is now rebuilt even when nothing changed. A retry after a failed rebuild used to report the metadata as up to date while the document kept the former data.
- Authors of a paper: the stored authors (paper page, exports, API) are now synchronized with the repository when a new version is submitted (also through the COAR Notify inbox) and when the metadata of the latest version are updated; they were only stored at the first submission, so a later version or a metadata update kept the former list and names (e.g. initials instead of first names). The list, the order and the names of the repository win; the ORCID and affiliations already stored (added by hand or by an enrichment) are kept for the same authors, recognized by their ORCID, otherwise by their family name with a compatible first name (homonyms are not mixed up); at the same position, a stored ORCID wins over another one given by the repository, and the conflict is logged; the stored ORCID and affiliations of an author no longer recognized are logged. The contributors given by the repository are not overwritten by the OAI-DC authors afterwards. The contributors given by a repository (Zenodo, Dataverse, BAOBAB…) no longer overwrite them either, arXiv included. When a new version changes the author list, the former versions keep their own list (new `authors.docid` column; the row without `docid` holds the authors of the latest version), and their page no longer offers the ORCID and affiliation controls, which change the latest version; these controls are refused when the author list changed after the page was loaded. After the authors are synchronized by `enrichment:creators` or the COAR Notify inbox, `PAPERS.DOCUMENT` is rebuilt. The cached exports of a paper are kept per version, so that a version no longer gets the title, authors or version number of another one, and they are dropped for all the versions whenever the authors change. `enrichment:creators` synchronizes the authors before its enrichment (`--dry-run -v` lists the changes); `papers:update-document` only inserts the missing authors. Run `src/mysql/2026-12-06-authors-docid.sql` once, before deploying the code (it removes the duplicate author rows of a paper with identical content, then adds a unique key per version). See `docs/user-guide-paper-authors.en.md`.
- [#1591](https://github.com/CCSDForge/episciences/pull/1591): Paper page and paper management page: before publication, the DOI reserved at acceptance is shown as text with the note "Reserved DOI, it will be activated upon publication", instead of a https://doi.org/ link that does not resolve yet. Once the paper is published, the DOI is a link again.
- Account forms (password change and reset, e-mail address change, lost login and lost password): same accessibility as the account creation and edition forms. Required fields are marked as such, help and error messages are tied to their field, a field in error is highlighted, an error summary linked to the fields gets the focus, and a second submission is blocked while the first is being sent. The forms share the same layout and, in French, the same term "courriel" ("adresse de courriel") instead of "e-mail" or "email", also on the e-mail change confirmation and cancellation pages and in the address validation errors; the "address already used" error is translated in French. The required fields notice is no longer shown twice on the account creation page. The links and redirections of these pages are built by the router.
- [#1566](https://github.com/CCSDForge/episciences/pull/1566): E-mail change page: the address already on the account is now rejected with an error on the field, instead of a success message that changed nothing.
- [#1548](https://github.com/CCSDForge/episciences/issues/1548): Journal settings. Settings page: the license summary finds the default license among the allowed ones whatever the case of the codes (`cc-by-4.0` and `CC-BY-4.0`), without changing the codes shown; when scrolling up, the table of contents no longer keeps highlighting a section that has left the screen. Settings, license and DOI settings pages: after a refused save, the typed values stay in the form and are compared with the saved ones, so leaving the page asks for a confirmation again. DOI preview: it now gives the DOI computed by the server when `%V_INT%` (`%S_INT%`) follows a `%V_INT[c]%` (`%S_INT[c]%`) tag (empty), when `%%` follows `%AUTOINCREMENT%`, and for non-ASCII letters, left unchanged by the lower case conversion.
- mail templates: templates customised by a journal keep their lists and spacing in the mail editors and in the mails sent (no more empty lines between paragraphs, a list is no longer split in two); the bulleted and numbered list buttons of the editors are available again.
- DOI format: the `%S_INT[c]%` tag now joins the numbers of the section name with its separator `c`; it used the whole tag instead, so a section name with several numbers left part of the tag in the DOI. Each `%V_INT[c]%` and `%S_INT[c]%` tag now uses its own separator, taken literally, instead of the separator of the last tag of the same kind.
- PDF viewer: the local backup copy of a paper is now deleted when a new version is saved on the same DOCID (submission replaced in place, version updated by the editorial team, COAR Notify in-place update), so that the viewer no longer serves the previous version when the repository is unreachable. The deletion of a replaced submission no longer depends on the sending of the notifications, and a copy fetched while a new version was saved is not kept.
- Linked data relations: the relation types given by the DataCite shaped repositories (Zenodo, ARCHE, BAOBAB, DSpace), HAL TEI and Scholexplorer are stored in the Crossref vocabulary of the linked data (e.g. `IsReviewedBy` as `hasReview`, `Cites` as `references`, `IsSourceOf` as `hasDerivation`; an unknown Scholexplorer relation as `isRelatedMaterial`), and a manual entry with an unknown relation is refused. The OpenAIRE export gives the relation in PascalCase as its schema requires (it was written in camelCase), now also exports `hasReview`, `isReviewOf`, `hasDerivation`, `isBasedOn` and `isBasisFor`, and leaves out the relations unknown to OpenAIRE 4.0. The Crossref export no longer drops the rows stored with a DataCite relation type, the TEI export gives the DataCite relation type in `<relatedItem type>`, and the paper page groups a linked data stored with a DataCite relation type with its stored relation ("Other" / "Autre" when it has no relation or one without equivalent, instead of an untranslated label). New `Episciences\Paper\RelationshipMapper`, see `docs/linked-data-relationships.md`. Run `src/mysql/2026-11-22-normalize-paper-datasets-relationships.sql`, then `papers:update-document` and a Solr reindexing for the DOCIDs it lists.
- TEI and zbJATS exports: the license element is written only when the paper has a license, and follows the content models of the formats (TEI `<licence>` inside `<availability>`, JATS `<license>` with a `<license-p>`).
- Paper illustration (graphical abstract): the image URL includes the journal path prefix when there is one, so that the image is displayed when journals are addressed by path.
- DOI cron scripts (`run_getDoi_request.sh`, `run_getDoi_check.sh`): they read the journal list in both the plain array and the JSON-LD collection formats returned by the API, and call the Symfony command `doi:manage` instead of `getDoi.php`. The daily journal list fetch becomes `console.php doi:manage --fetch-journals`.
- Data tables: the sort direction sent by the table is restricted to ascending or descending; malformed sort entries and draw counters are ignored instead of ending in an error.
- Reviewer invitation page: the file of the author's cover letter opens for the invitee before they answer, including a reviewer without an account. It was refused (page not found) until the invitation was accepted; it is now served through the invitation link.
- Paper license: a new version of a paper gets its license from the repository, like a first version, even when the journal chose the license of the previous version; nothing is copied from the previous version, except for a temporary version, which keeps the license of the version it comes from. Within a version, a license chosen by the journal is never replaced by the repository license.
- Paper license: the license found in the repository metadata is stored for bioRxiv, medRxiv, Dataverse (DaRUS, Recherche Data Gouv), DSpace (RepositóriUM) and Cryptology ePrint, which had no license until the journal set one. Only HTTP(S) URLs and SPDX identifiers are accepted (the first accepted value when the record gives several); the license and its SPDX code are stored together.
- Account activation and password recovery: links now require the expected account status (`VALID` = `0` for activation or setup, `1` for password reset). Activation links for an account not awaiting activation are refused before updating the account and revoked (recorded in the security log unless the account is already active), and password reset requests ignore accounts that are neither active nor awaiting activation.
- Paper page: the missing license alert on an already published paper no longer asks to set the license before publication.
- Paper license: new `papers:backfill-licenses` console command, to run once, which stores the license of the paper versions saved without one before a new version got its license, from the repository or, for a temporary version, from the previous version; the missing license alert was shown for these versions. A license chosen by the journal is never replaced. The versions for which the repository only gives the HAL copyright notice are listed as "all rights reserved".
- Submission and new version: the document served by the API (`PAPERS.DOCUMENT`) is rebuilt once the data stored after the paper (files, linked data, authors, enrichment, license) are saved; it lacked them until the next save of the paper.
- [#1579](https://github.com/CCSDForge/episciences/pull/1579): Reviewer invitation page: handle invitations whose sender account no longer exists instead of failing with a `TypeError`.
- [#1571](https://github.com/CCSDForge/episciences/pull/1571): License labels and translations: normalize license URLs in `Ccsd_Tools::translateLicense()` (used by paper XSL templates) so unknown external license URLs no longer log missing translations, and add the missing `Peerreview` translation.
- [#1532](https://github.com/CCSDForge/episciences/pull/1532): HAL TEI enrichment: read the TEI of the exact paper version from the repository OAI-PMH server (`GetRecord`, `metadataPrefix=xml-tei`) instead of the HAL search API, so authors, licence, fundings, linked data and import publication dates are enriched for papers published from older HAL versions as well (`Episciences\Hal\HalTeiSource`, `OaiTeiResponse`).
- [#1533](https://github.com/CCSDForge/episciences/pull/1533): Author enrichment (`enrichment:creators`): update all author rows for a `paperid` when duplicate rows exist, instead of updating only the first row.
- Document files of a paper (comments, copy-editing, data descriptor, temporary versions): reading follows the paper pages for deleted or removed papers and for the papers submitted by members of the editorial staff.
- Temporary versions: the JSON document of the paper, read by the API, is rebuilt once the version is saved. It held the date of the previous version, no document identifier, and an incomplete list of previous versions. In every document, `previous_versions` lists the versions submitted from a repository, without the temporary ones, whatever the way it is built. Run `papers:update-document` to refresh the stored documents.
- Mail reinviting a reviewer to a new version: `%%PAPER_SUBMISSION_DATE%%` is the submission date of the article, as in the other mails, instead of the date of the previous version.
- Temporary versions: the repository link leads to the repository version they were made from (e.g. 2.01 to version 2), with its own identifier and repository. In the JSON document of the paper, read by the API, `repository.doc_url` is this link and `repository.paper_url` is `null`; both held a malformed URL. Run `papers:update-document` to refresh the stored documents.
- [#1671](https://github.com/CCSDForge/episciences/issues/1671): Mail history: the detail of a mail no longer shows some accented letters and special characters as HTML entities (e.g. `&eacute;`); the mails sent were correct.
- Local authentication (`MYSQL` adapter): a link to a file opened while logged out displays the login form instead of an error page, and leads to the file after logging in.
- Journal pages: a heading typed on several lines is saved as a single heading, instead of being cut or displayed with a `<br>` tag on the public site.
- Temporary versions: a reviewer invited to review a temporary version can open its files from the invitation page before answering, with or without an account, in the same "Files" panel and with the same "Download manuscript" button as on the page of the paper.
- New versions received through the inbox notifications, and refused papers submitted again: the linked data of the previous version are copied to the new one, as for the other new versions.

### Removed

- [#1675](https://github.com/CCSDForge/episciences/pull/1675): Papers list: the link to contact a reviewer, which was not displayed and led to a missing page. The reviewers are contacted from the page of the paper.
- [#1425](https://github.com/CCSDForge/episciences/pull/1425): Remove the abandoned Z-Submit integration: the "Submit in Zenodo" link on the submission form, the submissions and new versions handed over by the Z-Submit application (`episciences_form` POST, `z-identifier` parameter) and the `EPISCIENCES.Z_SUBMIT` key of `pwd.json`, which can be deleted from deployed configurations. The now unused `Episciences_Paper::isFormattingCompleted()` and `Episciences_PapersManager::findByIdentifier()` are removed too.
- Configuration: the unused `EPISCIENCES.SECRET_KEY` and `EPISCIENCES.API_SECRET_KEY` settings are dropped from the `pwd.json` templates; they can be removed from existing `pwd.json` files.
- [#1540](https://github.com/CCSDForge/episciences/pull/1540): Remove unused legacy `Ccsd_*` classes (`Ccsd_Cache`, `Episciences_Cache`, `Ccsd_Log`, `Ccsd_File`, `Ccsd_Db`, `Ccsd_Locale`, `Ccsd_Detectlanguage`, `Ccsd_Lang`, `Ccsd_Daemon`, `Ccsd_Queue`, `Ccsd_Script`, `Ccsd_Runable`, `Episciences_OpenAireResearchGraphTools`, unused form filters, validators and view helpers); replace `Ccsd_Locale` with `Episciences\Locale` (Symfony Intl) and remaining `Ccsd_Log::message()` calls with Monolog.
- Pages and news: the legacy JSON `visibility` column of the `pages` and `news` tables is no longer written; the visibility is stored in `visibility_set` (pages) and `visibility_enum` (news) only. On each database, run `src/mysql/2026-12-11-allow-null-legacy-visibility-column.sql` before deploying this version, then `src/mysql/2026-12-11-drop-legacy-visibility-column.sql` once every application using that database runs it.
- `Episciences_Paper_Citations_ViewFormatter::createOrcidStringForView()` and its deprecated alias `Episciences_Paper_CitationsManager::createOrcidStringForView()`, no longer used.

### Security

- [#1207](https://github.com/CCSDForge/episciences/pull/1207): The security log masks the `email` parameters of the requests it records.
- [#1678](https://github.com/CCSDForge/episciences/issues/1678): Account forms and reviewer invitation: the first, middle and last names are validated when they are typed, with an error message on the form; the login of a new account is checked with one shared rule (unchanged: 3 to 100 letters, digits, spaces and `_ - . @ +`) in the forms and for the accounts created on behalf of a reviewer. The spaces around the names of a new reviewer are removed, and the invitation page displays the texts typed by the author as plain text. Names and paper titles are displayed as plain text in the list of papers and the related forms; an account created on behalf of a reviewer follows the same name rule, and an account created from an invitation is stored with the values checked by the form. Existing accounts are not modified and keep working.
- [#1722](https://github.com/CCSDForge/episciences/pull/1722): Upgrade `nesbot/carbon` from 3.16.0 to 3.17.0 (security release, [GHSA-5cvh-686p-h46c](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-5cvh-686p-h46c), [GHSA-3hfg-7jjg-93f8](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-3hfg-7jjg-93f8)).
- Upgrade `shardj/zf1-future` to 1.27.2 (security release). `Zend_Db_Select::order()` and `group()` no longer accept a string that looks like an SQL function call: pass a `Zend_Db_Expr` instead.
- Development dependencies (JavaScript tooling): upgrade `cross-spawn` to 7.1, and force `glob` 14 and `minimatch` 11 through `resolutions` (security releases).
- Upgrade `phpmailer/phpmailer` from 6.12 to 7.4 (security release). No change is needed in the code that sends the mails.
- Upgrade `guzzlehttp/guzzle` from 7.17.0 to 7.17.5 and `guzzlehttp/psr7` from 2.13.6 to 2.13.7 (security release, [GHSA-q8xj-qg45-4pvq](https://github.com/guzzle/guzzle/security/advisories/GHSA-q8xj-qg45-4pvq)).
- Upgrade `smalot/pdfparser` from 2.13.1 to 2.15.0 (security release, [GHSA-4w9h-57gf-h3px](https://github.com/smalot/pdfparser/security/advisories/GHSA-4w9h-57gf-h3px), [GHSA-2fjp-6r8q-fg35](https://github.com/smalot/pdfparser/security/advisories/GHSA-2fjp-6r8q-fg35)).
- [#1617](https://github.com/CCSDForge/episciences/pull/1617): Upgrade `nesbot/carbon` from 3.15.1 to 3.15.2 (security release).
- [#1218](https://github.com/CCSDForge/episciences/pull/1218), [#1598](https://github.com/CCSDForge/episciences/pull/1598), [#1599](https://github.com/CCSDForge/episciences/pull/1599), [#1606](https://github.com/CCSDForge/episciences/pull/1606): Development dependencies (JavaScript tooling): upgrade `brace-expansion` to 1.1.21, `terser` to 5.51.4 and `ws` to 8.23.1 (security releases).
- Development dependencies (JavaScript tooling): upgrade `tar` to 8.1.8 (with `node-gyp` 13.2.0), `css-what` to 8.1.0, `glob` to 14.0.9 (including `test-exclude`) and `minimatch` to 11.0.13 through `resolutions` (security releases).
- Upgrade `league/commonmark` from 2.10.8 to 2.10.12 (security release, [GHSA-jj45-w5cj-2hc8](https://github.com/thephpleague/commonmark/security/advisories/GHSA-jj45-w5cj-2hc8)).
- Upgrade `symfony/browser-kit`, `symfony/cache`, `symfony/dom-crawler`, `symfony/mime` and `symfony/serializer` to 7.4.27, with `symfony/var-exporter` 7.4.27 and `masterminds/html5` 2.13.0 (security releases).
- Upgrade `guzzlehttp/guzzle` from 7.17.5 to 7.19.1 and `guzzlehttp/psr7` from 2.13.7 to 2.13.8 (security release, [GHSA-jxpx-53gf-mvvw](https://github.com/guzzle/guzzle/security/advisories/GHSA-jxpx-53gf-mvvw)).
- Upgrade `league/commonmark` from 2.10.15 to 2.11.1 ([GHSA-3jp3-hwvj-8g9p](https://github.com/thephpleague/commonmark/security/advisories/GHSA-3jp3-hwvj-8g9p)) and `laravolt/avatar` from 6.5.1 to 8.0.2 ([GHSA-q3qh-pxmh-5p4v](https://github.com/laravolt/avatar/security/advisories/GHSA-q3qh-pxmh-5p4v), [GHSA-qr94-7vpr-qjm9](https://github.com/laravolt/avatar/security/advisories/GHSA-qr94-7vpr-qjm9)) (security releases).
- Upgrade `league/commonmark` from 2.11.1 to 2.12.0 (security release, [GHSA-5gh6-chcf-gvwv](https://github.com/thephpleague/commonmark/security/advisories/GHSA-5gh6-chcf-gvwv)).
- Development dependencies: upgrade `masterminds/html5` from 2.13.0 to 2.14.0 (security release, [GHSA-qx53-78cf-2vg2](https://github.com/Masterminds/html5-php/security/advisories/GHSA-qx53-78cf-2vg2)).
- Upgrade `nette/utils` from 4.1.6 to 4.1.7 (security release, [GHSA-hccp-p4jh-xqp3](https://github.com/nette/utils/security/advisories/GHSA-hccp-p4jh-xqp3)).
- Upgrade `league/html-to-markdown` from 5.2.7 to 5.2.11 (security releases, [GHSA-26v6-c5gq-m3jr](https://github.com/thephpleague/html-to-markdown/security/advisories/GHSA-26v6-c5gq-m3jr), [GHSA-84g5-6q6p-2cch](https://github.com/thephpleague/html-to-markdown/security/advisories/GHSA-84g5-6q6p-2cch), [GHSA-f66c-wrc3-j96w](https://github.com/thephpleague/html-to-markdown/security/advisories/GHSA-f66c-wrc3-j96w), [GHSA-h4xg-j933-pgfw](https://github.com/thephpleague/html-to-markdown/security/advisories/GHSA-h4xg-j933-pgfw), [GHSA-q66f-692c-7294](https://github.com/thephpleague/html-to-markdown/security/advisories/GHSA-q66f-692c-7294), [GHSA-pgg8-xfc5-wqqr](https://github.com/thephpleague/html-to-markdown/security/advisories/GHSA-pgg8-xfc5-wqqr)).
- Upgrade `phpmailer/phpmailer` from 7.5.0 to 7.5.2 (security release, [GHSA-p23h-7qxh-jj2j](https://github.com/PHPMailer/PHPMailer/security/advisories/GHSA-p23h-7qxh-jj2j)).
- [#1636](https://github.com/CCSDForge/episciences/issues/1636): Automatic reminders: harden the escaping of the recipient's name and username in the mail body
- [#1671](https://github.com/CCSDForge/episciences/issues/1671): Mails: harden the escaping of the names, usernames, e-mail addresses, article titles and free texts in the body of every mail, in the text prefilled in the mail editor of the paper management windows and in the text sent from these windows
- [#1671](https://github.com/CCSDForge/episciences/issues/1671): Account: harden the escaping of the usernames listed on the e-mail address change page

### Performances

- Solr indexing: no more query to the CAS database, a single call to the bibliographic reference API per paper (with a 10-second timeout), and no explicit commit after each paper. An indexed paper becomes searchable within about 5 seconds (`commitWithin`); the `solrconfig.xml` in production must define `autoCommit` and `updateLog`, which make it durable. Restart the `solr_index` and `crossref_deposit` workers after deploying.


## v1.0.59 - 2026-11-25

### Added

- [#1350](https://github.com/CCSDForge/episciences/pull/1350): Sticky table headers on user and article lists.
- `scripts/check-security-log.sh`: end-to-end check of the security log on the local Docker environment (guest, ACL, reviewer invitation of another journal, login, CSRF scenarios), also on the journal prefixed URLs of the `*-epi-manager` branches. See `docs/auth-and-security.md`.
- Turnitin similarity check, groundwork: `Episciences\Tca\Contract\ManuscriptSourceInterface` returns the manuscript file of a paper version (readable stream, file name with its extension, exact size, detected MIME type), or `null` when there is no analysable file (temporary version with several files, none designated as the manuscript, dataset or software without data descriptor, no file, file removed or restricted, web page or file metadata instead of a file, redirect loop, invalid certificate, download not completed within 15 minutes). `Episciences\Tca\Manuscript\RepositoryManuscriptSource` implements it: it always downloads the main file from the repository (never the local backup copy, which may hold another file or a previous version), except for datasets and software, whose latest data descriptor uploaded to Episciences is read from the journal files (the repository holds the data, and only the final published descriptor is archived), and for temporary versions, whose manuscript is read from the journal files (their only file, or the one designated among several files), streaming it to a temporary file (never into memory) with a stalled transfer limit rather than a short total timeout, redirects checked hop by hop (HTTP/HTTPS only), every connection made directly to the checked public address (no proxy, even when `HTTP_PROXY` / `HTTPS_PROXY` are set) and a 100 MB limit; transient repository errors and oversized files raise distinct exceptions, so a caller knows whether to retry. New diagnostic command `episciences:manuscript:probe <docid> [--save=<path>]`.
- Fundings: the Crossref and OpenAIRE exports carry the funder identifier (Crossref Funder ID) of well-known funders; the OpenAIRE export adds the funding stream (European framework programme, also for ERC grants, attributed to the European Research Council) and the award landing page (grant DOI, CORDIS page). `PAPERS.DOCUMENT` exposes every funding, normalized and merged across sources, under `database.current.fundings` (funder with its Crossref Funder ID and ROR, funding stream, award number, title, acronym, landing page, grant DOI, call, OpenAIRE identifier, free-text statement). The funding enrichment now keeps the OpenAIRE project identifier and grant DOI. HAL fundings are read from the document TEI already fetched for the authors, instead of one HAL API call per project, and include the free-text fundings typed by the depositor (an ANR grant code quoted there becomes an ANR award). Run `enrichment:funding --refresh-all` once to complete the existing papers: it refreshes `PAPERS.DOCUMENT` and the cached exports of every processed paper; without the option, only the papers whose fundings changed are refreshed. Any change to the fundings of a paper now drops its cached Crossref, OpenAIRE and DataCite exports. `--no-cache` also reads the HAL TEI again. A failed HAL call is no longer cached, nor requested again by the same request or command run. A funding removed from the HAL document is removed from the paper; the HAL fundings are left unchanged when the TEI refers to a project it does not describe. The HAL TEI is cached for 24 hours instead of a month, an empty TEI cached by a former failed call is requested again, and the "update metadata" action reads the TEI from HAL again, then rebuilds `PAPERS.DOCUMENT` when anything changed. `enrichment:funding --dry-run --no-cache` no longer drops the cached HAL TEI.
- Statistics page: the rates and the delays explain how they are computed. Rates: their formula (articles concerned ÷ (accepted + refused articles) × 100, replacing the former `(A/S)x100` notation), acceptance + refusal = 100 %, the publication rate on the same base, the articles not counted (awaiting a decision, imported) and the year taken into account (the year of the decision). Delays: from the first submission to the latest acceptance (or to the publication), and what the average and the median are.
- [#1388](https://github.com/CCSDForge/episciences/issues/1388), [#1390](https://github.com/CCSDForge/episciences/pull/1390): Console command `papers:delete` deletes paper versions of a journal (`--rvcode`), with their files and every related row; it asks to type a confirmation phrase, so it never deletes in non-interactive mode, and `--dry-run` only checks the papers. Deletions and failures, with their cause, are logged to `papers_delete-YYYY-MM-DD.log`. Replaces `scripts/DeletePaper.php`.
- [#1362](https://github.com/CCSDForge/episciences/pull/1362): Console commands `user:purge-expired-tokens` (daily cron) and `user:import-legacy-tokens` (one-off, right after creating the `user_token` table, see `src/mysql/2026-10-23-create-user-token-table.sql`).
- [#1361](https://github.com/CCSDForge/episciences/pull/1361): Security log of denied accesses: a daily JSON file (`logs/security-YYYY-MM-DD.log`, kept 180 days) records access refusals, CSRF failures, invalid tokens, unsafe file paths and failed logins, as well as existing pages missing from the access rules.
- [#1308](https://github.com/CCSDForge/episciences/pull/1308): BAOBAB submissions now store the licence, the ROR of affiliations (including an organisational author's own ROR) and the translated abstracts filed as other descriptions.
- [#1308](https://github.com/CCSDForge/episciences/pull/1308): Links to HAL found in a repository's related identifiers are now stored as linked publications, or as linked software for a HAL software deposit.
- [#1308](https://github.com/CCSDForge/episciences/pull/1308): BAOBAB submissions accept an ARK resolver URL (e.g. `https://pidslink.ren.africa/ark:/50962/...`) as well as a bare ARK or a record URL.
- [#303](https://github.com/CCSDForge/episciences/issues/303), [#1314](https://github.com/CCSDForge/episciences/pull/1314): HAL papers: authors are now built from the HAL TEI (middle names, ORCID, affiliations with their ROR) when it lists the same authors as the OAI-DC record; existing authors are completed with their HAL middle names. Initials are always written with a period (`Eva C. Smith`), whether HAL returns `C` or `C.`.
- [#1314](https://github.com/CCSDForge/episciences/pull/1314): `enrichment:creators -v` lists the author corrections made from HAL TEI; with `--dry-run` it lists them without writing anything.
- [#1391](https://github.com/CCSDForge/episciences/pull/1391), [#1392](https://github.com/CCSDForge/episciences/pull/1392): Statistics page: journal administrators can see the papers behind each figure in a window listing their title, status and the dates relevant to the figure (submission or import, refusal, acceptance, publication), with search, sort and pagination, and links to the paper management pages; papers for which they declared a conflict of interest are only counted. Requires the matching Episciences API version and the secret shared with it (`EPISCIENCES.API_STATS_DELEGATION_SECRET` in `pwd.json`, the value of `STATS_DELEGATION_SECRET` in the API); otherwise the page is displayed as before.
- [#1285](https://github.com/CCSDForge/episciences/pull/1285) Read-only maintenance mode (`EPISCIENCES.READ_ONLY_MODE` in `pwd.json`, optional `READ_ONLY_MODE_START` / `READ_ONLY_MODE_END` planned schedule): public consultation stays available while the web application sends no write query to the database. Only public guest pages that do not write are served (`GET`/`HEAD`, whoever is logged in, OAI-PMH unfiltered); everything else answers HTTP 503 with `Retry-After`; logging out stays possible; paper visits are not recorded. A single maintenance banner (journals and portal) shows the maintenance in progress, announces an upcoming one from its planned start, or the free `RENDER_ALERT_BANNER` message (now Bootstrap-styled and optional). See `docs/read-only-mode.md`.
- [#314](https://github.com/CCSDForge/episciences/issues/314), [#1279](https://github.com/CCSDForge/episciences/pull/1279): Add a "Switch back to my account" action (`/user/unsu`) to directly restore the original user session when impersonating another account; secure switch-user sessions with read-only restrictions on account mutations, and record events in a local audit log (`user_su_log`).
- [#841](https://github.com/CCSDForge/episciences/issues/841), [#893](https://github.com/CCSDForge/episciences/issues/893), [#1008](https://github.com/CCSDForge/episciences/pull/1008): Allow users to select and normalize the licence of a paper using SPDX identifiers.
- [#974](https://github.com/CCSDForge/episciences/issues/974) The unanswered reviewer invitation reminder and the reminders before and after the reviewing deadline can now be sent to chief editors and editorial secretaries.
- [#1216](https://github.com/CCSDForge/episciences/pull/1216) Paper illustration (graphical abstract): required text alternative (WCAG 1.1.1) and optional free-text license, stored as `graphical_abstract_alt` and `graphical_abstract_license` next to `graphical_abstract_file` in `PAPERS.DOCUMENT` and exposed in the JSON v2 export; the license is shown as the image caption.
- [#865](https://github.com/CCSDForge/episciences/issues/865), [#1208](https://github.com/CCSDForge/episciences/pull/1208) Allow administrators and chief editors to change the contributor (owner) of a paper. A modal dialog lets users search for and select a new contributor, with an option to add the former contributor as co-author (checked by default) so they continue receiving notifications. Both the new and former contributors receive email notifications. The action is logged with full details (old/new contributor, co-author status) and displayed in the paper history timeline.
- [#1168](https://github.com/CCSDForge/episciences/pull/1168) Add `journal:create` CLI command (`scripts/CreateJournalCommand.php`, `make create-journal`) to create a new journal — inserting its `REVIEW` row, cloning settings/menu/pages/appearance from a template journal (excluding editorial identity, outgoing notifications and secrets), creating its `data/<rvcode>/` directory tree, and granting an existing user the administrator role. Business logic lives in `Episciences\Journal\Provisioning\{JournalSpec,ReviewRowWriter,SettingsCloner,DataDirectoryProvisioner,WebsiteCloner,ClonableWebsiteStyle,ClonableWebsiteHeader,PagesCloner,AdminRoleAssigner,Report,JournalCreator}`. See `docs/journal-provisioning.md`.
- [#1168](https://github.com/CCSDForge/episciences/pull/1168) Add `journal:seed-demo` CLI command (`scripts/SeedJournalDemoCommand.php`, `make seed-journal-demo`) to seed a journal with a small set of real, fixed HAL/arXiv/Zenodo/BAOBAB submissions (`scripts/importSamples/demo-papers.csv`) across 3 volumes/sections in submitted/accepted/published status, for sandbox testing. Reuses the `import:papers` machinery via `Episciences\Journal\Demo\{DemoCsvRewriter,DemoSeeder}`.
- [#1164](https://github.com/CCSDForge/episciences/pull/1164), [#1167](https://github.com/CCSDForge/episciences/pull/1167) Add BAOBAB (WACREN InvenioRDM instance) as a submission repository (`Episciences_Repositories_BAOBAB_Hooks`): files, authors, access status and the concept identifier are fetched over the REST API, and the Dublin Core body is compiled from the DataCite serializer, fetched over OAI-PMH now that BAOBAB's endpoint has been fixed (content negotiation on the REST API was used as a workaround while it was broken).
- [#1152](https://github.com/CCSDForge/episciences/pull/1152) Add `export:papers` CLI command (`scripts/ExportPapersCommand.php`, `make export-papers`) to export papers to a CSV file, in the same format `import:papers` reads — for a journal, optionally filtered by volume, section, publication year, docid(s), archive identifier+version, status, repoid, uid, or a raw SQL `WHERE` clause.
- [#1151](https://github.com/CCSDForge/episciences/pull/1151): Add `import:papers` CLI command (`scripts/ImportPapersCommand.php`, `make import-papers`) to import new papers or update existing ones from a CSV file.
- [#1151](https://github.com/CCSDForge/episciences/pull/1151): Add `num` and `year` CSV column support to `import:volumes` (`scripts/ImportVolumesCommand.php`).
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Add `--rvcode` option, `--rvid` integer validation, and batch processing support via `--config` (`journals.ini`) in `ZbjatsZipperCommand` (`zbjats:zip`).
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Cache PDF and XML responses with Symfony Cache in `ZbjatsTools` and support new-front URLs.
- Add `CheckDoajJournalsCommand` CLI command to check journal presence in DOAJ, track published article count, and enforce API rate limits.
- Add constraint description helper text to the volume year field in volume management.
- Add TomSelect component to paper filters on `/paper/submitted` and `/paper/ratings`.
- Configure local SonarQube support (`make sonar`) and XML-based PHPUnit coverage report generation.
- [#1140](https://github.com/CCSDForge/episciences/issues/1140), [#1141](https://github.com/CCSDForge/episciences/pull/1141) Export secondary volumes under `database.current.secondary_volumes` in the JSON v2 paper export.
- [#1089](https://github.com/CCSDForge/episciences/pull/1089) Asynchronous Solr indexing pipeline powered by Symfony Messenger and Doctrine DBAL transport, replacing the legacy polling queue with automatic retries, bounded failure handling, and `episciences:worker`/`episciences:queue` CLI commands.
- [#1089](https://github.com/CCSDForge/episciences/pull/1089) Automatic Solr reindexing on primary volume or section updates, volume/section metadata changes, and paper enrichments (authors, funding, citations, datasets).
- [#1149](https://github.com/CCSDForge/episciences/pull/1149) On-demand Next.js cache revalidation for frontend pages, articles, volumes, sections, news, and editorial board member updates, with the `next:revalidate-cache` CLI command.
- [#1149](https://github.com/CCSDForge/episciences/pull/1149): Add Docker Compose worker services (`solr-worker`, `worker-next-revalidation`) and systemd service units for background queue processing.
- [#1154](https://github.com/CCSDForge/episciences/pull/1154) Migrate OpenAIRE integration to OpenAIRE Graph API v3 with AAI authentication (client-credentials token flow) and rate-limit handling (`OpenAireApiClient`).
- [#1163](https://github.com/CCSDForge/episciences/pull/1163) Migrate Scholexplorer dataset link enrichment to API v3 (`ScholexplorerApiClient`, `enrichment:links`).
- [#1156](https://github.com/CCSDForge/episciences/pull/1156) Migrate legacy COAR Notify inbox processing script (`scripts/process_inbox_notifications.php`) to the Symfony Console command `notify:process-inbox` (`ProcessInboxNotificationsCommand`).
- [#1150](https://github.com/CCSDForge/episciences/pull/1150) Allow customizing the review code shown in automatic email subjects via the journal settings (`Episciences_Review`), capped to 100 characters.
- [#1163](https://github.com/CCSDForge/episciences/pull/1163): Add `title_translations` to the `PAPERS.DOCUMENT` JSON column.
- [#1163](https://github.com/CCSDForge/episciences/pull/1163): Display bibliographic references count in `papers:update-document` with `-vv`.
- [#1214](https://github.com/CCSDForge/episciences/pull/1214) Add volume editors to CrossRef XML export. When a paper belongs to a volume with assigned editors, their names and ORCID identifiers are now included in the `<journal_issue><contributors>` block.
- [#1392](https://github.com/CCSDForge/episciences/pull/1392): Statistics page: the journal administrators can view the invitations ("Reviews requested": date of sending, answer) and the reports ("Reviews received": date of validation) counted by the evaluation figures, one row by invitation or by report, without the reviewers, with the CSV export of the lists of papers. The reviews of the papers with a declared conflict of interest are not listed, only counted. Requires the matching Episciences API version (`withPapers` on the evaluation statistics).

### Changed

- Submission, search of the document in the repository: clearer error messages. Repository errors and the messages about a document already in the journal are shown in an alert box with a heading and the document identifier; a possible replacement is shown as a choice (warning) rather than as an error; the text and the buttons are separated, each button has an explicit label and opens the latest version of the paper on the section where the author answers the journal (revision requests or copy editing), and the sentences are no longer run together. The message about an abandoned paper is reworded. The document identifier no longer follows a colon where it could be read as the name of the journal or of the repository (heading of the message, example identifier of the repository errors).
- OpenAIRE AAI: the token endpoint moved to `https://aai.openaire.eu/auth/realms/openaire/protocol/openid-connect/token` (the former `https://aai.openaire.eu/oidc/token` now answers HTTP 410). The URL is now read from configuration only (`OPENAIRE.AUTH_URL`, `SCHOLEXPLORER.AUTH_URL` in `pwd.json`): there is no default in the code anymore, and when the client ID and secret are set without `AUTH_URL`, a warning is logged and the clients run unauthenticated. Update `AUTH_URL` in `pwd.json` on every server.
- Statistics page: the charts are redesigned. The imported articles are no longer drawn in the charts by year (a note gives their number), the series by year no longer overlap (submissions, accepted, refused, published), the rates are shown as gauges instead of a doughnut, and each chart can be read as a table ("View the data").
- Statistics page: the figures (articles, published, accepted, refused, other statuses, evaluations) are shown as tiles, each with its value, its context and the link to its papers.
- Statistics page: clearer layout (introduction, year navigation, panels, section titles, delays in days, users total); the charts of a single year are no wider than their bars need. The years and the switch of the earlier data stay in view while scrolling, the switch at the right; on narrow screens, the years fit in a single row scrolled sideways, with the current year in view.
- Statistics page: the chart by repository stacks the repositories of each year, and no longer counts the temporary versions as a repository; a tile gives the number of articles with a temporary version.
- Statistics page: when the journal starts its statistics at a given date, its administrators can include the earlier data with an on / off switch; the public still sees the statistics from that date.
- [#1391](https://github.com/CCSDForge/episciences/pull/1391): Statistics page: CSV exports of the figures of the page, of the data of each chart and, for the journal administrators, of the lists of papers. The export of the figures is placed at the bottom of their panel, as the export of the charts; the total of the users ends the export of the chart of the users (a user can have several roles).
- Statistics page: a "Mean | Median" selector chooses the delay shown by the delay table and by the delays-by-year chart, without reloading the page; the median is shown by default and the choice is kept from a page to another. The chart gives the number of articles of each delay, explains that an article is counted the year of its acceptance or publication, uses the unit of the delays given by the API, and its CSV file is named after the value shown. Without JavaScript, the selector is hidden and the table shows both values. The median by year requires the matching Episciences API version; otherwise the chart keeps showing the mean.
- [#1391](https://github.com/CCSDForge/episciences/pull/1391): Statistics page: the CSV files are named in the language of the page after the indicator, as shown: the title of the chart, the title of the list of papers (e.g. `statistics-dev-all-accepted-articles.csv`), instead of an internal name (`nbaccepted`, `submissions-by-year`). The list of the "articles" tile is titled "Articles" instead of "Submissions".
- [#1420](https://github.com/CCSDForge/episciences/pull/1420): Remove duplicate average rating display block from the review reports loop.
- [#1042](https://github.com/CCSDForge/episciences/issues/1042) refactor: replace JSON visibility columns with enum/set types
- Custom pages: visibility (Public/Member/Custom) is now correctly saved to database and restored after reload.
- Custom pages: role checkboxes now display correctly when selecting "Custom" visibility.
- Custom pages: changing permalien now updates existing entry instead of creating duplicate (preserves ID).
- Custom pages: permalien field now displays list of reserved codes that cannot be used.
- Custom pages: validation prevents using predefined page codes (about, credits, editorial-board, etc.) as permalien.
- Custom pages: delete button now correctly removes entry from database.
- Custom pages: validation prevents using a permalien already in use by another custom page.
- Predefined pages: title field is now read-only (disabled) in the menu editor.
- Predefined pages: visibility selection is now disabled (always public).

### Fixed

- [#1530](https://github.com/CCSDForge/episciences/pull/1530): Paper file access: treat empty or unset editor encapsulation settings as non-restrictive.
- [#1491](https://github.com/CCSDForge/episciences/pull/1491): Dataverse submission: handle authors declaring the ORCID scheme without an identifier.
- [#1459](https://github.com/CCSDForge/episciences/pull/1459): Keep popovers open when clicking an icon inside their trigger button.
- [#1448](https://github.com/CCSDForge/episciences/pull/1448): Paper management: separate suggested editors' names with commas.
- [#1426](https://github.com/CCSDForge/episciences/pull/1426): Paper page: offer the revision request answer button only to authors and secretaries (not copy editors).
- [#1333](https://github.com/CCSDForge/episciences/pull/1333): Users list: keep the roles popover submit button visible in the viewport.
- Automatic reminders: saving a reminder with a custom template failed for a journal without translation folder yet (the folder of the e-mail templates was not created with its parents).
- Reviewer invitation: a reviewer whose invitation for the paper is pending or accepted can no longer be invited again (for instance by two members of the editorial team at the same time), a new reviewer without account included (same e-mail address), and the user search of the invitation page no longer offers them ([#1497](https://github.com/CCSDForge/episciences/issues/1497)).
- Reviewer rating form: the overall score was never shown, and each grade change threw a JavaScript error (`coefs is not defined`). It is now computed live with the server formula, from the coefficients and maximum grades rendered on the form. The saved score of a completed report is shown on the same scale (for example `7.5/10` instead of `0.8`) ([#1495](https://github.com/CCSDForge/episciences/issues/1495)).
- Automatic reminders: the delay is now checked by the server too, like in the form: a delay that is not a whole number of days from 1 to 65535 (0, negative, decimal, non-numeric or too large) is refused ([#1499](https://github.com/CCSDForge/episciences/issues/1499)).
- Rating grids: the criterion subtype was never saved (misspelled form key), so the grid list showed a standard qualitative criterion (Yes / No / Maybe) as "customized", and its edit form reopened it as a custom rating. Each rating type now saves its own subtype in the grid file (quantitative out of 10, out of 5 or custom, qualitative standard or custom, free); grids saved before are recognized by their standard option labels ([#1501](https://github.com/CCSDForge/episciences/issues/1501), [#1498](https://github.com/CCSDForge/episciences/issues/1498)).
- HAL submission: the related data and publications declared in HAL (e.g. a Zenodo dataset, an open review) were not linked to the paper: the HAL field read so far (`researchData_s`) is no longer filled by HAL. The linked data are now read from the HAL TEI (`<relatedItem>` with its relation and COAR resource type, `<idno type="swhid">`), and stored with their relation type ([#1494](https://github.com/CCSDForge/episciences/issues/1494)).
- Mail sent to a reviewer when the author answers their comment (English), and mail informing the editorial committee that a temporary version was accepted (French): the paper link pointed to the raw `%%PAPER_URL` tag. The template editor now offers the `%%PAPER_URL%%` tag for the latter. A unit test now refuses a default mail template with an unclosed tag ([#1496](https://github.com/CCSDForge/episciences/issues/1496)).
- Statistics page: a year for which the API has no evaluation figure (e.g. a first year with only imported papers) no longer displays the error message: the evaluation figures are simply absent, and the API is no longer asked twice. The note on the imported articles now says that they are left out of the indicators below only (the articles above include them), and is also displayed with a single imported article.
- [#1482](https://github.com/CCSDForge/episciences/pull/1482): bioRxiv / medRxiv submission: a preprint with a single author no longer makes the submission fail. Authors, affiliations, keywords, licence and document type are read from the JATS XML itself: a single affiliation is no longer named "Array, 1, ...", affiliations with letter labels or several institutions are kept, group authors get their name, keywords with inline markup are no longer truncated, and medRxiv preprints no longer get their subject area ("hwp-journal-coll") as document type (`Episciences_Repositories_BioMedRxiv`).
- [#1472](https://github.com/CCSDForge/episciences/pull/1472): Reviewer invitation: a reviewer invited without an account who accepted by creating one is told, when opening the invitation again with that account, that they already answered it, instead of "It appears that a reply has already been sent".
- [#1458](https://github.com/CCSDForge/episciences/pull/1458), [#1460](https://github.com/CCSDForge/episciences/pull/1460): Submission from arXiv: an unresponsive or unavailable arXiv OAI-PMH server is asked a second time (15 seconds per attempt), then the metadata of the document are read from DataCite (DOI `10.48550/arXiv.<id>`), which also gives its versions; the versions are read from DataCite too when only the version check request to arXiv fails (one attempt); an HTTP 5xx answer of an open archive is reported as a temporary unavailability instead of an invalid response, and so is an open archive that cannot be reached (name resolution, refused connection) instead of the raw network error. The DataCite fallback can be switched off with `EPISCIENCES.ARXIV_DATACITE_FALLBACK` set to `false` in `pwd.json`.
- [#1458](https://github.com/CCSDForge/episciences/pull/1458), [#1460](https://github.com/CCSDForge/episciences/pull/1460): Submission: an open archive that does not answer no longer blocks the search for a document for a minute; the OAI-PMH request now gives up after 30 seconds and the author is told that the open archive did not respond in time and can try again; a failed request to the open archive is logged with the URL, the error and the transfer times (`Ccsd_Oai_Client::getRecord()`).
- Statistics page, lists of papers: the submission date is the date of the first version of each submission, as the API counts the submissions by year, instead of the date of the listed version; the new versions of old papers do not always keep the date of their first version, so that a paper counted in a year could be shown as submitted the following year.
- Document titles: line breaks accepted by some repositories (e.g. arXiv, HAL) in titles are removed when the metadata is fetched (submission, new version, import, COAR Notify, "update metadata"), titles being stored on a single line in `PAPERS.RECORD`. Abstracts keep their line breaks. Run `papers:normalize-titles` once (`--dry-run` first) to put the titles of the existing papers on a single line.
- [#1470](https://github.com/CCSDForge/episciences/pull/1470): Reviewer invitation: link to set the password of a new account.
- `papers:clean-hal-descriptions` skipped part of the papers to clean in a single run: the cleaned records leaving the selection, each new page started too far. It now reads the papers by increasing DOCID. Its Solr reindex step still called the removed legacy indexer, and stopped the command once the records were written: it now queues the reindex through Symfony Messenger. Run it again (`--dry-run` first) where it was already run: the papers it skipped are cleaned. Its `--docid` option was ignored, the whole selection being processed: it now restricts the run to the given paper.
- Papers lists: filtering sent each request twice, the copy of the table header (horizontal scrolling) being rebuilt as a second table.
- Papers lists (management, assigned papers, my submissions, my reviews, mail history): the "Filter papers" button and the search box behaviour were often not set up, depending on the loading order of the page scripts, so filtering did nothing.
- Reviewer invitation page: an invitation opened with the URL of another journal, or whose paper no longer exists, is reported as missing instead of raising an application error. Opening an invitation of another journal is recorded in the security log (`not_found_masked`).
- Paper file download: the request that fetches the file from its repository now applies its connection and transfer time limits, validates the requested URLs more strictly, and falls back to the local copy on any network error, not only on HTTP errors.
- Dashboard: the "Copy-editing & publication" panel title is translated in French ("Préparation de copie & publication"); the conflict of interest confirmation buttons read "conflit d'intérêts" instead of the misspelled "conflit d'interêt".
- Fundings: the OpenAIRE export wrote one `fundingReferences` element per funding, and a `fundingReference` without `funderName`, both invalid; Crossref received fundgroups without funder name. `PAPERS.DOCUMENT` misplaced the project titles of papers with several fundings (only the first title kept, outside its fundgroup). The `citation_funder_source` meta tags of the paper page listed a funding reported by several sources once per source, and raised a warning for a funding without grant number.
- [#1409](https://github.com/CCSDForge/episciences/pull/1409): Papers lists: filtering on several editors, or searching by the name of an editor, finds every paper the editor is assigned to, even when another editor was assigned (or removed) later; an editor removed in the same second as the assignment is no longer found.
- [#1408](https://github.com/CCSDForge/episciences/pull/1408): Assignments: the latest assignment of a user to a paper, a volume or a section is the latest row saved, not the row with the latest date, so that a change of status saved in the same second as the previous one is no longer ignored: an editor unassigned in the same second as the assignment is no longer an editor of the paper, nor counted among the assignments of the user; removing the editor role, or deleting the account, only disables the latest assignment.
- [#1407](https://github.com/CCSDForge/episciences/pull/1407): Reviewers: the latest assignment of a reviewer to a paper is the latest row saved, not the row with the latest date, so that a change of status saved in the same second as the previous one is no longer ignored (reviewers of a paper; the reminder after the reviewing deadline is no longer sent to a reviewer removed in the same second as the acceptance).
- [#1404](https://github.com/CCSDForge/episciences/pull/1404): Reviewer invitations: the latest answer of an invitation is the latest row saved, not the row with the latest date, so that an answer saved in the same second as the invitation is no longer ignored (reviewers of a paper, pending temporary reviewers). Likewise, the reminder before the reviewing deadline is no longer sent for an invitation cancelled in the same second as its acceptance.
- [#1411](https://github.com/CCSDForge/episciences/pull/1411): Logging in: the return address sent to the CAS server only keeps the parameters of the login address, as the page displayed after logging in already does. The local authentication only reads the posted login form.
- Paper page, revision request: the "Contact the editors" answer (without a new version) is no longer offered while the final version is awaited, as intended; the paper page passed this rule to the answer form under a wrong name, so it was always offered (`paper/view.phtml`).
- [#1417](https://github.com/CCSDForge/episciences/issues/1417), [#1419](https://github.com/CCSDForge/episciences/pull/1419): Processing that follows the save of a paper, or the update of its metadata from its repository. Each step (deletion of the data of a replaced paper, files, linked data, enrichment, authors, HAL TEI, licence, HAL and OpenAIRE data) now runs on its own: a failure of any kind (repository, database, unexpected payload) is logged with the paper, the step and the exception class, and no longer stops the following steps nor ends in an error page. A failed write is no longer taken for a success: the datasets, dataset metadata, authors (including those taken from the paper metadata during a metadata update), citations and licence (metadata update) inserts used by this processing throw their failure, as an unexpected HAL or OpenAIRE payload does, and the linked data and enrichment that can be stored still are, a dataset whose metadata cannot be stored being kept without it; the linked data stored are counted and the published paper is reindexed also when other linked data could not be stored. The user is told: after an initial submission, a replaced paper or a new version, a warning replaces the success message (the journal staff who post a new version are told to update its metadata); after a metadata update, or a new version posted from the repository by the journal staff, the message says that some data could not be stored, and an update whose record cannot be loaded no longer ends the request with an error. The initial submission and the new version share the same processing and the same enrichment decoding (a new version of a HAL paper gets the ORCID and affiliations of the HAL TEI too). The files are loaded from the repository for every repository (Dataverse and DSpace included); the repository record is loaded once for the files and the linked data (Zenodo, BAOBAB), also when the metadata are updated, and is not requested again for the linked data when it could not be loaded for the files. DSpace: a file the repository refuses or no longer has (client error other than 429) is skipped as before, but a failure that may not happen again (throttling, server error, timeout, network) no longer replaces the stored files with a partial list (which deleted the others); a paper without stored files (initial submission) still gets the files available, and the failure is reported. The file requests have a timeout and share one HTTP client. Elsewhere, a database failure of these writes is reported as a warning (with the method) instead of ending the script, and a failed dataset metadata insert no longer returns the id of an earlier insert. A failed authors update is no longer reported as a success by the ORCID and affiliation forms. A file of an unexpected shape rolls back the files transaction instead of leaving it open, and a failed commit is no longer hidden by the failure of its rollback. The HAL datasets request has a timeout, an encoded identifier and no longer sends an ignored version parameter; an unexpected HAL payload yields no datasets. A submitted enrichment that is not a JSON object, or whose related identifiers are not a list, is ignored instead of causing a fatal error. COAR Notify (`notify:process-inbox` and `scripts/InboxNotifications.php`): a linked data failure no longer skips the authors and the enrichment of the paper. `UpdatePapersDocumentCommand` (`--update-record`) and `scripts/UpdatePapersNewJsonFieldDocument.php` log the failed steps of a metadata update as an error instead of a success. The rows updated by a metadata update are no longer counted twice for the linked data. Removed the unused `Episciences_Paper_DatasetsManager::update()`.
- [#1421](https://github.com/CCSDForge/episciences/pull/1421): Statistics page: the start date of the statistics of the journal (`startStatsAfterDate`) is included for the imported papers by repository and the papers with a temporary version, as for the other figures given by the API (a paper first submitted at midnight of that date was left out).
- [#1413](https://github.com/CCSDForge/episciences/issues/1413), [#1415](https://github.com/CCSDForge/episciences/pull/1415): New version of a Zenodo paper: the linked data (related identifiers) of the record are stored again, as for an initial submission; the linked data hook was given the result of the files hook instead of the repository record, and found no related identifiers in it. BAOBAB was not affected: its related identifiers come with the submitted enrichment. A new version of a HAL paper now gets its datasets and Software Heritage links too, and a repository failure while loading the files or the linked data no longer stops the processing of the new version.
- [#1416](https://github.com/CCSDForge/episciences/pull/1416): Year-month dates (e.g. `2024-06`) were rejected on the 29th, 30th or 31st of the month for the months without that day: the missing day was taken from the current date.
- [#1410](https://github.com/CCSDForge/episciences/pull/1410): Hide the license edit button on the paper details and information boxes from roles without permission to save it.
- [#1313](https://github.com/CCSDForge/episciences/pull/1313): Follow-ups to BAOBAB metadata and repository linked data: only consider doi.org identifiers as bare DOIs (`cleanDoi()`), preserve relation types of links without DOI metadata, restrict HAL matches to HAL links, and harden BAOBAB record caching.
- Statistics page: the evaluations block is also shown when only the median number of reviews is known.
- Statistics page: the evaluation figures (reviews requested, reviews received, median number of reviews) follow the start date of the statistics of the journal and the full-history switch, as the other figures. The start date requires the matching Episciences API version; the number of reviews requested now counts all the invitations sent, not only the pending ones (Episciences API).
- Statistics page: the median number of reviews is labelled "per reviewed article" instead of "of research articles" (it is computed on all the reviewed articles, all their versions together), and each evaluation figure explains what it counts in a tooltip.
- Statistics page: in the chart by year and status, the values of a series were shown one year too early after a year without any value.
- Statistics page: the page no longer waits indefinitely when the Episciences API is unreachable (5 s to connect, 30 s in total).
- [#1406](https://github.com/CCSDForge/episciences/pull/1406): Hardening of the reviewer invitation answer forms (accept, decline, account creation, link to the current account). A reviewer with an account who accepts while logged out now confirms the acceptance once logged in. The "answer saved" confirmation is displayed again after accepting or declining. Declining is no longer shown in red: the action of each step is the colored button, the other choice or going back is a neutral one. The decline form moves the focus to its heading or to the first invalid field, gives it back to the button that opened it on cancel, links its errors and help texts to the fields, and adapts to small screens. Before answering, a logged-out invitee is told that accepting needs an account and declining does not: an invitee with an account is offered a sign-in link back to the invitation; an invitee without an account is told that accepting creates the account in one go, or that they can sign in to an existing one and link the invitation from the e-mail link. The account form shows the invited address, with how to use another one. When an account already uses the invited address, the invitee is sent to sign in with it and confirms the acceptance once back, or, if it is not activated yet (even when created in another application sharing the accounts), can ask for a new activation link from the invitation page. An account signing in without an Episciences profile yet comes back to the page it asked for (e.g. the invitation) once its profile is completed. The invitation details read as sentences: who sent it and when, the date to answer by with the days left, the report deadline, and the answer given, displayed as typed.
- [#1403](https://github.com/CCSDForge/episciences/pull/1403): Inviting a reviewer: the number of invitations of each user counts each invitation once; an answer or a cancellation was counted as another invitation.
- [#1402](https://github.com/CCSDForge/episciences/pull/1402): Accepting a paper cancels the reviewer invitations without answer as removing a reviewer does: the invitation itself is now cancelled, not only the assignment, so that it is no longer seen as pending, then expired (e.g. by the statistics of the API).
- [#1385](https://github.com/CCSDForge/episciences/pull/1385): Temporary version: a file whose upload failed is no longer silently dropped; nothing is recorded and the author is asked to attach the files again. Failed uploads are now always displayed in the file upload widget. Answering without any file is still possible.
- [#1386](https://github.com/CCSDForge/episciences/pull/1386): Tighten the checks of the attachment upload and removal endpoints. Copy-editing answer: like a temporary version, it is no longer saved without a file the author attached; a new file never takes the name of a file already sent. **Deployment**: set `UPLOADED_FILE.HMAC_SECRET` in `config/pwd.json` (at least 64 characters, e.g. `openssl rand -hex 32`); without it, attachment uploads are refused.
- [#1388](https://github.com/CCSDForge/episciences/issues/1388), [#1390](https://github.com/CCSDForge/episciences/pull/1390): Deleting a paper version also deletes its authors, declared files, data descriptor, DOI queue entry, assignments with their invitations and answers, reviewers without an account no longer invited to any paper, repository files, linked datasets with their metadata, citations, classifications, SPDX licence code and sent e-mails log. The deletion is all or nothing: if one row cannot be deleted, nothing is. Rows shared by every version of a paper (authors, DOI queue, volume position, projects, conflicts of interest) are deleted with the last version only: deleting one version no longer removes the volume position and projects of the others. A cited paper can now be deleted.
- [#1397](https://github.com/CCSDForge/episciences/pull/1397): Paper history: a chief editor assigned automatically to a new paper is shown with the reason of the assignment ("Chief editor"), like section, volume and suggested editors.
- [#1398](https://github.com/CCSDForge/episciences/pull/1398): Inbox (COAR Notify): a new version answers the latest revision request of the paper, no longer its latest comment of any type. The reviewers are reinvited and the paper kept accepted only when this request says so, and the editors of the paper are notified even when a more recent comment, such as a cover letter, follows the request.
- [#1394](https://github.com/CCSDForge/episciences/pull/1394): A paper submitted through the inbox (COAR Notify) is assigned to the chief editors when the journal assigns them automatically, as on the web; they receive the editor e-mail, not the copy sent to the other recipients. On the web and through the inbox, an editor whose assignment failed is no longer notified as assigned nor recorded in the paper history. A new paper is again notified to the chief editors, secretaries and administrators when the journal checks none of these roles in its notification settings, even with editors assigned automatically. Co-authors of a new version submitted through the inbox are reassigned to the right journal.
- [#1393](https://github.com/CCSDForge/episciences/pull/1393): Papers management and other tables loaded page by page (my papers, ratings, mail history): the header stays aligned with the columns when the paper status icons load after the table, and across horizontal scrolling whatever the rules of the journal stylesheet for div elements.
- [#1343](https://github.com/CCSDForge/episciences/pull/1343): the "-REFUSED" suffix of a refused paper submitted again is no longer shown, whatever the status of the paper (e.g. its previous versions made obsolete), nor sent to the repositories (link to the document, HAL enrichment scripts); it is no longer removed from the database when the paper is saved, and it is removed again when the new submission is not saved; the COAR Notify debug and dry-run modes no longer add it (`Episciences_Paper::getIdentifier()`, `Episciences_Paper::restoreRefusedIdentifier()`).

### Removed

- [#1388](https://github.com/CCSDForge/episciences/issues/1388), [#1390](https://github.com/CCSDForge/episciences/pull/1390): Remove the legacy `scripts/DeletePaper.php` script (replaced by the `papers:delete` console command), which reported a deletion as successful even when it had failed.

## v1.0.58.3 - 2026-11-23

### Fixed

- Journals that never saved their accepted repositories: the paper page, the paper management page and saving the journal settings no longer fail; the setting is then read as an empty list.
- Users without any role in the current journal: the role editing form and the role tags no longer fail.
- [#1514](https://github.com/CCSDForge/episciences/pull/1514), [#1516](https://github.com/CCSDForge/episciences/pull/1516), [#1521](https://github.com/CCSDForge/episciences/pull/1521): user profile photos and initials avatars: validate uploaded profile photos (JPEG, PNG, GIF up to 5 MB) and remove unused SVG/XML conversion helpers; generate initials avatars on each request with a one-hour browser cache instead of writing them to disk; validate avatar background colors, strip markup, control, and XML-forbidden characters from initials, and restrict photo response headers.
- [#1514](https://github.com/CCSDForge/episciences/pull/1514), [#1521](https://github.com/CCSDForge/episciences/pull/1521): session and navigation: apply the configured session cookie options before the session starts, set the `SameSite=Lax` attribute on the session cookie, and preserve the first navigation menu entry when hidden statistics have no menu entry.
- [#1514](https://github.com/CCSDForge/episciences/pull/1514): error pages and modals: escape modal and error page parameters, render guest login links and the requested statistics year directly in templates without raw markup, and add the missing English translations for guest login links on error pages.
- [#1483](https://github.com/CCSDForge/episciences/pull/1483): arXiv submission and import: strip the "arXiv:" prefix (case-insensitive) from arXiv identifiers before storing them (fixes [#1481](https://github.com/CCSDForge/episciences/issues/1481)); includes an SQL migration script to clean existing identifiers.
- [#1445](https://github.com/CCSDForge/episciences/pull/1445), [#1485](https://github.com/CCSDForge/episciences/pull/1485): paper file download: the request that fetches the file from its repository now applies its connection, transfer, and low-speed time limits (allowing large files and slow repositories to finish downloading while dropping stalled transfers), validates the requested URLs more strictly, and falls back to the local copy on any network error, not only on HTTP errors.
- [#1460](https://github.com/CCSDForge/episciences/pull/1460): arXiv submission and OAI-PMH client: add request timeouts (30 s, 15 s for arXiv) and failure logging, retry arXiv once on transient errors, report unreachable open archives as temporarily unavailable, and fall back to DataCite metadata (including for the version check) when arXiv remains unavailable.

## v1.0.58.2 - 2026-11-11

### Security

- Paper page, linked data (datasets, publications and software): output escaping is hardened.
- dependencies: apply security updates for Composer (`symfony/*` packages: CVE-2026-123824, CVE-2026-121623, CVE-2026-122053, CVE-2026-118515, CVE-2026-123792) and Yarn (recursive updates for `undici`, `brace-expansion`, `fast-uri`, `colord`, `serialize-javascript`).

### Fixed

- [#1467](https://github.com/CCSDForge/episciences/pull/1467): Crossref export: escape resource URLs (such as PDF file names with "&") to avoid malformed XML; escape abstract once instead of twice; do not cache failed exports, and keep stored document metadata when the export is empty (`Episciences_Paper::get()`, `Episciences_Paper::save()`, `Episciences_Paper::toJson()`).
- [#1454](https://github.com/CCSDForge/episciences/pull/1454): journal sites: `/feed`, `/feed/rss` and `/feed/atom` (portal-only URLs) now permanently redirect to the journal papers feed (`/rss/papers`) instead of returning a 404 logged on every hit.
- [#1423](https://github.com/CCSDForge/episciences/pull/1423): bioRxiv / medRxiv submission: the references of the preprint are kept as formatted by the repository, with their DOI; the submission no longer fails on some of them (e.g. authors not tagged), and none of them is truncated or lost (single author, single reference, formatted title) (`Episciences_Repositories_BioMedRxiv::referencesProcess()`).
- [#1341](https://github.com/CCSDForge/episciences/pull/1341): submitting a refused paper again only renames ("-REFUSED" suffix) the versions of that paper in its journal, never another paper sharing its identifier, e.g. the same document accepted in another journal (`Episciences_PapersManager::renameIdentifier()`).
- [#1342](https://github.com/CCSDForge/episciences/pull/1342): the "-REFUSED" suffix of a refused paper submitted again is no longer shown, whatever the status of the paper (e.g. its previous versions made obsolete), nor sent to the repositories (link to the document, HAL enrichment scripts); it is no longer removed from the database when the paper is saved, and it is removed again when the new submission is not saved; the COAR Notify debug mode no longer adds it (`Episciences_Paper::getIdentifier()`, `Episciences_Paper::restoreRefusedIdentifier()`).

## v1.0.58.1 - 2026-10-29

### Changed
- [#1396](https://github.com/CCSDForge/episciences/pull/1396): volume management: increase volume number max length to 20 characters and sanitize input while preserving "0".
- Update Composer dependencies.

### Fixed
- [#1383](https://github.com/CCSDForge/episciences/pull/1383): search: ignore invalid, unknown or out-of-range filter parameters.

## v1.0.58 - 2026-10-25

### Changed

- [#1362](https://github.com/CCSDForge/episciences/pull/1362): Account activation and password links are now stored in the application database, can be used only once and expire; lifetimes are configurable in `pwd.json` (`USER_TOKEN` section, see `docs/console-commands.md`).
- [#1362](https://github.com/CCSDForge/episciences/pull/1362): Lost password on an Episciences account not activated yet sends a new activation link.
- [#1362](https://github.com/CCSDForge/episciences/pull/1362): Changing the password or the e-mail address of an account revokes its pending account links.
- [#1362](https://github.com/CCSDForge/episciences/pull/1362): Updated the messages of the lost password and lost username pages.
- [#1252](https://github.com/CCSDForge/episciences/pull/1252): OpenCitations client migrated to API v2 (DOI sent with its `doi:` scheme, throttling and retry on HTTP 429).
  **Deployment**: set `OPENCITATIONS.APIURL` to `https://api.opencitations.net/index/v2/citations/` in
  `config/pwd.json` (a warning is logged while the v1 URL is still configured).
- [#1004](https://github.com/CCSDForge/episciences/issues/1004), [#1212](https://github.com/CCSDForge/episciences/pull/1212): The language of abstracts and keywords on the paper pages is shown as a badge with the language name, in the interface language, instead of an ISO code in brackets.
- [#1319](https://github.com/CCSDForge/episciences/pull/1319): Reviewer invitation links now carry a per-invitation key; links of invitations sent before this change keep working.
  Linking an invitation to another account is recorded in the paper history.
  **Deployment**, before deploying the code on every environment: apply `src/mysql/2026-10-16-user_invitation_token.sql`
  and set `REVIEWER_INVITATION.HMAC_SECRET` in `config/pwd.json` (e.g. `openssl rand -hex 32`); without it, new
  invitations are sent without a key (former links) and a warning is logged.
- [#1339](https://github.com/CCSDForge/episciences/pull/1339): the application now requires PHP 8.3: the Composer constraint, the Docker image and the continuous
  integration use PHP 8.3, the properties that were created dynamically (deprecated since PHP 8.2)
  are now declared, the deprecated `utf8_encode()` is no longer used, and the PHP 8.2 and 8.3 polyfills are no longer direct dependencies.
- [#1336](https://github.com/CCSDForge/episciences/pull/1336): Symfony components upgraded from 6.4 to 7.4 (LTS): console commands declare their name and
  description with the `#[AsCommand]` attribute instead of the `$defaultName` property, which
  Symfony 7 no longer reads, and are registered with `Application::addCommand()`. The new global
  `--silent` option of the console commands also stops the log lines written to the standard output,
  like `--quiet`. Messenger now randomises each retry delay of the `solr_index` and
  `next_revalidation` queues by ±10%.
- [#1216](https://github.com/CCSDForge/episciences/pull/1216) "Graphical Abstract" is renamed "Illustration or Graphical Abstract" and uses FilePond (self-hosted webpack entry imported from #1108) instead of a bare file input; the maximum size goes from 100 KB to 500 KB. Validation reuses `Zend_Validate_File_Size`/`Zend_Validate_File_Extension` and `Episciences_Form_Validate_MimeType` (`Episciences\Paper\GraphicalAbstract\GraphicalAbstractValidator`), storage moves to `Episciences\Paper\GraphicalAbstract\GraphicalAbstractRepository`.
- [#1216](https://github.com/CCSDForge/episciences/pull/1216) The illustration of a paper can only be changed on the version in progress, by secretaries, assigned editors and guest editors, and the author and co-authors (`Episciences\Paper\GraphicalAbstract\GraphicalAbstractPolicy`): never on a refused, obsolete or non-latest version, and on a published version only by a chief editor or an administrator. The image URL carries its modification time, and a failed save no longer leaves the previous image deleted.
- [#1215](https://github.com/CCSDForge/episciences/pull/1215) Move the volume DOAJ export button from the public volume page to the volume edit page (next to "Review Grids") and add a button to download the complete volume as a single PDF. Buttons are disabled until the files are generated (`doaj:export-volumes`, `volume:merge-pdf`); URLs are prefixed with the journal code when the journal has switched to the new front-end.
- [#1212](https://github.com/CCSDForge/episciences/pull/1212): Language names now come from CLDR through Symfony Intl (`Ccsd_Locale::getLanguageName()`) instead of the `lang_*` keys of the Zend dictionaries (`application/languages/{en,fr}/Zend.php`), which are removed. Used by the BibTeX export, `Ccsd_Form_Validate_RequiredLang` and `Ccsd_Form_Trait_Populate`. Nine rare English labels change in the BibTeX `language` field: `bn` Bangla, `ff` Fula, `ht` Haitian Creole, `ky` Kyrgyz, `mi` Māori, `or` Odia, `rm` Romansh, `to` Tongan, `ug` Uyghur.
- Update dependencies.
- [#1205](https://github.com/CCSDForge/episciences/pull/1205) Store the board role labels (`editorial_board`, `technical_board`, ..., `former_member`) as plain text in `views.php`, like in `js.php`; the tag icon is now added by `Episciences_Acl::getRoleLabelHtml()` in the role badges (user lists, contacts, mailing lists, permissions, role editing), which also escapes the label. The users-by-role chart on the stats page no longer strips HTML from the labels.

### Fixed

- [#1377](https://github.com/CCSDForge/episciences/pull/1377): Journal settings: `Episciences_Review::getSettings()` loads the settings from the database when none have been loaded yet.
- [#1374](https://github.com/CCSDForge/episciences/pull/1374): The repository checks of the submission page and the linked data form answer with an empty response instead of a server error when they are requested directly.
- [#1373](https://github.com/CCSDForge/episciences/pull/1373): The journal robots.txt outside production and the portal robots.txt close the whole site with a valid `Disallow: /` rule, and are served with a valid `Content-Type` header.
- [#1357](https://github.com/CCSDForge/episciences/pull/1357): Paper titles, versions, volume and section names containing special characters are displayed as they are in the reviewer ratings list, the author paper list, the editor paper lists, the reviewer invitation page and the invitation mail.
- [#1356](https://github.com/CCSDForge/episciences/pull/1356), [#1358](https://github.com/CCSDForge/episciences/pull/1358): The site settings (languages, style, header, pages, public resources and news) check the role of the user on each page and dialog; refused accesses are recorded in the security log.
- [#1354](https://github.com/CCSDForge/episciences/pull/1354): A section that still has papers can no longer be deleted: the delete button lists the papers to move first.
  Deleted and removed papers, which can no longer be moved, leave the section with it.
  Moving a paper to another section now moves all its versions, so older versions no longer keep it in its former section.
  Moving a paper to another section follows the same rules as the paper management page.
  **Deployment**: apply `src/mysql/2026-10-24-papers_section_of_all_versions.sql`, which gives every version the section of
  the latest one.
- [#1360](https://github.com/CCSDForge/episciences/pull/1360): The access denied page answers with a 403 status instead of a "page not found" error.
- [#1379](https://github.com/CCSDForge/episciences/pull/1379): harden file, attachment and volume metadata access checks; resolve ACL resources with dispatcher-normalized names.
- [#1352](https://github.com/CCSDForge/episciences/pull/1352): declare the paper revision deadline property.
- [#1310](https://github.com/CCSDForge/episciences/pull/1310): co-author form and co-author removal are now consistent with the paper management page.
- [#1344](https://github.com/CCSDForge/episciences/pull/1344): graphical abstract and linked data forms are now consistent with the paper context.
- [#1349](https://github.com/CCSDForge/episciences/pull/1349): profile edition form opened from the user list is submitted for the selected account.
- [#1345](https://github.com/CCSDForge/episciences/issues/1345): authors can edit the relationship of an existing related work. Authors can add, edit or remove linked data until the paper is published; editorial roles still can afterwards.
- [#1332](https://github.com/CCSDForge/episciences/pull/1332): journal settings: the statistics start date is now strictly validated (YYYY-MM-DD); a malformed stored value is ignored by the statistics page instead of making it fail.
- [#1339](https://github.com/CCSDForge/episciences/pull/1339): the `Import` and `setNumVol` scripts no longer create dynamic properties (deprecated since PHP 8.2).
- [#1355](https://github.com/CCSDForge/episciences/pull/1355): The news feed (`/rss/news`) uses the same selection of news as the news page, and the number of entries of the feeds is bounded. Each news of the feed now links to its own anchor of the news page (feed readers no longer merge them into one), its content is shown as plain text like on the news page, and the feed link and description of the news feed are no longer those of the papers feed. An invalid number of entries requested falls back to the journal setting, 20 by default.
- [#1298](https://github.com/CCSDForge/episciences/pull/1298): new versions received through the inbox (COAR Notify) of an imported paper are no longer saved as imported either (`ProcessInboxNotificationsCommand::saveNewVersion()`).
- [#1336](https://github.com/CCSDForge/episciences/pull/1336): `episciences:queue --retry` shows the error of the message handler again when the retried message fails, instead of the generic Messenger message.
- [#1340](https://github.com/CCSDForge/episciences/pull/1340): The "Add a file (Foreword, Erratum, Addendum, ...)" dialog of the volume creation and edition pages is no longer empty.
- [#1340](https://github.com/CCSDForge/episciences/pull/1340): The dialogs of the paper page and of the mail templates page are displayed at half the page width again.
- [#1338](https://github.com/CCSDForge/episciences/pull/1338): Multi-value, date, referential and thesaurus form fields no longer carry the internal `pathDir` and `relPublicDirPath` properties as HTML attributes.
- [#1337](https://github.com/CCSDForge/episciences/pull/1337): Multi-value and date form fields no longer raise PHP deprecations when rendered: their decorators now declare the JavaScript function names and indices they receive ("Creation of dynamic property", PHP 8.2+), and a date field without CSS class no longer passes null to `strpos()`.
- [#1337](https://github.com/CCSDForge/episciences/pull/1337): Decoding the subject of a mail without subject no longer raises a PHP deprecation.
- [#1337](https://github.com/CCSDForge/episciences/pull/1337): Multi-value form fields now stop validating at a validator set to break the chain on failure, instead of always running every validator, including on required and multilingual fields; a validator that succeeds no longer stops the chain because an earlier one failed.
- [#1337](https://github.com/CCSDForge/episciences/pull/1337): Multi-value form fields now validate each value again after a first failure (they used to validate the whole list at once, reporting a wrong "invalid type" error, until the end of the request), keep the messages of every failing validator of a language, no longer report the errors of a previous validation, and no longer fail with a TypeError or show "Array" when they have custom error messages; an empty required field is now validated as empty by every validator.
- [#1335](https://github.com/CCSDForge/episciences/pull/1335): A user who submitted a paper, became a reviewer or edited their own roles in one journal lost their roles in the other journals of the same host (e.g. the manager) until they logged in again: the roles kept in the session are now updated for that journal only, and a journal without any role means member (`Episciences_User::addRole()`, `Episciences_User::saveUserRoles()`, `Episciences_User::getAllRoles()`). A user who edits their own roles no longer loses in the session the roles they may not edit (e.g. author), and no longer keeps the roles they removed: the session is now updated from the roles saved in the database.
- [#1314](https://github.com/CCSDForge/episciences/pull/1314): HAL affiliations no longer keep the ROR of another affiliation of the same author, a defect left in the data by a former enrichment bug: `enrichment:creators` now realigns such a ROR on the HAL TEI (or removes it when the HAL structure has none), while a ROR set manually is kept.
- [#1314](https://github.com/CCSDForge/episciences/pull/1314): `enrichment:creators --dry-run` no longer creates missing author records.
- [#1308](https://github.com/CCSDForge/episciences/pull/1308): A BAOBAB submission by the ARK of a version other than the latest one no longer fails with "identifier does not exist": the ARK is now searched across all the versions of the records.
- [#1308](https://github.com/CCSDForge/episciences/pull/1308): A paper whose repository lists related works is now reindexed when one of them is added, even when another one could not be resolved.
- [#1322](https://github.com/CCSDForge/episciences/pull/1322): Fix identifier extraction from URLs pasted on the submission form: HAL pages with a path suffix (`/document`, `/file/...`), arXiv `/pdf/`, `/html/`, `www.` and old-style (`hep-th/9704188`) links, bioRxiv/medRxiv `/content/` links, Zenodo `/record/` and `/doi/` links and IACR ePrint `.pdf` links now fill the identifier field with the repository identifier and the version field with the version given by the URL, as a number. A version typed by the author is no longer cleared or replaced when the identifier or the URL has no version suffix, and `v0` is no longer read as a version (`public/js/submit/identifier.js`).
- [#1308](https://github.com/CCSDForge/episciences/pull/1308): BAOBAB submissions no longer lose their abstract, keywords and dates when OAI-PMH is not configured or fails: the DataCite record is then fetched from the REST API.
- [#1308](https://github.com/CCSDForge/episciences/pull/1308): BAOBAB links from a record to its own deposit page are no longer considered as related works.
- [#1303](https://github.com/CCSDForge/episciences/pull/1303): Removing the chief editor role of a user who stays editor (or the reverse) no longer disables their paper assignments as editor.
- [#1260](https://github.com/CCSDForge/episciences/pull/1260): The session cookie is now sent with the `SameSite=Lax` attribute (configurable with `resources.session.cookie_samesite`).
- [#1299](https://github.com/CCSDForge/episciences/pull/1299): `enrichment:extract-biblio-refs` reports papers whose host is not allowed by the Biblioref service, or whose PDF contains no reference, as skipped instead of failed, so they no longer fail the cron run.
- [#1291](https://github.com/CCSDForge/episciences/pull/1291): The document files of a paper (comments, copy-editing, data descriptor) follow the access rules of the paper pages.
- [#1265](https://github.com/CCSDForge/episciences/pull/1265): Saving the roles of a user no longer disables their paper assignments when the current user is not allowed to edit their editor roles.
- [#1265](https://github.com/CCSDForge/episciences/pull/1265): A user whose roles are all unchecked keeps the member role, so they stay in the journal user list.
- [#1009](https://github.com/CCSDForge/episciences/pull/1009): remove redundant account linking confirmation when emails match
- [#1009](https://github.com/CCSDForge/episciences/issues/1009), [#1109](https://github.com/CCSDForge/episciences/pull/1109): Avoid suggesting that an invitation be linked to another account if it has already been accepted, has expired or has been cancelled.
- [#1256](https://github.com/CCSDForge/episciences/pull/1256): Mail templates: editing, saving and reverting a template now only apply to a default template or a template of the current journal;
  the revert is submitted as a confirmed form instead of a link, and an expired session shows a message instead of an error page.
- [#1278](https://github.com/CCSDForge/episciences/pull/1278): A refused paper resubmitted through the inbox (COAR Notify) keeps the submission date of the refused paper,
  which is shared by all the versions of a paper, instead of getting the current date.
- [#1264](https://github.com/CCSDForge/episciences/pull/1264): The website settings (menu, style, languages), the page content, the mail templates, the mailing form, the rating grids, and the volume and section management actions now check the form token before saving or deleting.
- [#1259](https://github.com/CCSDForge/episciences/pull/1259): The website public resources page now checks the form token before adding or removing a file.
- [#1249](https://github.com/CCSDForge/episciences/pull/1249), [#1250](https://github.com/CCSDForge/episciences/issues/1250): Replacing a paper by a new version from the submission form:
  - a rejected replacement now gives an explicit, translated message (paper not found, not the author, publication in progress);
  - the concept identifier, version and update datetime of the submitted document are the ones resolved on the server, not the ones posted by the form, both on the submission form and on the new version page;
  - a paper that is ready to publish or approved by its author is no longer replaced from the submission form (this added a second active version and removed the files of the stored one): the message tells that the publication process is in progress;
  - the files of the replaced paper are only removed when the paper is replaced in place, so a refused paper submitted again keeps its files;
  - submitting a refused paper again only renames ("-REFUSED" suffix) the versions of that paper in its journal, never another paper sharing its identifier.
- [#1371](https://github.com/CCSDForge/episciences/pull/1371): Review report attachments: with the conflict of interest check enabled, a reviewer could no longer download the attachments of their own report.
- [#1216](https://github.com/CCSDForge/episciences/pull/1216) Paper illustration (graphical abstract): every error now returns a JSON response with a proper HTTP status (the "file too large" case returned nothing), the result of `move_uploaded_file()` is checked, and the illustration is carried over to new versions (temporary version, new version, COAR Notify new version) instead of being lost.
- [#1208](https://github.com/CCSDForge/episciences/pull/1208) Fix change contributor modal: bind listeners once and release document event listeners on close, prevent race condition when closing modal quickly, close on Escape and backdrop click, and restore focus to the trigger button (WCAG 2.4.3).
- [#1203](https://github.com/CCSDForge/episciences/pull/1203) Fix interface language resolution (`Episciences_Translation_Plugin::resolveLocale()`): an unsupported `?lang=` or cookie value now falls through to the next source (cookie, then browser) instead of forcing French, and the `lang` cookie now stores the language actually used (an English-only journal no longer sets `lang=fr`). The `lang` cookie is now only set on an explicit choice (`?lang=` or language URL prefix), no longer on every response; a logged-in user without such a choice gets their account language before the browser one. The language is resolved once per request: an internal forward (journal home page to `page/index`) no longer rebuilds the translator nor sends the `lang` cookie twice.
- [#1198](https://github.com/CCSDForge/episciences/pull/1198) Fix submission acknowledgment never reaching the author (and co-authors) when no editorial committee member is left to notify, e.g. a chief editor submitting to their own journal (`Episciences_Submit::sendNotifications()`, regression from v1.0.54).
- [#1198](https://github.com/CCSDForge/episciences/pull/1198) Fix conflict-of-interest filtering of submission recipients comparing UIDs against list positions instead of UID values (`Episciences_Submit::filterConflictRecipients()`).
- [#1199](https://github.com/CCSDForge/episciences/pull/1199) Fix editor-to-author message notifications being lost or reported as sent when they were not: a plain exception while notifying another assigned editor no longer skips the author email, the author send result is checked, an unresolved author is reported as a failure, and the editor is warned when a notification could not be queued (`PaperDefaultController::newCommentNotifyManager()`, `AuthorEditorCommunicationControllerTrait`).
- [#1199](https://github.com/CCSDForge/episciences/pull/1199) Fix paper status/revision emails sent from modals being logged as `CODE_MAIL_SENT` in the paper history even when `writeMail()` failed (`PaperDefaultController::sendMailFromModal()`).
- [#1199](https://github.com/CCSDForge/episciences/pull/1199) Fix author-to-editor message notifications to co-authors: a failed co-author send is no longer counted as sent, and a former co-author skipped at send time no longer triggers a false failure warning (`PaperDefaultController::newCommentNotifyManager()`).
- [#1200](https://github.com/CCSDForge/episciences/pull/1200) Fix COAR Notify inbox processing (`notify:process-inbox`) failing to notify editors or notifying the wrong journal's editors: `Undefined constant "RVID"` when conflict-of-interest is enabled (`PapersManager::keepOnlyUsersWithoutConflict()` and `User::hasOnlyAdministratorRole()` now accept an RVID), stale `Episciences_Review::$_currentReviewId` with cached journals, email write failures logged as successes, a translator initialisation failure silenced, `http://` links in emails, and `%%PAPER_VIEW_URL%%`/`%%PAPER_ADMINISTRATION_URL%%`/`%%PAPER_RATING_URL%%` built with a null `RVCODE` (`Episciences_Mail::setDocid()` now uses the mail's own journal code).
- [#1151](https://github.com/CCSDForge/episciences/pull/1151): Default invalid or missing CSV paper status to `accepted` (`STATUS_ACCEPTED`), not published, in `import:papers`.
- [#1151](https://github.com/CCSDForge/episciences/pull/1151): Fix `Episciences_Volume::save()` silently dropping titles passed as a nested array instead of flat `title_{lang}` keys.
- [#1151](https://github.com/CCSDForge/episciences/pull/1151): Fix `import:volumes` never defining the `RVID` constant on a real (non-dry-run) write.
- [#1151](https://github.com/CCSDForge/episciences/pull/1151): Set finite Guzzle timeouts on the HAL publication-date lookup in `PublicationDateResolver` to avoid stalling sequential imports.
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Guard `Episciences_Paper::updateXml()` against unresolvable review lookups (`Episciences_ReviewsManager::find()` returning `false`), preventing fatal errors when fetching review settings.
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Guard `$oVolume` with `instanceof Episciences_Volume` before calling `getSetting()` in `Episciences_Paper::updateXml()`, preventing fatal errors on the dashboard when a paper has no primary volume.
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Remove redundant unguarded review lookup in `Episciences_Paper::updateXml()` by reusing `$oReview`.
- [#1145](https://github.com/CCSDForge/episciences/issues/1145), [#1146](https://github.com/CCSDForge/episciences/pull/1146) Sort bibliographic references by `referenceOrder` in both `BiblioRefApiClient` and `biblioRef.js`, placing missing or invalid orders last.
- [#1142](https://github.com/CCSDForge/episciences/pull/1142): Guard `Episciences_Paper::getGraphical_abstract()` against MySQL `JSON_UNQUOTE(JSON_EXTRACT())` returning the literal string `"null"` for JSON null values, avoiding invalid image paths (`/public/documents/{docId}/null`).
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Make the arXiv article password panel collapsible in `paper_password_form.phtml` by wrapping its contents in a `.panel-body` container.
- [#1144](https://github.com/CCSDForge/episciences/pull/1144) Restore the article download for every repository that does not mirror its files into `PAPER_FILES` (arXiv, HAL, bioRxiv, medRxiv, ARCHE). `Episciences_Repositories::hasHook()` only reports that a hooks class exists, yet it was read as "this repository's files live in `PAPER_FILES`". Giving arXiv ([#1135](https://github.com/CCSDForge/episciences/pull/1135)) and HAL ([#1137](https://github.com/CCSDForge/episciences/pull/1137)) a metadata-filtering hooks class therefore made `Paper::getMainPaperUrl()` look for a row that never exists, so `/{docid}/pdf` answered `404 no PDF files found`, the "Download the article" button disappeared from the article page, and `database.current.mainPdfUrl` and `files` went empty in the JSON v2 export. bioRxiv, medRxiv and ARCHE had been broken the same way ever since they got a hooks class. Capabilities are now asked for explicitly, through the interfaces the hook classes already declare: `hasFilesEnrichment()`, `hasLinkedDataEnrichment()`, `handlesOwnEnrichment()` and `hasConceptIdentifier()`. The XML node driving the download button is renamed `notHasHook` → `hasMainPaperUrl` after what it actually holds.
- [#1144](https://github.com/CCSDForge/episciences/pull/1144): Require a version number again when submitting an arXiv or HAL paper. Their `hookIsRequiredVersion()` returns `[]` to keep the historical default, but callers read `['result']` straight off it, so the version block was hidden in the submission form and skipped by its client-side validation. The default now lives in `Episciences_Repositories::isVersionRequired()`. Also fixes the same lookup on temporary papers, which queried the hook with `repoId = 0` instead of the repository of their first version.
- [#1144](https://github.com/CCSDForge/episciences/pull/1144): Run the generic dataset enrichment (`Episciences_Submit::datasetsProcessing()`) again for arXiv and HAL papers, at submission and on metadata refresh: both were silently skipped because they now have a hooks class, even though neither declares any enrichment capability.
- [#1140](https://github.com/CCSDForge/episciences/issues/1140), [#1141](https://github.com/CCSDForge/episciences/pull/1141) Refresh the `PAPERS.DOCUMENT` JSON column after a secondary volume change, so API consumers no longer read stale volume data. Papers already in database keep a `DOCUMENT` without the new key until resaved: run `php scripts/console.php papers:update-document` after deploying (API consumers should read the key as `?? null` in the meantime).
- [#1142](https://github.com/CCSDForge/episciences/pull/1142) Report `database.current.graphical_abstract_file` as `null` instead of `""` in the JSON v2 paper export when the paper has no graphical abstract, and drop the dead `unset()` that was meant to do it. Consumers must treat both `null` and a missing key as "no graphical abstract".
- [#1125](https://github.com/CCSDForge/episciences/pull/1125) Block review report attachment downloads for users with a declared Conflict of Interest (COI).
- [#1125](https://github.com/CCSDForge/episciences/pull/1125) Ensure paper authors' access precedence over editorial staff COI checks when downloading review report attachments.
- [#1132](https://github.com/CCSDForge/episciences/pull/1132) Pass `previousVersion` context to `hookVersion` in `savenewpostedversionAction` to correctly update Zenodo version identifiers when posting a new version.
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Define missing `RVID` constant in `ZbjatsZipperCommand` CLI bootstrap.
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Allow non-numeric volume numbers (`varchar(6)`) in volume management forms.
- [#1113](https://github.com/CCSDForge/episciences/pull/1113): Stream Crossref DOI XML in-memory and scope volume/DOAJ caches under `rvcode`.
- [#1111](https://github.com/CCSDForge/episciences/pull/1111): Allow authorized roles to visualize all bibliographic references on unpublished papers.
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Add explicit `string` type hint to `Ccsd_Website_Header::$_langDir` for PHP 8 compatibility.
- [#1144](https://github.com/CCSDForge/episciences/pull/1144): Stop `Episciences_Submit::getDoc()` from crashing on a `latestObsoleteDocId` that does not resolve. The value arrives straight from the `/submit/getdoc` POST, so `partialGet()` returns `null` for a stale docid or one belonging to another journal, and the previous paper was dereferenced without a check — `Call to a member function isTmp() on null`. The lookup now degrades to "no previous version", which every downstream check already handles, and the real latest version is still found by `findExistingDocId()`. Same for a temporary paper with no previous version, which indexed an array with `array_key_first([])`. The `addContext()` call feeding the `hookVersion` parameters is guarded too: it takes a non-nullable `Episciences_Paper`, and the `TypeError` it raised is an `Error`, which `getDoc()`'s `catch (Exception)` does not intercept.
- [#1144](https://github.com/CCSDForge/episciences/pull/1144): Restore submissions from Cryptology ePrint and DSpace, broken by the `hasConceptIdentifier()` capability check introduced above: that check was scoped to Zenodo's own hooks interface, while Cryptology ePrint's and DSpace's hooks set a concept identifier through `hookApiRecords()` without implementing it. Every submission (or new version) from these two repositories therefore threw `InvalidArgumentException` in `Episciences_Paper::setConcept_identifier()`, caught as a generic error by `Episciences_Submit::getDoc()`. The capability is now a dedicated `ConceptIdentifierInterface`, implemented by all three hook classes.
- [#1144](https://github.com/CCSDForge/episciences/pull/1144): Stop `Episciences_Submit::getDoc()` from throwing a `TypeError` when a temporary previous paper has no previous version of its own: `getPreviousVersions()` returns `null` (not `[]`) in that case, and `array_key_first([])` requires an array.
- [#1148](https://github.com/CCSDForge/episciences/pull/1148) Scope volume paper queries to the volume's own `rvid` instead of the global `RVID` constant in `Episciences_Volume::getPaperListFromVolume()`, fixing empty paper lists in multi-journal CLI batch runs (`zbjats:zip`).
- [#1148](https://github.com/CCSDForge/episciences/pull/1148) Scope the `vid` filter subquery to the requested journal's `rvid` in `Episciences_PapersManager::getVolumesQuery()`, and accept uppercase `'RVID'` key in `applyFilters()`.
- [#1148](https://github.com/CCSDForge/episciences/pull/1148) Ensure zbJATS ZIP files (permissions `0644`) and destination directory (`0755`) are readable by all users, skip archive creation when there are no published papers, and check `ZipArchive::close()` return value.
- [#1149](https://github.com/CCSDForge/episciences/pull/1149): Wrap Messenger message dispatching in `tryGetPort()` across `RevalidationService` and `SolrIndexing` to prevent lazy DBAL connection failures from interrupting database writes.
- [#1089](https://github.com/CCSDForge/episciences/pull/1089): Ensure Solr indexing only processes published papers (`STATUS_PUBLISHED`).
- [#1149](https://github.com/CCSDForge/episciences/pull/1149): Scope Messenger transports to distinct `queue_name` identifiers (`solr_index` and `next_revalidation`) to avoid cross-queue message collisions.
- [#1149](https://github.com/CCSDForge/episciences/pull/1149): Prevent Next.js cache revalidation exceptions from interrupting paper deletion in `Episciences_PapersManager::delete()`.
- [#1174](https://github.com/CCSDForge/episciences/pull/1174) Fix `%%PERMANENT_ARTICLE_ID%%` tag availability in reviewer invitation and reminder email templates, use normalized docid in `%%PAPER_ID%%` tag and generated URLs, and scope article-id/permanent-id pairing to each recipient construction.
- [#1186](https://github.com/CCSDForge/episciences/pull/1186) Require POST and validate CSRF token in `savenewpostedversionAction`, and send CSRF token from version editing form AJAX submissions.
- [#1184](https://github.com/CCSDForge/episciences/pull/1184) Normalize hook version parsing for posted repository versions, ensure Zenodo's `hookVersion` returns a normalized version, and reject non-scalar latest repository versions before rights checks.
- [#1182](https://github.com/CCSDForge/episciences/pull/1182), [#1183](https://github.com/CCSDForge/episciences/pull/1183) Recover all creator affiliations (not just the first one) from DataCite OAI records for Zenodo, and ensure ORCID matching takes precedence over name matching.
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Prevent description language fallback from overwriting existing abstracts when updating paper metadata.
- [#1161](https://github.com/CCSDForge/episciences/pull/1161), [#1162](https://github.com/CCSDForge/episciences/pull/1162) Centralize account email availability checks and enforce uniqueness (`User_EmailPolicy`), revalidate email availability against the saved value, invalidate stale identity cache before refreshing session after email changes, and restrict `forward-controller`/`forward-action` to safe route segments.
- [#1157](https://github.com/CCSDForge/episciences/pull/1157) Handle COAR Notify inbox edge cases: add `STATUS_OUTDATED` to stop retrying superseded notifications, tolerate `object.url` as fallback for `ietf:item`, accept `coar-notify:EndorsementAction` from HAL, handle double-JSON-encoded payloads, and fix bootstrap ordering in `ProcessInboxNotificationsCommand`.
- [#1153](https://github.com/CCSDForge/episciences/pull/1153) Honor custom review mail display code in automatic reminders (`reminders.php`).
- [#1150](https://github.com/CCSDForge/episciences/pull/1150) Escape email subjects in paper history and log views to prevent stored XSS.
- Retain existing `WHEN` timestamp value during assignment updates in `Episciences_Assignment::save()` ([RT#294893](https://github.com/CCSDForge/episciences/pull/1171)).
- Prevent paper registration failure when the OAI `RECORD` value is null, allow marking older versions obsolete ([RT#296898](https://github.com/CCSDForge/episciences/pull/1165)), and fix failure to update to the latest version ([RT#296918](https://github.com/CCSDForge/episciences/pull/1166)).
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Simplify paper modification request cancellation by linking the action form directly to the article's current status instead of requiring a new parent-linked comment.
- [#1190](https://github.com/CCSDForge/episciences/pull/1190) Resolve bibliographic reference PDF URL from the paper's own journal and front version.
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Define `RVID` and ensure write-free execution in `doi:manage --dry-run`.
- [#1152](https://github.com/CCSDForge/episciences/pull/1152): Rename `--version` option to `--paper-version` in `export:papers` to prevent collision with Symfony Console's application version option.
- [#1151](https://github.com/CCSDForge/episciences/pull/1151): Register `Zend_Translate` before journal locking in `import:papers`.
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Stop console progress bars from garbling interleaved log output.
- [#1164](https://github.com/CCSDForge/episciences/pull/1164): Fix BAOBAB repository ID collision with existing id 21.
- [#1369](https://github.com/CCSDForge/episciences/pull/1369): Paper volume assignment: checks hardened.
- [#1371](https://github.com/CCSDForge/episciences/pull/1371): Review report attachments: checks hardened.
- [#1370](https://github.com/CCSDForge/episciences/pull/1370): Volume and section pages: checks hardened.
- [#1360](https://github.com/CCSDForge/episciences/pull/1360): Token checks hardened.
- [#1231](https://github.com/CCSDForge/episciences/pull/1231) Website header: only administrators, chief editors, secretaries, webmasters and root can edit it, and the form requires a CSRF token. The generated header escapes every value and only keeps http(s), mailto and tel links. A submission with an invalid CSRF token is not saved: the form is shown again with an error message. Labels still accept the entities already typed, line breaks and the `b`, `strong`, `i` and `em` tags without attributes; any other markup is now shown as text. The CSS style of a label only keeps typographic properties (no positioning, background or `url()`) and its CSS classes are limited to valid class names. Run `website:regenerate-headers --all` once after deployment to rewrite the existing header files, which are otherwise only regenerated when a journal saves its header.
- [#1216](https://github.com/CCSDForge/episciences/pull/1216) Paper illustration (graphical abstract) upload: the actual MIME type is now checked (the extension alone, case-sensitive, was trusted), SVG is no longer accepted, and access checks are tightened.
- [#1176](https://github.com/CCSDForge/episciences/pull/1176) Update `league/commonmark` to 2.10.1 to patch DoS vulnerability in Attributes extension.
- [#1175](https://github.com/CCSDForge/episciences/pull/1175) Patch transitive npm vulnerabilities flagged by Dependabot in the build/test toolchain via yarn resolutions.

### Performances

- [#1143](https://github.com/CCSDForge/episciences/pull/1143) Memoise the paper's primary volume on the `Episciences_Paper` instance, so `toJson()`, `getXml()` and `XmlExportManager::xmlExport()` share a single lookup instead of loading it twice: 38 to 34 queries per paper export.
- [#1143](https://github.com/CCSDForge/episciences/pull/1143): Stop reloading volume settings from `Episciences_Volume::getProceedingInfo()`; every caller reaches it through `isProceeding()`, which already needs them loaded.
- [#1143](https://github.com/CCSDForge/episciences/pull/1143): Load every volume's settings in one query on `/browse/volumes` via `Episciences_VolumesManager::loadSettingsForVolumes()`, instead of one query per volume.
- [#1203](https://github.com/CCSDForge/episciences/pull/1203) Build the web translator once per request from an explicit, sorted list of dictionaries (`Episciences\Translation\TranslatorFactory::create()`): the application languages directory is no longer scanned twice and the 220 e-mail templates (`<locale>/emails/*.phtml`) are no longer included and rejected on every request (~3.7 ms to ~0.4 ms per request under PHP-FPM with OPcache). Duplicate keys now resolve in a filesystem-independent order.
- [#1204](https://github.com/CCSDForge/episciences/pull/1204) Build the CLI translators (`Script::initTranslator()`, `reminders.php`, `inbox:process`, `solr:*`, `UpdatePapersDocumentCommand`) with the same `TranslatorFactory` as the web: same dictionary order, e-mail templates no longer included, journal dictionaries loaded last. The locale each script used is unchanged.

### Removed

- [#1151](https://github.com/CCSDForge/episciences/pull/1151): Remove legacy interactive `scripts/update_papers.php` script (replaced by `import:papers` CLI command).
- [#1144](https://github.com/CCSDForge/episciences/pull/1144): Drop the redundant `!$previousPaper->hasHook` guard from `Episciences_Submit::assertDateTimeVersion()`. The branch is selected by the `UPDATE_DATETIME` key, which only ever reaches the result from a repository's `hookApiRecords()`, so the guard added nothing — and it dereferenced a nullable `Episciences_Paper`, raising `Attempt to read property "hasHook" on null` whenever `partialGet()` returned nothing for an existing `docId`. `Episciences_Paper::$hasHook` now has no caller left and is marked `@deprecated`.
- [#1144](https://github.com/CCSDForge/episciences/pull/1144): Remove the dead `hasHook` plumbing left behind now that repository capabilities are asked for explicitly: the `hasHook` JavaScript global on the article and submission pages (declared, assigned from `/submit/ajaxhashook`, never read), the `hasHook` view variable of the version-number form, and the `h_hasHook` hidden form element, whose value came from a `$defaults['hasHook']` key that had been commented out. `/submit/ajaxhashook` now answers `isRequiredVersion` only.

### Refactored

- [#1151](https://github.com/CCSDForge/episciences/pull/1151) Refactor `import:papers`, `import:volumes`, and `import:sections` console commands to delegate business logic to dedicated `Episciences\Paper\Import\*`, `Episciences\Volume\Import\*`, and `Episciences\Section\Import\*` classes with testable `Row` and `Importer` components.
- [#1144](https://github.com/CCSDForge/episciences/pull/1144): Route `Episciences_Submit::getRepositoriesForm()` and `getNewVersionForm()` through `Episciences_Repositories::isVersionRequired()` instead of calling `callHook('hookIsRequiredVersion', ...)` directly and re-implementing its `[]` → required fallback locally, so the two form-building sites this PR left behind stay in sync with the centralized default.
- [#793](https://github.com/CCSDForge/episciences/issues/793) Add `hookFilterMetadata` repository hook and strip surplus arXiv `dc:description` comment nodes at ingestion.
- [#1137](https://github.com/CCSDForge/episciences/pull/1137) Strip HAL's non-abstract `dc:description` markers (`International audience`, `National audience`, `soumission à Episciences`) at ingestion instead of filtering them in every consumer. A new `Episciences_Repositories_HAL_Hooks::hookCleanXMLRecordInput()` removes the nodes from the raw OAI record before it reaches `PAPERS.RECORD`, so the two independent render paths — `Paper::getMetadata()` and `Paper::getXslt()` → `public/xsl/*.xsl` — stay consistent on their own. Removes the eight downstream workarounds in `Paper::getAbstractsCleaned()`, `Paper_Export`, the DataCite and zbJATS exports and the three paper XSLTs, and fixes the TEI export, which never filtered the marker at all. Matching is content-based and case-insensitive on normalized whitespace, so a real (possibly multilingual) abstract can never be dropped. `National audience` was never filtered anywhere and was displayed as an abstract; it is now handled with the others. Existing rows are migrated by the new `papers:clean-hal-descriptions` command (`--dry-run`, `--update-document`, `--no-reindex`).
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Remove static `Ccsd_Auth` dependencies to improve testability.
- [#1148](https://github.com/CCSDForge/episciences/pull/1148): Simplify portal module and remove dead code.
- [#1089](https://github.com/CCSDForge/episciences/pull/1089) Replace legacy Solr indexing (`Ccsd_Search_Solr_Indexer*`, `solrJob.php`, `INDEX_QUEUE` polling) with decomposed `DocumentBuilder` field builders and Messenger message handlers.
- [#1149](https://github.com/CCSDForge/episciences/pull/1149): Migrate Next.js cache revalidation off the legacy `queue_messages` table and its cron consumer (`scripts/NextRevalidationQueue.php`) onto the same Symfony Messenger + Doctrine DBAL infrastructure as Solr indexing, on its own `next_revalidation` transport so a slow Solr document build never blocks a cheap revalidation POST. The Messenger plumbing itself (transports, buses, worker event dispatcher, bounded-retry dispatch, dispatch-failure store) is extracted out of the Solr-only code into a generic `Episciences\Messenger\*` library that both producers now share, and `solr:worker`/`solr:queue` are replaced by transport-agnostic `episciences:worker`/`episciences:queue --transport=<solr_index|next_revalidation>` commands (see `docs/console-commands.md#messenger-queues`, `docs/next-revalidation.md`). `RevalidationService::revalidateOrEnqueue()` (synchronous POST with queue fallback) is removed — every call site is now fully asynchronous — and `next:revalidate-cache` gains a variadic tag argument and a `--queue` option.
- [#1179](https://github.com/CCSDForge/episciences/pull/1179) Bump `monolog/monolog` to `^3.0` (`psr/log` to `3.x`) and add `Episciences\Log\LoggerFactory` (`rotating()` / `cli()`), routing the previously duplicated `RotatingFileHandler`/CLI logger setup through it (`MonologFactory`, `Notify/Hal`, `Notify/Reader`, both CAS adapters, `AbstractScript`, the Messenger queue/worker commands, `Solr/BootstrapsSolrEnvironment`), and dropping `Episciences\Messenger\Log\CliLoggerFactory`. `ProgressAwareStreamHandler::write()` is adapted to the Monolog 3 `LogRecord` handler contract, and `ScholexplorerApiClient::create()` now builds an explicit fallback logger (Monolog 2 removed the implicit `php://stderr` handler-less fallback, so records would otherwise be silently dropped). Log lines now use Monolog 3's default ISO 8601 timestamp instead of the previous `Y-m-d H:i:s` format.
- [#1178](https://github.com/CCSDForge/episciences/pull/1178) Extract available repository version lookup into `Episciences\Paper\RepositoryVersionsService`, make collaborators injectable, distinguish Dataverse major and minor versions, and handle Guzzle exceptions on bioRxiv and Dataverse API calls.

## v1.0.57.1 - 2026-10-22

### Fixed

- Fix a fatal error during bootstrap (`TypeError` from `Episciences_Auth::getRoles()`) when the roles of the logged-in user cached in the session had been loaded for another journal: the user now falls back to the member role (`Episciences_Auth::getRoles()`).
- [#1298](https://github.com/CCSDForge/episciences/pull/1298): Fix new and temporary versions of an imported paper being saved as imported: the version is cloned from the previous one and kept its `FLAG`, which is now reset to `submitted` (`PaperController::initializeNewPaper()`, `PaperController::savetmpversionAction()`).
- Fix `Episciences_Paper::isImported()` comparing the publication date with a missing acceptance date: the check is skipped when no acceptance date is known.

## v1.0.57 - 2026-10-21

### Added
- [zbJATS] `zbjats:zip` caches the downloaded PDF and zbJATS XML files (Symfony Cache) instead of writing loose files, supports the new front-end URLs and gains a `--remove-cache` option to fetch everything again.
- [Bibliographic references] `enrichment:extract-biblio-refs`: review status options, reference counts per DOCID at the end of the run; published papers are only processed with the opt-in `--published` option. See `docs/biblioref-extraction.md`.

### Changed
- The application runs on PHP 8.3: the Docker image uses PHP 8.3. PHP 8.1 remains supported.
- The continuous integration workflows now generate the configuration and the database the PHPUnit
  bootstrap requires. The test suite was aborting before its first test and reporting success: no
  PHP test had ever actually run on CI.
- A command line script called with an unknown option now exits with an error code instead of 0,
  so a cron or a CI job is no longer told it succeeded.
- Sitemap: only public front-end URLs are advertised (whitelist of public pages, articles by paper id without duplicates, `/boards` added, `/news` and `/articles-accepted` only when the journal has content for them).
- Cancelling a modification request no longer requires a new comment: the form is linked to the current status of the paper.
- The new version form is hardened.
- Update dependencies.

### Fixed
[RT#293890]:
- Sorting by invitation status does not reflect the actual situation:
    A reviewer’s report is categorised as an "Additional reviewer’s report",
    whereas this should only occur in cases where an editor adds a review directly 
- The dashboard does not display pending invitations that were sent via a temporary account.
- Reviewers were listed once per assignment history row on the paper page, instead of once per invitation.
- An expired invitation no longer keeps its paper pinned to the reviewer's assigned papers list.
- A reviewer holding a temporary account and invited more than once on the same paper was returned
  without any identity, which made the paper page fail.

[RT#301096]:
- An editor (or guest editor) assigned to a paper could not access its previous versions:
  the assignment is now checked on the latest version.
- Permissions are now also checked on obsolete versions in the paper management page.
- On the page of a previous version, the assigned editor (or guest editor) can now see the reviews
  and the non-public details.
- A guest editor (or copy editor) assigned to a paper could not download the review report
  attachments ("File not found"): the download permission now relies on the assignment check,
  same as the review display.

[RT#296918]:
- Updating a paper to the latest version of its HAL or Zenodo deposit failed: a HAL connection error no longer interrupts the process and only Zenodo versions newer than the current one are offered.

[RT#297893]:
- Repository versions posted as a new version (e.g. `v1.2.3`) are normalised the same way for every repository; an invalid value no longer makes the update fail.

[RT#294893]:
- Updating an existing assignment no longer resets its date (`WHEN`).

- Fix editor-to-author message notifications being lost or reported as sent when they were not: a plain exception while notifying another assigned editor no longer skips the author email, the author send result is checked, and the editor is warned when a notification could not be queued (`PaperDefaultController::newCommentNotifyManager()`, `AuthorEditorCommunicationControllerTrait`).
- Fix paper status/revision emails sent from modals being logged as `CODE_MAIL_SENT` in the paper history even when `writeMail()` failed (`PaperDefaultController::sendMailFromModal()`).
- Fix submission acknowledgment never reaching the author (and co-authors) when no editorial committee member is left to notify, e.g. a chief editor submitting to their own journal (`Episciences_Submit::sendNotifications()`, regression from v1.0.54).
- Fix conflict-of-interest filtering of submission recipients comparing UIDs against list positions instead of UID values (`Episciences_Submit::filterConflictRecipients()`).
- Fix HAL and arXiv submissions keeping the version suffix in the stored identifier (e.g. `2310.02192v2` instead of `2310.02192`) with a mismatching version: the trailing `vN` is now removed server-side and used as the document version (`Episciences_Submit::getDoc()`).
- [Zenodo] Fix a new version stored with the Zenodo identifier in `VERSION` instead of an incremented version number, and `IDENTIFIER` never updated (`AdministratepaperController::savenewpostedversionAction()`).
- [Zenodo] All the affiliations of each creator, with their ROR identifiers, are now imported from the DataCite OAI-PMH record; the REST API only returns one affiliation per creator. Applies to new imports only.
- [Zenodo] A description whose language has no ISO 639-1 code no longer overwrites another abstract.
- [#793](https://github.com/CCSDForge/episciences/issues/793) [arXiv] Only the first `dc:description` is kept as the abstract; the following ones (author comments, publication notes) are discarded.
- Bibliographical references were dropped when a paper document was regenerated from the command line: the PDF URL is now built from the paper's own journal and front-end version (`Episciences_Paper::getBibRef()`).
- Papers without a graphical abstract rendered a broken image (`/public/documents/{docId}/null`).
- Volume numbers that are not numeric (e.g. `S1`) were truncated when saving the volume form.
- The email change form now checks the availability of the address actually saved.
- OAI-PMH client: a non-XML `GetRecord` response (e.g. an HTML error page) now raises a `Ccsd_Error` instead of a `TypeError`.
- `zbjats:zip` no longer reports a ZIP archive as created when no file was written, defines `RVID` from `--rvid`, and processes every journal of a multi-journal run (volume papers are filtered by the volume's own journal).
- Fix the redirection after saving the refused papers monitoring.
- `php console.php` failed for every command because `enrichment:extract-biblio-refs` could not be loaded before the application bootstrap.

## v1.0.56.1 - 2026-08-04

### Added

- [CLOCKSS] Additional article URLs, published ahead of the actual switch to ease harvesting during the transition period: `/articles/{paperid}` and `/articles/{paperid}/download`, both also accepting an optional `en`, `fr` or `es` language prefix (e.g. `/en/articles/{paperid}`). They are addressed by paper id — the canonical reference, as used by the new interfaces — and answer `200` with the published version, without redirecting to its docid: `Episciences_ArticleAlias_Plugin` resolves the paper id at routing time. A docid is still accepted, and the historical `/{docid}` and `/{docid}/pdf` URLs are unchanged.
- [#1011](https://github.com/CCSDForge/episciences/issues/1011) Redesign the "Manage the journal" dashboard panel as a four-quadrant grid (evaluation, revisions & suggestions, copy-editing & publication, archives), with a compact paper search box moved into each panel header.
- [#1011](https://github.com/CCSDForge/episciences/issues/1011) Add a "decision suggestion" filter (acceptance / refusal / revision) to the paper list, and show the number of papers with a pending suggestion on the dashboard. A suggestion stops being counted as pending once the editor in chief has ruled, whether by accepting the paper or by requesting revisions. The filter is restricted to users allowed to manage papers.

### Fixed

- Allow paper authors to download review report attachments after an editorial decision by aligning authorization checks in `FileController::reportAction()`.
- Fix XML export corruption during Solr indexing by checking `isRegistered()` in `AppRegistry::getMonoLogger()` instead of catching exceptions.
- Fix `TypeError` in `ZbjatsTools` and `BiblioRefApiClient` by normalizing CSL response parsing to accept both array and JSON-encoded string formats from the bibliographic reference API.
- [#1118](https://github.com/CCSDForge/episciences/issues/1118) Add missing French and English translations for intra-work relationship types and group headers in linked data forms.

### Changed

- Update dependencies.

## v1.0.56 - 2026-07-16

### Added
- [CLOCKSS] Include the CLOCKSS Permissions Statement to allow archiving and ingestion of open access Archival Units.
- [Bibliographic References] Display open-access links (retrieved e.g. from OpenAlex) when available and distinct from the DOI link.
- [OpenAlex] Support configuring and appending an `api_key` query parameter to OpenAlex API requests when the `OPENALEX_APIKEY` constant is defined.
- For submissions containing multiple PDF files, it is now possible to designate the main file. This is the file that will appear in previews on public websites.

- Migration of captcha system (hCaptcha/reCAPTCHA) to a self-hosted, privacy-friendly solution: **ALTCHA** (utilizing the Argon2id PoW algorithm and bundled via Webpack).
- Export journal ISSN as `dc:identifier` (`urn:ISSN:...`) in OAI-PMH ListSets.
- Add Cron daemon to the PHP-FPM container to automatically run the mail queue flushing command every minute in the development environment.
- Add a visual count badge in the bibliographical references panel indicating the number of automatically detected problematic references.
- [#1061](https://github.com/CCSDForge/episciences/pull/1061) Allow secretaries and editors to accept a review invitation on behalf of the reviewer.
- [#937](https://github.com/CCSDForge/episciences/issues/937) Admin paper list (`/administratepaper/list`): columns **Reviewers**, **Editors**, **Copy editors**, and **Contributor** are now sortable server-side.
- [#1058](https://github.com/CCSDForge/episciences/pull/1058) OAI-PMH ListSets: add `<setDescription>` with Dublin Core metadata (title, publisher, date, description, subjects) for journal sets.
- Volume and section reordering: added editable position inputs to reorder them directly by typing numbers.
- Volume settings: added copy-to-clipboard buttons for volume access codes in the volumes list and edit pages.
- Website settings: added support for journal description, keywords, and creation year fields.
- MIME type: added support check for `file` binary presence on the system in `FileBinaryMimeTypeGuesser`.
- [#922](https://github.com/CCSDForge/episciences/issues/922) Add cover letter requirement setting for file attachments. Initial submission form supports three options: disabled (hidden), optional, or required. Author comment form on paper page supports two options: disabled (hidden) or displayed.
- [#1081](https://github.com/CCSDForge/episciences/pull/1081) Add dedicated cover image upload interface to the volume edit page (`/volume/edit/`), replacing the legacy `tile` metadata naming convention.
- [#1087](https://github.com/CCSDForge/episciences/pull/1087) Add a console command `users:normalize-affiliations` to normalize and backfill existing user affiliations data to `{label, rorId}`.

### Changed

- Remove redundant per-type add buttons in linked-data panels.
- Add Subresource Integrity (SRI) to CDN-hosted `cookieconsent.min.js`.
- Remove flag emojis from language-switcher dropdown links.
- Refactor `AccessControlControllerTrait` to reduce cognitive complexity.
- MySQL 8.4 compatibility:
  - Migrate `ON DUPLICATE KEY UPDATE column = VALUES(column)` statements to the modern `AS new_row ... UPDATE column = new_row.column` syntax.
  - Drop the non-standard foreign key `paper_projects_ibfk_1` from the `paper_projects` schema.
- Add unit tests to cover `updateNestedJsonDocument()` and `savemasterfileAction()` wiring.
- [#1080](https://github.com/CCSDForge/episciences/pull/1080) Replace cover letter requirement magic numbers with class constants in `Episciences_Review` and related managers.
- Replace native language switcher dropdown with an accessible WAI-ARIA custom dropdown.
- Route development emails to a local Mailpit SMTP server instead of dumping them to the UI, and remove legacy UI mail dump.
- Development Docker environment: delegate DB, Solr, ZooKeeper, and phpMyAdmin services to the centralized `episciences-infrastructure` repository, and route local traffic via Traefik with default HTTPS support.
- Align document relationship types with HAL schema and refactor their configurations.
- Migrated ROR (Research Organization Registry) API integration to v2.
- Upgraded `symfony/cache` to `^6.4` and updated `shardj/zf1-future` dependencies.
- Sitemap generation:
  - Added per-language URL prefixes based on the `WEBSITE_SETTINGS` configuration.
  - Added individual volume and section pages (`/volumes/{vid}` and `/sections/{sid}`) to the sitemap.
  - Replaced static `changefreq` and `priority` elements with real last modification dates (`lastmod`).
- Replaced jQuery UI sortable with SortableJS for better volume and section reordering behavior and touch support.
- Modernized section list datatable from DataTables 1.9 to 1.10 API.
- [#952](https://github.com/CCSDForge/episciences/issues/952) Add EiC, Editorial Sec and Administrators to recipients of "New answer to your revision request: comment" (paper_revision_answer).
- [#1038](https://github.com/CCSDForge/episciences/issues/1038) It is now possible to publish the article at any stage of the editorial process if it is accepted.
- Paper admin: modal save now does a targeted AJAX refresh instead of a full page reload.
- Paper admin: other volumes form replaced by a Tom Select `<select multiple>` (`checkbox_options` plugin).
- Paper admin (i18n): "Master volume" renamed to "Main volume".
- Admin paper list: filter panel reorganised into 3 rows — Status/Editors/Reviewers on the first row, Volume+DOI on the second, Section+Repositories on the third; Volume and Section are wider (`col-sm-8`) to accommodate long titles.
- Admin paper list: removed redundant page description blockquote.
- [#998](https://github.com/CCSDForge/episciences/issues/998) Improved COI declaration button labels: "Continue (No conflict of interest)" / "Stop (I have a conflict of interest)".
- Modernized `Ccsd_Form_Filter_Clean` filter and `Ccsd_Form_Validate_NotSame` validator (introduced strict typing, comprehensive type hinting, and robust recursive array filtering for the `Clean` filter).
- Display the Article status and Versions panels side by side in the paper administration view, and render the versions list as a condensed table.

### Performances

- Eliminate N+1 query patterns on the volume list page (reducing SQL queries from 894 to ~4).
- Batch-load mail templates in 2 SQL queries instead of 2×N.
- Implemented PSR-6 request-scoped caching for database entities (authors, projects, comments, and user assignments repositories) to reduce database queries.
- Eliminated N+1 query patterns on paper list pages by batch-loading users and roles in chunks of 1000 and priming a request-level identity map cache before render loops (`AdministratepaperController`, `UsersManager`).
- `loadRoles()` is now lazy: returns immediately when roles are already loaded, avoiding redundant per-user DB queries in callers such as `AdministratemailController::getcontactsAction()`.
- [#937](https://github.com/CCSDForge/episciences/issues/937) Sorting by Reviewers / Editors / Copy editors uses a derived-table `LEFT JOIN` with `MIN(SCREEN_NAME)` aggregation (single evaluation per query) rather than a correlated subquery.
- Paper admin: volume/section assignment now uses a native `<dialog>` modal with Tom Select; `paper-assignment-modal.js` (vanilla JS) replaces `volume-assignment.js` and `section-assignment.js`.
- Paper admin: Tom Select `dropdown_input` and `remove_button` plugins in modal selects.
- Admin paper list: Tom Select search on all 7 filter selects (Status, Volume, Section, Editors, Reviewers, DOI, Repositories) — type to filter within long lists, animated chevron indicates dropdown, placeholder shows "All" when nothing is selected.
- Avoid repeated `REVIEW_SETTING` queries in a single request by caching loaded review settings on the current review object and sharing cached review instances between `RVID` and `RVCODE` lookups.

### Fixed

- Fix PHP 8 compatibility by explicitly declaring `Ccsd_Website_Header::$_langDir` as `string` to prevent fatal type variance errors in subclasses.
- Fix deprecation warning "Implicit conversion from float to int loses precision" when updating metadata.
- Fix missing translation caused by a curly apostrophe character (`’`) in templates.
- Fix application error in `Episciences_Paper_FilesManager::getMainFile()` where a null `$docId` parameter caused a type crash.
- Fix malformed `Content-Type` headers in COAR Notify client requests sent to HAL by injecting a custom cURL HTTP layer (`CoarNotifyHttpLayer`).
- Fix JSON path mapping in `updateNestedJsonDocument` (`$.document.database.mainPdfUrl` -> `$.database.current.mainPdfUrl`) and add a null-safe operator to database preparation.
- Adapt the master file choice logic so that the option to select a main file does not apply to Software and Dataset submissions.
- Fix COAR Notify Location-header lookup warnings.
- [#1087](https://github.com/CCSDForge/episciences/pull/1087) Normalize user affiliations to `{label, rorId}` format during account signup to ensure shape consistency with profile edits.
- [#1080](https://github.com/CCSDForge/episciences/pull/1080) Fix cover letter validation error target (attaching the error to the file element instead of the comments field) and default the setting value to optional (1) for older reviews.
- Escaping of XML special characters in OAI-PMH ListSets and setDescription (by using `createTextNode`).
- Explicitly set permission to `0644` on uploaded volume metadata files.
- Fix linked-data: remove premature `changePlaceholder` calls before AJAX resolves.
- [#1059](https://github.com/CCSDForge/episciences/issues/1059) Fixed method naming inconsistency (`RelationsShips` → `RelationShips`) in `Episciences\Paper\Relationship` and its callers; added missing `string` type hint on closure parameter to comply with PHPStan level 6.
- [#1035](https://github.com/CCSDForge/episciences/issues/1035) Fixed an issue where editors were unable to proceed to the "copy editing" stage because the transition button was hidden behind an incorrect conditional block in the status dropdown menu.
- Prevent the submission of a dataset or software that does not include a descriptor.
- [#1048](https://github.com/CCSDForge/episciences/issues/1048) Volume metadata: quotes in preface/content caused JSON parsing error when editing. Removed `double_encode=false` from `form.phtml` display while keeping it in `Volume.php` save to prevent double-encoding (#962).
- [#1039](https://github.com/CCSDForge/episciences/issues/1039) The MIME type for docx files is detected as "application/octet-stream".
- Fixed crash (`TypeError`) in PHP 8.1 in `Episciences_Form_Validate_MimeType` when the file parameter is not an array.
- Fixed the `%type%` placeholder not being included in validation error messages when file upload failed due to incorrect MIME type.
- Fixed the `%%SUBMISSION_DATE%%` email tag using the paper creation/update timestamp instead of the actual initial submission date.
- Fixed volume editor list not refreshing after save in volume settings.
- Fixed section refresh updating all rows instead of only the changed paper row in the section list.
- Fixed deadline modal submitting form natively instead of via AJAX.
- Fixed report attachment deletion redirecting reviewers away from the rating page.
- Fixed reviewer role not being saved when accepting a review invitation.
- Validated comment attachment extensions to reject disallowed file types.
- Trimmed visit log entries by keeping only client IP and proxy checks to reduce IPv6 log entry size.
- Fixed Application Error when calling `Episciences_Submit::assignEditors()` where `$sid` or `$vid` arguments were passed as string instead of integer or null.
- Application error: Call to a member function getVol_num() on bool.
- `scripts/update_papers.php`: fixed issue where importing a new version (e.g. version 2) of an existing paper (e.g. version 1) overwrote the version 1 entry in the database instead of creating a new version record.
- BibTeX export: month field was rendered in the user's UI locale (e.g. `mai` for French users) instead of English (`May`); locale is now forced to `en` in the BibTeX template.
- [#1030](https://github.com/CCSDForge/episciences/issues/1030): missing "Ask the author for the sources (copy editing by the journal): because the "Allow post - acceptance revisions of articles" option is used, which alters the workflow steps, as it is assumed that the journal already has the source files. At this stage, it is now possible to request the sources.
- Paper admin: closed modal remained visible (`display:flex` SCSS overrode native `dialog:not([open])` behaviour).
- Paper admin: Tom Select selected items now styled as blue pills in the modal.
- Paper admin: translation failure on volume-alert text (curly apostrophe in `views.php` vs plain ASCII in template).
- Paper admin: "Assign editors" checkbox now disabled+unchecked when no section is selected.
- Paper admin: article position badge wrapped in a Bootstrap `label-default` span with an accessible tooltip.
- Paper admin: main volume cell not updated in list after remove+reassign (stale `btn.dataset.vid` + missing fallback in `refreshallmastervolumesAction` for papers without a position row).
- Admin paper list: `checkFilterParams` crashed with `TypeError: Cannot read properties of null (reading 'length')` when clicking "Filter" with Tom Select multiselects returning `null` for empty selections; fallback to `['']` restores expected behaviour.
- [#930](https://github.com/CCSDForge/episciences/issues/930) New email template tags for volume metadata: `%%VOLUME_NUMBER%%`, `%%VOLUME_YEAR%%`, and `%%VOLUME_TYPE%%`.
- Mailing lists: added `created_at` and `updated_at` columns to the `mailing_lists` table.
- Mailing lists: four MySQL triggers propagate `updated_at` to the parent row when individual members or roles are modified.
- Mailing lists: `v_mailing_lists_resolved` view now exposes `list_created_at` and `list_updated_at`.
- Mailing lists: "Last updated" column displayed after "Name" in the dashboard table.
- Mailing lists: creation date displayed (read-only) in the list edit form.
- Fix an unterminated SQL string literal in `Episciences_User::filterUsers()` when filtering users without roles.
- Fix history filter date popover sizing, correct jQuery UI datepicker positioning/z-index, and fix calendar-icon click interaction in the paper administration view.
- Fix multiple bugs and potential XSS issues found during a public JavaScript audit (including strict tooltip option defaults, escaping regex patterns in search inputs, and removing incorrect JSON dataType requirements).
- Improve `Episciences_Paper_FilesManager::syncFiles()`: generate unique self-link hashes to prevent database collisions when file links are empty or set to `#`, resolve argument order in file difference checking, and clean up paper file deletion logic.
- [#1125](https://github.com/CCSDForge/episciences/pull/1125) Improve report attachment access control: allow paper authors to download, block users with declared COI.
### Deprecated

- Deprecate obsolete `Ccsd_Form_Element_Thesaurus` form element (scheduled for removal).

### Removed

- [#1088](https://github.com/CCSDForge/episciences/pull/1088) Remove unused `AGENT`, `CITY`, `LAT`, and `LON` columns from the `PAPER_STAT` table and delete the legacy `scripts/stat.php` script (superseded by the `stats:process` console command).
- Remove obsolete `google/recaptcha` and `neverbehave/hcaptcha` libraries from `composer.json`.
- Removed obsolete, unused, and deprecated authentication adapters: `Asso`, `DbTable`, `Idp`, `Asso/Ext`, and `Orcid` (`Ccsd/Auth`).
- Removed obsolete `DEAD CODE AUDIT` deprecation warnings from `UserFtpQuota` and `UserFtpQuotaMapper` classes.

### Security

- Restructured ACL and CSRF usage
- Cleaned up and restructured CAS and MySQL authentication adapters (`Ccsd/Auth/Adapter/Mysql`, `Ccsd/Auth/Adapter/Cas`).
- Removed obsolete, unused, and deprecated authentication adapters: `Asso`, `DbTable`, `Idp`, `Asso/Ext`, and `Orcid` (`Ccsd/Auth`).
- Translated ACL and Auth comments to English and enforced strict typing on plugins.
- Prevent potential XSS by HTML-escaping user metadata in the email autocomplete suggestions, and sanitize screen names at the source (cleaning tags, control characters, and whitespace).

## v1.0.55.3 - 2026-05-20

### Fixed

- [RT#287093]: Failed to submit "acceptedAskAuthorsFinalVersion" Form: CSRF validation failed (CSRF field missing)
- Adapt "acceptedAskAuthorsFinalVersion" form to the requirements for setting a deadline for requesting a revision after acceptance

### Changed

- [#1010](https://github.com/CCSDForge/episciences/issues/1010) The allowed range for modifying the deadline is now between the original deadline minus "rating_deadline_min" and the original deadline plus "rating_deadline_max".
- [#998](https://github.com/CCSDForge/episciences/issues/998) Improved COI declaration
  button labels: "Continue (No conflict of interest)" / "Stop (I have a conflict of interest)"

## v1.0.55.2 - 2026-05-19

### Fixed

- Improved article URL resolution in `ExtractBiblioRefsCommand` by adding fallbacks to `getMainPaperUrl()` and `getDocUrl()` when the repository template is empty (e.g., for Zenodo).
- Added debug logging for resolved article URLs and included raw response snippets in JSON decode error messages in `ExtractBiblioRefsCommand`.

## v1.0.55.1 - 2026-05-19

### Added

- Legend for bibliographic reference status icons in both admin and public views (publicly shown only when problematic references are detected).

### Changed

- Replaced bibliographic reference status indicators with standardized square icons (red `fa-square-xmark` for problematic, green `fa-square-check` for validated, and gray `fa-square` for automatically extracted references).
- Improved accessibility of bibliographic references (added ARIA landmarks, screen-reader-only status prefixes, descriptions for status badges, and warnings for links opening in new tabs).
- Optimized bibliographic references layout by moving the status legend inline with the action button.
- Renamed 'Not validated reference' to 'Automatically extracted reference' for clarity.
- Renamed 'Manage' button to 'Manage References' / 'Gérer les références' in the administration view.

### Fixed

- Removed obsolete BibTeX import button (feature migrated to an external application).
- Removed hardcoded Semantic Scholar source attribution from bibliographic references display.
- Skip temporary versions (without external repository URL) during bibliographic reference extraction.
- Fixed a missing dependency (`require_once`) for `GetDoiCommand` in `console.php`.

## v1.0.55 - 2026-05-18

### Added

- Automatic detection of problematic papers cited in the references of the papers. This is heavily based on the huge work provided by the Problematic Paper Screener https://dbrech.irit.fr/pls/apex/f?p=9999:1::::::
  For more information: Cabanac, G., Labbé, C., & Magazinov, A. (2022). The ‘Problematic Paper Screener’ automatically selects suspect publications for post-publication (re)assessment.
  Presented at WCRI 2022: 7th World Conference on Research Integrity. arXiv preprint. https://doi.org/10.48550/arXiv.2210.04895

- [#630](https://github.com/CCSDForge/episciences/issues/630) COI (Conflict of Interest) notifications:
    - Email notification to the editor-in-chief when an editor declares a positive COI (answered "yes")
    - Email notification to other assigned editors (if any) when an editor declares a COI
- Many legacy scripts migrated to Symfony Console commands (e.g., `doi:manage` replaces `getDoi.php`, `sitemap:generate --all`, translations update).
- Expanded unit test coverage for repository connectors (Zenodo, BioMedRxiv, ARCHE, Dspace) and COI notifications (+60 tests).

### Changed

- Sending the invitation in the user’s language, including when using the autocomplete input field for CAS users who already have a profile on the site.
- Simplified news add/edit form for a better user experience.
- Refactored OpenAIRE integration into a dedicated `OpenAireApiClient`.
- Improved PHP 8.1 compatibility and robustness across the codebase (removed deprecations and warnings).
- Optimized the submission workflow processing order.

### Fixed

- A bug that likely appeared in the latest update: section and/or volume editors are not assigned automatically, even if the relevant settings are enabled.
- Panel not opening when updating linked data
- Submission of a dataset without a data descriptor due to an error while uploading attached files (one of the file types exceeded the maximum allowed size for that field type)
- Corrected article position in volumes (1-based instead of 0-based) for CSL generation.
- Resolved relative `hydra:next` URLs in sitemap generation.
- Fixed several potential `TypeError` and crashes when metadata or publication dates are missing.

## v1.0.54.3 - 2026-04-23

### Fixed

- The link to the new version of the data descriptor isn't working; it still points to the first version.
- [RT#285106]: Application error when submitting with 'display secondary volume' option enabled
- Always SELECT RECORD so Paper::getMetadata() / toJson() can resolve titles and abstracts
- Log parser: extract IP from syslog-prefixed Apache log lines

## v1.0.54.2 - 2026-04-16

### Fixed

- Inability to change the review deadline (restore loading js via url).

### Added

- docs: add documentation index to README and update docs
- stats:import-logs command to parse Apache logs into STAT_TEMP. Introduces ImportApacheLogsCommand (stats:import-logs), a Symfony Console command that parses Apache access logs and inserts article visits into STAT_TEMP. Replaces the legacy UpdateStatistics.php . Run src/mysql/2025-08-24-stat-processing-log-table.sql before deploying

## v1.0.54.1 - 2026-04-14

### Changed

- Refactored English email templates, grammar only, no new features, no new tags

### Fixed

- [#962](https://github.com/CCSDForge/episciences/issues/962) Fixed double HTML encoding bug in volume metadata titles where special
  characters like `<`, `>`, and `'` were displayed as `&lt;`, `&gt;`, `&#039;`
- TypeError in enrichment:creators on non-sequential affiliation keys
- isImported detection for published papers when the the publication date has been fixed after publication
- [#985](https://github.com/CCSDForge/episciences/issues/985) Impossible to submit a final version
- Fixed bug in management of journal headers for adding and updating logo and texts

## v1.0.54 - 2026-04-09

### Added

- [#779](https://github.com/CCSDForge/episciences/issues/779) [Feature request] Display the secondary volume on the article page. External contributor [WillemScholten](https://github.com/WillemScholtenLeiden)
- Adding "Publish" => "Proposing special issues" template page [#951](https://github.com/CCSDForge/episciences/issues/951)
- New supported servers:
    - Cryptology ePrint Archive (https://eprint.iacr.org)
    - Support for any data repositories powered by Dspace (eg. [repositorium.uminho(University of Minho)](https://repositorium.uminho.pt))
- Statistics: new Symfony Console commands `stats:process` (replaces legacy `scripts/stat.php`) and `stats:update-robots-list` for UA-based bot detection using the COUNTER Robots list; real client IP is now stored in `STAT_TEMP` and anonymized at processing time.
- Documentation: added `docs/console-commands.md` listing all 19 CLI commands available via `scripts/console.php` with options and usage examples.
- OAI-PMH: added `crossref` as a new metadata format (`metadataPrefix=crossref`), exposing Crossref 5.3.1 XML for each published paper. The depositor email is automatically replaced with a generic `noreply@{domain}` address in this context.
- Comprehensive Jest test suite for ORCID authors management (`tests/js/updateOrcidAuthors.test.js`).
- Unit tests for `Episciences_Paper_Projects` entity (setOptions aliases, DateTime handling, toArray serialization, fluent setters).
- Unit tests for `Episciences_Paper_Projects_EnrichmentService` pure functions (EU/ANR response normalization, OpenAIRE relation filtering).
- Unit tests for `Episciences_Paper_Projects_ViewFormatter` (empty-array return, URL HTML-escaping, unidentified title suppression).
- Unit tests for `Episciences_Paper_Citations_ViewFormatter` (20 tests: sort, author formatting, ORCID links, XSS prevention, book-chapter/proceedings-article reordering).
- Unit tests for `Episciences_Paper_Citations` entity (8 tests: `toArray()` key, fluent setters, nullable `updatedAt`, constructor).
- Comprehensive unit tests for `Episciences_Paper_Authors_ViewFormatter` covering HTML display logic and XSS prevention.
- Unit tests for `Episciences_View_Helper_DoiAsLink`, `Episciences_View_Helper_FormatIssn`, `Episciences_View_Helper_Log`, `Episciences_View_Helper_Tag`, `Episciences_View_Helper_UserAvatar`, `Episciences_View_Helper_GetAvatar` and `Episciences_CommentsManager`.
- 89+ unit tests for `Ccsd\Auth` adapters (`CasAbstract`, `Idp`, `Orcid`, `AdapterFactory`, `Asso`), `Ccsd\User` models (`User`, `UserTokens`, `UserFtpQuota`) and `Episciences\User` entities covering pure logic without DB or network access.
- Updated `tests/README.md` with accurate Docker-based testing instructions, `make` target reference, subset-run examples, and contributor guidelines.
- [#883](https://github.com/CCSDForge/episciences/issues/883) Allow json files as attachments.
- Optional Webhook: It is now possible to report status changes to an external entry point (can be configured by journal).
- [#658](https://github.com/CCSDForge/episciences/issues/658) It is now possible to link an invitation that is not intended for you to your account.
- allow the co-author to view the publication.
- Statistics: the script has a new parameter `--all` - Process all statistics (with confirmation prompt).
- New option to allow Editors to receive 'Comments for editors' before declaring a conflict of interest (disabled by default).
- Volume Settings: add New configuration section(displayEmptyVolumes and allowEditVolumeTitleWithPublishedArticles) in journal settings.
- [#679](https://github.com/CCSDForge/episciences/issues/679) "Ask other editors for their opinion" form now includes chief editors (ROLE_CHIEF_EDITOR) in addition to regular editors (ROLE_EDITOR).
- [#691](http://github.com/CCSDForge/episciences/issues/691) Display "(optional)" label below comment and cover letter fields in submission forms to clarify these fields are not required.
- [#350](https://github.com/CCSDForge/episciences/issues/350) Author-Editor Communication Settings:
    - New option to allow authors to contact assigned editors (`authorEditorCommunication`)
    - New option to disclose editor names to authors or keep them anonymized (`discloseEditorNamesToAuthors`)
- feat(navigation): sync predefined page titles with T_PAGES table on menu save.
- New `library/Episciences/Api/` namespace with 5 injectable, independently-testable API clients: `AbstractApiClient`, `CrossrefApiClient`, `OpenAlexApiClient`, `OpenCitationsApiClient`, `OpenAireApiClient`.
- Five Symfony Console commands replacing the legacy JournalScript enrichment scripts: `enrichment:citations`, `enrichment:creators`, `enrichment:funding`, `enrichment:licences`, `enrichment:links`.
- Added MSC2020 Classification in ZBJATS export.
- `Episciences\Notify\NotifySourceConfig` — immutable value object holding per-source configuration (repoId, label, originId, originInbox, acceptedTypes); new repositories can be added without touching `InboxNotifications`
- `Episciences\Notify\NotifySourceRegistry` — registry with a `createFromConstants()` factory; resolves source config from a payload's `origin.inbox`
- `Episciences\Notify\ValidationResult` — pure value object wrapping a validation outcome (success / failure + error message)
- `Episciences\Notify\PreprintUrlParser` — pure helper extracting version and identifier from preprint landing-page URLs (HAL-style)
- `Episciences\Notify\PayloadValidator` — validates COAR Notify 1.0.1 payloads for Offer patterns (Request Review / Request Endorsement): all required fields including `object.id` (HTTP URI) and `object['ietf:item']` (id, type, mediaType)

### Changed

- [#947](https://github.com/CCSDForge/episciences/issues/947) [Feature request] wording on the platform - refused / rejected and refused/declined
- Refactored `public/js/paper/updateOrcidAuthors.js` from jQuery to modern vanilla ES6+ with a class-based architecture.
- Enhanced ORCID form validation: added duplicate detection while maintaining support for empty submissions for deletions.
- Update TinyMCE form 7.3.0 to 8.1.2.
- Increased Volume Description length to 1024 chars.
- DOI panel: requesting, saving, and cancelling a DOI no longer triggers a full page reload; success feedback message is suppressed.
- Refactored `Episciences_Paper_ProjectsManager` into `Episciences_Paper_Projects_Repository`, `Episciences_Paper_Projects_HalApiClient`, `Episciences_Paper_Projects_EnrichmentService`, and `Episciences_Paper_Projects_ViewFormatter`.
- Refactored `Episciences_Paper_CitationsManager` into `Episciences_Paper_Citations_Repository`, `Episciences_Paper_Citations_ViewFormatter`, `Episciences_Paper_Citations_EnrichmentService`, and `Episciences_Paper_Citations_Logger`.
- Redundant PHPDoc removed from all new citations classes via Rector.
- Replaced `Episciences_Cache` with `symfony/cache` 5.4 across all internal usages.
- `PapersManager::getList()`: removed `$cached` parameter; paper list is now always fetched fresh.
- `Review::getPapers()`, `CopyEditor::loadAssignedPapers()`, `Editor::loadAssignedPapers()`, `Reviewer::loadAssignedPapers()`, `Volume::getPaperListFromVolume()`: updated signatures and call sites following the removal of `$cached`.
- `Oai/Server::getIds()`: OAI resumption token cache migrated to PSR-6.
- Statistics: log import script now supports anonymized log files (.access_log_anonym.gz) as a fallback.
- Improved accessibility of the ORCID authors modal: proper `<label>` associations, `aria-modal="true"`, and corrected `aria-labelledby`.
- Modernized ORCID authors row layout using Flexbox.
- Standardized modal button styles for ORCID updates (Cancel: `btn-default`, Save: `btn-primary`).
- ORCID input fields: URLs are now automatically cleaned to keep only the 16-digit identifier.
- `administratepaper/view.phtml`: reordered panels; moved "Volumes & Rubriques" earlier; `paper_versions` moved to the bottom; removed redundant label.
- `paper/paper_datasets.phtml`: "Liens publications – données – logiciels" panel is now collapsed by default.
- `paper/paper_graphical_abstract.phtml`: graphical abstract panel is now collapsed by default when empty.
- `partials/coauthors.phtml`: "Ajouter un co-auteur" panel is now collapsed by default.
- `partials/paper_affiliation_authors.phtml`: "Ajouter une affiliation" panel is now collapsed by default.
- `volume/list.phtml`: Added "Number" and "Year" columns; improved table accessibility; Eager load volume settings to prevent N+1 queries.
- `volume/editors_list.phtml`: Removed redundant inline scripts; construction of the editors list optimized.
- Updated icons from `fas fa-address-card` to `fa-regular fa-address-card`.
- Improved visual indicators for editor availability in `editor-availability.js`.
- Refactored `scripts/zbjatZipper.php`: renamed class to `ZbjatZipper`, replaced `echo` with Monolog, extracted God method, switched to HTTPS.
- Refactored `Episciences_Paper_AuthorsManager` into `Episciences_Hal_TeiCacheManager`, `Episciences_Paper_Authors_HalTeiParser`, `Episciences_Paper_Authors_Repository`, `Episciences_Paper_Authors_EnrichmentService`, `Episciences_Paper_Authors_AffiliationHelper`, and `Episciences_Paper_Authors_ViewFormatter`.
- Refactored `Episciences_Paper_Authors_ViewFormatter` to separate data fetching from formatting logic.
- Moved `normalizeOrcid()` implementation from `AuthorsManager` to `HalTeiParser`.
- `AuthorsManager::ONE_MONTH` now references `TeiCacheManager::ONE_MONTH`.
- Added `TeiCacheManager::fetchAndGet()` to combine fetch-if-needed + read in a single call.
- The "Encapsulate reviewers" parameter is now hidden.
- [#528](https://github.com/CCSDForge/episciences/issues/528): 'upload a new version' on top; updated contact label.
- Paper metrics Refactored; 1 query instead of 2.
- The Locale is now stored in a cookie instead of the session.
- Redirect to the article to be reviewed when accepting an invitation.
- Allow volume years to be a string (AAAA or AAAA-AAAA).
- Synchronization of predefined page titles between navigation menu and T_PAGES table when saving menu configuration.
- Replaced `cottagelabs/coar-notifications` (Doctrine ORM + Guzzle) with `cottagelabs/coarnotify` (stateless pattern builder) and a custom PDO persistence layer (`Notification` DTO + `NotificationsRepository`)
- Refactored `InboxNotifications` (1390-line God Class) into focused private methods (`processFirstSubmission`, `processSubsequentSubmission`, `setupJournalTranslations`, `resolveNewVersionStatus`, `logVersionUpdate`, …) and pure, dependency-free helper classes
- `checkNotifyPayloads()` and `initSubmission()` are now source-aware: the COAR Notify source is resolved from `origin.inbox` via `NotifySourceRegistry`
- `InitSubmissionsFromHalInbox.php` is now a direct CLI entry point on `InboxNotifications`; the empty subclass has been removed

### Fixed

- [#858](https://github.com/CCSDForge/episciences/issues/858) fix: only use "et al." when 2+ authors are omitted. External contributor [WillemScholten](https://github.com/WillemScholtenLeiden)
- Limit the editor’s permissions to allow assigning only the "reviewer" role.
- [#944](https://github.com/CCSDForge/episciences/issues/944): An author informed us that they received this message signed with their name: %%SENDER_FULL_NAME%% and %%RECIPIENT_SCREEN_NAME%% filled with the same value
- [#258](https://github.com/CCSDForge/episciences-front/issues/258): Tables are not handled by default: Explicit table conversion
- Fixed RT#277365: in order to correct the printing of extra lines, two options have been added to the TinyMCE configuration to insert a <br> instead of a <p> and another option to remove extra <br>s at the end of a block
- Fixed tooltip initialization in volume and section assignment after AJAX refreshes and DataTable redraws.
- Fixed Solr search engine indexation of Authors with a middle name.
- Consider an additional review when sending reminders for an insufficient number of reviewers.
- `Projects`: `$_dateUpdated` default fixed; `getDateUpdated()` return type consistency.
- `Projects::setFunding()`: made method fluent.
- `Projects::setOptions()`: fixed `setIdproject()` alias and case-insensitive method lookup.
- `Projects::toArray()`: fixed `DateTime` serialization.
- `Repository::insert()`: replaced deprecated `VALUES()` syntax with row-alias syntax for MySQL 8.0.20+.
- `Repository`: exceptions now propagate instead of terminating script on DB errors.
- `ViewFormatter`: fixed XSS by escaping `$vfunding['url']` and other user-controlled values in HTML attributes.
- `HalApiClient::doGet()`: added `E_USER_WARNING` severity level.
- `EnrichmentService::resolveHalProjectIds()`: removed duplicate log message; sanitized cache key.
- `Citations_ViewFormatter`: removed double escaping; fixed unstable compound sort; added ORCID format validation.
- `Citations_Repository`: replaced deprecated MySQL `VALUES()` function; added check for `$docId <= 0`.
- `Citations` entity: fixed `toArray()` key name; fixed `$_updatedAt` type and default.
- ORCID normalization: `cleanLowerCaseOrcid()` fix; applied normalization in Zenodo and ARCHE hooks.
- `findAffiliationsOneAuthorByPaperId()`: fixed potential undefined variable.
- `hasAcronym()`: fixed iteration over nested `id` array.
- `HalTeiParser::getAuthorsFromHalTei()`: fixed logic to prevent enriching the wrong author.
- `ViewFormatter::buildAffiliationListHtml()`: fixed Stored XSS by escaping the affiliation acronym.
- `ViewFormatter`: fixed `html_entity_decode(htmlspecialchars())` no-op.
- `EnrichmentService::mergeExistingAffiliations()`: fixed matching key lookup with `array_search()`.
- `AffiliationHelper::isAcronymDuplicate()`: now iterates all identifiers.
- `AffiliationHelper::setOrUpdateRorAcronym()`: returns first match deterministically.
- `TeiCacheManager::buildApiUrl()`: applied `urlencode()` to prevent Solr query injection.
- `TeiCacheManager::getFromCache()`: removed dead `expiresAfter()` call.
- `Repository`: fixed `JSON_DECODE_FLAGS`.
- `CommentsManager::$_typeLabel`: added missing entry for `TYPE_CONTRIBUTOR_TO_REVIEWER`.
- `CommentsManager::updateUid()`: fixed negative UID guard.
- `FormatIssn::FormatIssn()`: fixed substring length.
- `Log::log()`: fixed uncaught exception from `$logger->log()`.
- `DoiAsLink::DoiAsLink()`: fixed label when no text provided.
- `Ccsd\Auth\Adapter\Idp::filterEmail()`: fixed regex bypass with `preg_quote()` and anchors.
- Fixed RT#277365: added TinyMCE configuration options to handle `<br>` and `<p>` correctly.
- [#886](https://github.com/CCSDForge/episciences/issues/886): reminder logic for lack of reviewers fixed.
- `convertToBytes()`: fixed handling of pure numeric strings and added validation.
- `isHal()`, `isHalUrl()`, `isArxiv()`: fixed regex anchors.
- Added comprehensive test coverage for `Episciences_Tools`.
- [#236](https://github.com/CCSDForge/episciences-front/issues/236): HTML entities (&) displayed in the title.
- [#695](https://github.com/CCSDForge/episciences/issues/695) Fixed CC/BCC fields not clickable in paper status change forms.
- [#830](https://github.com/CCSDForge/episciences/issues/830) Paper number messed up for secondary volume; altered secondary volume rendering.
- [#776](https://github.com/CCSDForge/episciences/issues/776) Action Required: Fix Renovate Configuration.
- [#657](https://github.com/CCSDForge/episciences/issues/657) Conditionally remove the `<hr>` separator in metadata views.
- [#786](https://github.com/CCSDForge/episciences/issues/786) English translation of 'Télécharger le fichier'.
- [#646](https://github.com/CCSDForge/episciences/issues/646) Redirect to article page after submission.
- [#780](https://github.com/CCSDForge/episciences/issues/780) Option to lock volume name when an article is published.
- [#147](https://github.com/CCSDForge/episciences/issues/147) Add new pages Acknowledgements in menu 'About'.
- Fixed Paper Metrics based on wrong DocId.
- Fixed Pre-defined pages not deleted from the database.
- [#77](https://github.com/CCSDForge/episciences-front/issues/77) Fix orphan assignments when deleting sections or volumes.
- `CrossrefTools`: fixed fatal error on constant name; fixed raw `CacheItem` return.
- `OpenalexTools`: fixed `getPages()` return value and trailing separator in `getAuthors()`.
- `OpencitationsTools`: fixed caching of empty responses; fixed DOI extraction and updated API format support.
- `getLinkData`: switched to HTTPS; added null guards for `$valuesResult`.
- `getLicenceDataEnrichment`: fixed ineffective cache.
- `OpenAireResearchGraphTools`: enabled strict mode for `array_search()`.
- `Projects/EnrichmentService`: fixed log path and added `(int)` cast for source ID.
- `Citations/EnrichmentService`: added null guards for OpenAlex API fields.
- [#875](https://github.com/CCSDForge/episciences/issues/875): fixed HTML/Emoji translation issue.

### Deprecated

- `Episciences_Cache` and its parent `Ccsd_Cache` are now marked `@deprecated`; use `Symfony\Component\Cache\Adapter\FilesystemAdapter` instead.
- `ProjectsManager` kept as a thin backward-compatible facade.
- `CitationsManager` kept as backward-compatible facade with `@deprecated` proxies.
- `AuthorsManager` kept as orchestrator with backward-compatible `@deprecated` proxies.
- `Episciences_Paper_Visits::count` is deprecated.

### Removed

- Redundant "Statut actuel :" label prefix from the article status panel.
- Stray `<br>` and inlined `versionCache` script tag in `partials/paper_affiliation_authors.phtml`.
- Removed implicit `unserialize()` on filesystem-cached paper data in `PapersManager::getList()`.

### Security

- Removed implicit `unserialize()` on filesystem-cached paper data in `PapersManager::getList()`, eliminating a potential PHP object injection vector.
- OAI resumption token cache keys are now MD5-hashed before use, preventing cache-key injection.
- Escaped output in `volume/editors_list.phtml` to prevent potential XSS.
- Fixed XSS vulnerability in `Projects/ViewFormatter`: funding URL was interpolated unescaped into `href` attribute and link text.
- Fixed XSS in `Citations_ViewFormatter`: `href=` attributes for DOI and OA links were unquoted.
- Fixed XSS vulnerability in `ViewFormatter::buildAuthorHtml()` and `buildAffiliationListHtml()` regarding user-controlled values in HTML attributes.
- Fixed potential Solr query injection in `TeiCacheManager::buildApiUrl()`.
- `GetAvatar::asPaperStatusSvg()`: fixed two path traversal vectors ($lang sanitization and $paperStatus casting).
- `DoiAsLink::DoiAsLink()`: added `rel="noopener noreferrer"` to prevent tab-napping.
- `Ccsd\Auth\Adapter\Idp::filterEmail()`: fixed regex bypass that allowed authentication from unauthorized email domains.

### Performances

- `volume/list.phtml`: Eager load volume settings to prevent N+1 queries.
- `volume/editors_list.phtml`: construction of the editors list optimized.
- `Episciences_Paper_Citations_Logger`: Singleton Monolog logger (avoids Logger recreation on every call).
- Paper metrics Refactored; 1 query instead of 2.
