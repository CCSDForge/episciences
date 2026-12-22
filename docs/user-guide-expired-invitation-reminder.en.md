# "Expired reviewer invitation" reminder

Issue: [#480](https://github.com/CCSDForge/episciences/issues/480)

When a reviewer does not answer an invitation, the invitation expires: its link no longer works, and the paper
may be left without a reviewer without anyone noticing. This automatic reminder tells the editorial team that
an invitation has expired, so that they invite the reviewer again or someone else.

It complements the "Unanswered reviewer invitation" reminder, which is sent **to the reviewer** before their
invitation expires. The "Expired reviewer invitation" reminder is sent **after** the expiration, and **never to
the reviewer**, whose invitation link is no longer valid.

## Enabling the reminder

Menu *Mails > Automatic reminders*, add a reminder:

| Field      | Value                                                                                        |
|------------|----------------------------------------------------------------------------------------------|
| Type       | "Expired reviewer invitation"                                                                |
| Recipient  | editor (editors assigned to the paper), chief editor or editorial secretary                  |
| Delay      | number of days after the expiration date of the invitation (at least 1 day, at most 90)      |
| Repetition | optional: daily, weekly, every two weeks or monthly (every 31 days); "never" = a single reminder |

A reminder targets a single role. To notify both the assigned editors and the chief editors, for example,
create two reminders, one per role.

The delay is at least 1 day: on its expiration date, an invitation has not expired yet.
It must not exceed 90 days: the reminder stops 90 days after the expiration, that day included (see below); a
longer delay would never trigger a reminder.

In the reminders list, the label says so:

- with a repetition: "(5 days | repetition: weekly, at most 90 days after the expiration)";
- with a delay of more than 90 days: "(91 days | repetition: never | no reminder sent: delay of more than 90 days)".

## When the reminder is sent

An invitation is concerned when it has expired **without an answer**: the reviewer has neither accepted nor
declined it, and the editorial team has not cancelled it. The paper must be **submitted**, **waiting for
reviewing**, **being reviewed** or **reviewed** (see [Paper already reviewed](#paper-already-reviewed)).

- **First reminder**: *delay* days after the expiration date.
- **Next reminders** (when a repetition is set): every *n* days after the first one, until the editorial team
  acts on the expired invitation, and **at most 90 days after the expiration date**.

Example: invitation expired on 10 March, delay 2 days, weekly repetition: reminders on 12 March, 19 March,
26 March… until a stop condition is met. The 90-day limit falls on 8 June: the last possible reminder is sent
on 4 June.

The paper status and the 90-day limit are checked on the day of each sending.

An invitation that expired more than 90 days ago is never reminded: a journal that turns the reminder on does
not receive mails for its old expired invitations.

## When the reminder stops

The reminder stops as soon as the editorial team acts on the expired invitation, with one of the actions of the
reviewer's ⋮ menu, on the paper management page:

| Action                                            | Effect                                 |
|---------------------------------------------------|----------------------------------------|
| "Re-invite this reviewer"                         | the reviewer receives a new invitation |
| "Remove this reviewer"                            | the expired invitation is cancelled    |
| "Accept the invitation on behalf of the reviewer" | the expired invitation is accepted     |

Inviting **another** reviewer does not stop the reminder, whether before or after the expiration: they may be an
additional reviewer as well as a replacement, and only the editorial team knows it. If they replace the reviewer
whose invitation expired, remove the latter.

When the reviewer has been re-invited, their old expired invitation stays displayed on the paper page, but its
menu no longer offers "Re-invite this reviewer", "Accept the invitation on behalf of the reviewer" nor "Remove
this reviewer": these actions are on the new invitation. Removing the reviewer from the old invitation would
cancel the new invitation or the review; this removal is refused.

The reminder also stops:

- **90 days after the expiration date**, even if the editorial team has not acted;
- when the paper is no longer submitted, waiting for reviewing, being reviewed or reviewed: for example
  published, refused, abandoned, obsolete, deleted, accepted (or in an acceptance status), waiting for (minor or
  major) revisions, or waiting for the editor's decision after an answer of the author without modifications.

### Paper already reviewed

When the paper has the "reviewed" status (it has enough reports), the editorial team receives **only the
first reminder**, to know which invitation has expired, but not the repetitions: there is no need to invite
someone else any more.

A paper is "reviewed" when the number of completed reports reaches the minimum number of reviewers set in the
journal settings or, when that number is not set, when all the expected reports are completed.

## Who receives the reminder

Depending on the recipient chosen for the reminder:

- **Editor**: the editors assigned to the paper.
- **Chief editor** or **editorial secretary**: all the chief editors (or secretaries) of the journal,
  **except**:
  - the author and the co-authors of the paper;
  - when conflicts of interest are enabled for the journal, the people who have not declared "no conflict"
    for the paper.

The assigned editors are not filtered: the editorial team assigned them to the paper.

The reviewer whose invitation expired is **not** left out: when they also hold a role targeted by the reminder,
they receive it in that role (see [Does a chief editor invited as a reviewer…](#does-a-chief-editor-invited-as-a-reviewer-receive-the-reminder-about-their-own-expired-invitation)).

A person holding several roles (e.g. assigned editor and chief editor) receives the reminder **only once** per
expired invitation on a given day, even when several reminders (one per role) are set. They receive it in the
first of their roles, in this order: assigned editor, chief editor, secretary. However, when the journal has
created two reminders of this type for the same role, both are sent.

### Temporary reviewer

A reviewer invited without an account (temporary reviewer) is handled like the others: the editorial team
receives the reminder when their invitation expires.

When the record of this temporary reviewer has been deleted from the database (theoretical case: the
application never deletes it), the reminder is still sent to the intended recipients, with "Unknown reviewer"
and "unknown address" instead of their name and address: the editorial team still has to invite someone else.

## Mail content

The mail gives:

- the name and e-mail address of the invited reviewer;
- the invitation date and the expiration date;
- the number and title of the paper, and the journal name;
- a link to the paper management page, to invite a new reviewer if needed.

It does not contain the invitation link of the reviewer, which is no longer valid.

## Customizing the mail

The template is shared by the three roles: "Expired reviewer invitation (editorial team copy)"
(`reminder_expired_reviewer_invitation_editor_version`), in the *Mails > Templates* menu, "Automatic reminders"
group. The text of each reminder can also be changed from the reminder form.

Main tags available: `%%REVIEWER_FULLNAME%%`, `%%REVIEWER_EMAIL%%`, `%%INVITATION_DATE%%`,
`%%EXPIRATION_DATE%%`, `%%ARTICLE_ID%%`, `%%ARTICLE_TITLE%%`, `%%PAPER_URL%%`, `%%RECIPIENT_SCREEN_NAME%%`,
`%%RECIPIENT_EMAIL%%`.

## Frequently asked questions

### When do the reminders for an expired invitation stop?

As soon as one of these cases occurs:

- **The editorial team acts on the expired invitation** (reviewer's ⋮ menu): it **re-invites** the reviewer,
  **removes** them (their invitation is cancelled) or **accepts the invitation on their behalf**. Inviting
  another reviewer does not stop the reminders: if they replace the one whose invitation expired, remove the
  latter.
- **A review is entered on behalf of the reviewer** whose invitation expired.
- **90 days have passed since the expiration date.**
- **The paper is no longer submitted, waiting for reviewing, being reviewed or reviewed**: for example waiting
  for (minor or major) revision, waiting for the author's answers, temporary version, accepted and the next
  statuses (copy editing, ready to publish…), refused, published, abandoned, deleted, replaced by a new version.
- **The paper is reviewed**: see [Do the reminders go on when the paper is already reviewed?](#do-the-reminders-go-on-when-the-paper-is-already-reviewed).

### How many reminders are sent?

- The first one is sent the configured number of days after the expiration date, at least one day: on the
  expiration day itself, the invitation is not considered expired yet.
- The next ones are sent at the repetition frequency when one is set (daily, weekly, every two weeks or
  monthly, that is every 31 days and not the same day of each month), until a stop case occurs, and at most
  90 days after the expiration date.
- Without repetition, a single reminder is sent.
- With a delay of more than 90 days, no reminder is sent; the reminders list says so.

Example: invitation expired on 10 March, delay 2 days, weekly repetition: reminders on 12 March, 19 March,
26 March… and on 4 June at the latest (the 90-day limit falls on 8 June).

### Do the reminders go on when the paper is already reviewed?

No. A reviewed paper already has enough reports. Only the first reminder is sent, to report that the
invitation has expired; no other one follows. When the paper becomes "reviewed" after the first reminder, the
repetitions stop. This is why the mail says "**If needed**, please log into… to
invite a new reviewer".

### Who receives the reminder?

The editors assigned to the paper, the chief editors or the editorial secretaries, depending on the recipient
chosen in each reminder. These three roles do not receive it automatically: to notify all three, the journal
creates three reminders of this type, one per role. The three roles share the same mail template.

- The reviewer never receives it as a reviewer, their invitation link being no longer valid. When they also
  hold a role targeted by a reminder (assigned editor, chief editor or secretary), they receive it in that role.
- For chief editors and secretaries, the author and co-authors and, when conflicts of interest are enabled,
  the people who have not declared "no conflict" for the paper are left out.
- The assigned editors are not filtered: the editorial team assigned them to the paper.
- A person holding several of these roles receives a single mail per expired invitation on a given day, in the
  first of their roles (assigned editor, then chief editor, then secretary). When the journal has created two
  reminders of this type for the same role, both are sent.
- When the reviewer no longer exists (temporary reviewer whose record was deleted from the database,
  theoretical case), the reminder is still sent to the intended recipients, with "Unknown reviewer" and
  "unknown address".

### Does a chief editor invited as a reviewer receive the reminder about their own expired invitation?

**Yes**, in each of their editorial roles concerned by the reminder: editor assigned to the paper, chief editor
or secretary. Like anyone holding several roles, they receive a single mail per expired invitation.

Their invitation has expired: nothing is asked of them as a reviewer anymore. As a member of the editorial
team, they are one of the people who decide what comes next (re-invite them, remove them or invite someone
else).

Example with Paul, chief editor:

| Expired invitation | Does Paul receive the reminder? |
|--------------------|---------------------------------|
| Marie's (reviewer) | yes, as chief editor            |
| Paul's own         | yes, as chief editor            |

The other reminders about a reviewer ("unanswered invitation", "reviewing deadline passed") still leave the
reviewer concerned out of the chief editor and secretary copy: they are still asked to act as a reviewer.

### Is the reminder related to the invitation link (token)?

No. The reminder is not sent to the reviewer and does not contain their invitation link: this link is no longer
valid (the reviewer who opens it sees "This invitation has expired."). The mail contains the link to the paper
management page, where the editorial team can re-invite the reviewer, remove them or accept the invitation on
their behalf. A re-invitation sends the reviewer a new invitation, with a new link.

### Does a journal that turns the reminder on receive mails for all its old expired invitations?

No. An invitation is only reminded during **90 days after its expiration date**, the 90th day included. For
example, with a delay of 30 days, an invitation is reminded 30 days after the expiration; with a delay of 90
days, 90 days after; never 91 days or one year after. An invitation that expired in 2021 is not reminded.

### Which papers are concerned?

Only the papers that may still need reviewers:

| Paper status                                        | Reminders                        |
|-----------------------------------------------------|----------------------------------|
| Submitted, waiting for reviewing, being reviewed    | first reminder and repetitions   |
| Reviewed                                            | first reminder only              |
| Any other status                                    | none                             |


