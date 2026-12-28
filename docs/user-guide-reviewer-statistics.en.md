# Reviewer statistics - User guide

*[English](user-guide-reviewer-statistics.en.md) · [Français](user-guide-reviewer-statistics.fr.md)*

This guide explains where to find the statistics of the reviewers of a journal, what each figure means and who can
see what.

## In short

| Key points | |
|---|---|
| What are they for? | Spotting the reviewers who are available, already often invited or late, before inviting or reminding them. |
| Where are they? | Dashboard, **Reviewer statistics** button (address `/reviewersstats`). |
| Over which period? | 12 months by default, 24 months at most. |
| Who can open them? | The editorial team. Depending on their role and on the journal settings, they see all the reviewers or only those of their papers. |
| What about the reviewers? | They see their own figures in **My statistics** (address `/myreviewstats`), never those of others. |

## Browse the list

The **Reviewer statistics** button is in the **Journal management** panel of the dashboard or, for those who only manage
their own papers, in the **Assigned articles** panel.

The list shows one row per reviewer. Someone invited several times, without an account and then with one, appears only once if
the e-mail address is the same.

### Filter and sort

| Filter | Effect |
|---|---|
| Search | By last name, first name or e-mail. Picking a suggestion opens the page of the reviewer; submitting the text filters the list. |
| Period | From 3 to 24 months. The date the invitation was sent is the one that counts. |
| Only papers I am responsible for | Limits the list to the reviewers of the papers assigned to you. This filter is not shown when your view is already limited to these papers. |
| Unanswered invitations, Ongoing Reviews, Overdue | Only shows the matching reviewers. If you tick several boxes, a reviewer must meet all the conditions. |

Click a column header to sort the list, and click again to reverse the order. Sorting by **Reminders sent** can take a
little longer than the other columns.

### What does each column mean?

All the figures cover the selected period and the papers you can see.

| Column | Meaning |
|---|---|
| Unanswered invitations | Invitations without an answer, for papers still under review. An expired invitation is counted until the person is invited again or removed. |
| Ongoing Reviews | Accepted reviews, to start or to finish, for papers still under review. |
| Completed reviews | Submitted review reports. |
| Overdue | Ongoing reviews whose deadline has passed. The day of the deadline is not late. |
| Max delay (days) | The longest of these delays. |
| Reminders sent | Automatic reminder e-mails this person received. Messages written by hand are not counted. |
| Last invitation | Date the last invitation was sent. |
| Last report submitted | Date of the last submitted report. |
| Response rate | Share of the invitations that were answered, whether accepted or declined. |
| Acceptance rate | Share of the answers that accept the review. |
| Average review time | Average time between the acceptance of the invitation and the submission of the report. |

A dash means that there is nothing to compute, such as a response rate without any invitation. Once a paper is no
longer under review (accepted, refused, published, new version requested, etc.), its unanswered invitations and
unfinished reviews are no longer counted.

## Open the page of a reviewer

Click a name to see the account of the person and all their invitations over the period, grouped by paper, then by
version.

For each invitation, the page gives the date it was sent, the status, the deadline and the date of the report.

| Status | Meaning |
|---|---|
| unanswered review invitation | No answer yet. |
| declined invitation | The person declined. |
| cancelled invitation | The journal removed this reviewer: nothing more is expected from them. |
| obsolete review invitation | Not answered, but the paper is no longer under review. |
| replaced invitation | Another invitation was sent later for the same version. |
| pending review | Accepted, not started yet. |
| ongoing review | Started, not submitted yet. |
| completed review | Report submitted. |
| obsolete review | Not finished, but the paper is no longer under review. |

The replaced attempts are hidden: tick **Show the replaced attempts** to see them.

"Deleted account" is shown when the account of the person no longer exists or is disabled. Their figures stay in the
list, but they have no page.

## Who can see what?

| Your role in the journal | Visible reviewers |
|---|---|
| Chief editor, editorial secretary, administrator | Those of all the papers |
| Editor, journal without encapsulation | Those of all the papers |
| Editor, journal with the **Encapsulate editors** setting | Those of the papers assigned to them |
| Guest editor only | Those of the papers assigned to them |

- Someone who is both an editor and a guest editor follows the rule of the editors.
- "Assigned" means at the time of viewing: someone who is no longer assigned to a paper no longer sees its reviewers,
  even if they invited them. The assignment is checked version by version.
- The setting is in the [journal settings](user-guide-journal-settings.en.md#editors).

Whatever your role, you never see the reviewers of a paper you are an author or co-author of.

If the journal has enabled the declaration of conflicts of interest, the members of the editorial team only see the
reviewers of the papers for which they declared having **no** conflict. A paper you have not answered for is therefore
hidden. The administrators without an editorial role see all the papers, except those with a recorded conflict.

## What the reviewers see

The **My reviews** panel of the dashboard leads to two pages:

- **My reviews** (address `/paper/ratings`): their invitations and reviews, with the **All**, **To do** and
  **Completed** tabs;
- **My statistics** (address `/myreviewstats`): their own figures in the journal, over their whole history and over the
  last 24 months, which is the period visible to the journal. The page explains how each figure is computed and tells
  who can see them.

## Frequently asked questions

### Why can't I go back further than 24 months?

This limit protects the personal data of the reviewers. It applies to the whole editorial team and cannot be changed.
Only the reviewer sees their whole history.

### Why doesn't a colleague see the same figures as me?

First check the period and the filters. The figures then depend on the papers each person can see: role, encapsulation
of the editors, papers they are an author of, declared conflicts of interest.

### Why is a reviewer missing from the list?

They were not invited during the selected period, a filter excludes them, or they only review papers you cannot see.
In these cases, an old link to their page shows "Reviewer not found".
