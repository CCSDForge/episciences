# Authentication, User Tokens & Security Architecture

This document describes the security architecture in Episciences: authentication mechanisms, account link tokens, reviewer invitation HMAC secrets, impersonation (switch-user) audit trails, centralized security logging, and anti-abuse defenses.

---

## 1. Authentication & Dual-Database Design

Episciences operates on a dual-database model separating identity authentication from application-level user profiles:

```mermaid
flowchart TD
    User["Episciences User Session"]

    subgraph CasAuth["Central Authentication DB (cas_users)"]
        CasUsers[("T_UTILISATEURS (Credentials & Argon2id Hashes)")]
        CasSession["CAS Single Sign-On Authentication"]
    end

    subgraph AppDB["Application DB (episciences)"]
        AppUser[("USERS (Profile & Affiliations)")]
        AppRoles[("USERS_ROLES (Journal-scoped roles)")]
        Tokens[("user_token (SHA-256 Link Tokens)")]
        SuLog[("user_su_log (Impersonation Audit)")]
    end

    User -->|"Authentication"| CasSession
    CasSession --> CasUsers

    User -->|"Journal Permissions"| AppRoles
    User -->|"Profile & ROR Data"| AppUser
    User -->|"Password Reset / Setup"| Tokens
    User -->|"Switch User (su/unsu)"| SuLog
```

- **`cas_users` DB:** Manages shared credentials across CCSD platforms (Episciences, HAL, Sciencesconf).
- **`episciences` DB:** Stores local user metadata (`USERS`), journal-specific role assignments (`USERS_ROLES`), and security tokens.

---

## 2. Account Link Tokens (`user_token` Table)

Account activation, password reset, reviewer account setup and e-mail address change links are managed by `Episciences\User\Token\AccountTokenRepository`.

### Token Storage & Integrity
- Tokens are **never stored in plaintext**. Only their **SHA-256 hash** is saved in the `user_token` table (`TOKEN_HASH`).
- Tokens are **strictly single-use** and expire based on configurable Time-To-Live (TTL) values.
- If a user changes their password or email, all existing pending tokens for that account are revoked immediately.

### Purpose-Scoped Tokens (`TokenPurpose`)

| Purpose | Enum Value | Default TTL | Config Key (`config/pwd.json`) | Usage |
|---------|------------|-------------|--------------------------------|-------|
| **Password Reset** | `PASSWORD_RESET` | 3600s (1 hour) | `USER_TOKEN.PASSWORD_RESET_TTL` | Sent on lost password request |
| **Account Activation** | `ACCOUNT_ACTIVATION` | 604800s (7 days) | `USER_TOKEN.ACCOUNT_ACTIVATION_TTL` | Self-registered user account activation |
| **Account Setup** | `ACCOUNT_SETUP` | 1209600s (14 days) | `USER_TOKEN.ACCOUNT_SETUP_TTL` | Sent when an editor creates an account on behalf of a reviewer |
| **E-mail Change** | `EMAIL_CHANGE` | 86400s (24 hours) | `USER_TOKEN.EMAIL_CHANGE_TTL` | Sent to the new address requested by the account owner; the token keeps the new address |
| **E-mail Change Cancellation** | `EMAIL_CHANGE_CANCEL` | same as `EMAIL_CHANGE` | `USER_TOKEN.EMAIL_CHANGE_TTL` | Sent to the current address with the change request notice |

A token generated for `ACCOUNT_ACTIVATION` cannot be used to reset a password or set up an account.

### E-mail Address Change (`EmailChangeService`)
- The account owner's new address applies only once the link sent to it is opened and its button submitted (`/user/confirmemailchange`). Opening a link alone changes nothing, so mail scanners cannot apply or cancel a change.
- The current address receives a notice with a cancellation link (`/user/cancelemailchange`). Both links are issued together: a change link is not kept when its cancellation link cannot be issued.
- Confirmation and cancellation exclude each other: before applying the new address, a confirmation claims (deletes) the cancellation token. Whichever request deletes it first wins, so a cancellation never reports success for a change that is applied. When the new address cannot be applied (address taken, save error), both links are put back.
- Cancellation links and request IP addresses are redacted from the mail log (`Episciences_Mail::LOG_REDACTED_TAGS`).
- A root changing another account's address applies it immediately and notifies both addresses.

**Known limitation:** only the session that confirms the change is refreshed (when it belongs to the account owner). Another session of the owner, e.g. on the device where the change was requested, keeps the former address (`Episciences_Auth::getEmail()`: sender tags, prefilled values) until the next login; the account itself has the new address.

### CLI Maintenance Commands
- [`user:purge-expired-tokens`](./console-commands.md#userpurge-expired-tokens): Daily cron command to delete expired token rows and keep the table compact.
- [`user:import-legacy-tokens`](./console-commands.md#userimport-legacy-tokens): One-off migration tool to import valid legacy tokens from the historical CAS token table.

---

## 3. Reviewer Invitation Tokens (HMAC Protection)

To enable peer reviewers to access invitation forms without requiring immediate authentication, links carry an authenticated cryptographic token (`Episciences\Reviewer\InvitationToken`).

### Cryptographic Design
1. When an invitation is created, a 32-byte cryptographic random secret is saved in `USER_INVITATION.TOKEN`.
2. The URL token parameter is computed as:
   $$\text{Link Token} = \text{HMAC-SHA256}(\text{invitation\_id} + \text{row\_secret}, \text{REVIEWER\_INVITATION.HMAC\_SECRET})$$
3. **Fail-Closed Security:** Forging an invitation URL requires both direct database access (row secret) and access to server credentials in `config/pwd.json`. If `REVIEWER_INVITATION.HMAC_SECRET` is unset, token generation throws a configuration exception.

### Uploaded File Tokens
The attachment upload endpoint returns, with each stored file, a token (`Episciences\Files\UploadedFileToken`): an HMAC-SHA256 of the user, the storage directory, the file name and an expiry date, keyed with `UPLOADED_FILE.HMAC_SECRET` in `config/pwd.json`. Removing a file, or attaching it to an answer, requires that token: users only handle the files they uploaded themselves. Nothing is stored in the session. If the secret is unset or shorter than 64 characters, uploads are refused (fail closed).

---

## 4. Impersonation (Switch User) & Audit Trail

Administrators and Chief Editors can impersonate users for troubleshooting or support.

### Impersonation Safeguards (`AccountMutationPolicy`)
While impersonating another user:
- Changing the account's password, email address, or deleting the profile is **strictly forbidden**.
- Restoring the administrator's own session is performed directly via `/user/unsu` (without requiring a full logout/login cycle).

### Local Audit Log (`user_su_log` Table)
Every impersonation lifecycle event is recorded locally via `Episciences\User\SuLogger`:
- **Recorded Fields:** Initiator (`from_uid`), target (`to_uid`), action (`GRANTED`, `DENIED`, `UNSU`), `rvid`, IP address, user agent, and a SHA-256 hash of the session ID.
- **Privacy & GDPR Compliance:** IP addresses older than 365 days are anonymized via [`user:anonymize-su-logs`](./console-commands.md#useranonymize-su-logs) using `/16` (IPv4) or `/48` (IPv6) subnet masks.

---

## 5. Centralized Access & Security Log (`AccessLog`)

Denials and security events across all journals are recorded in a unified daily JSON log:

```
logs/security-YYYY-MM-DD.log
```

Logs are retained for **180 days**.

### Monitored Event Types

| Event Code | Constant | Meaning |
|------------|----------|---------|
| `auth_required` | `AccessLog::AUTH_REQUIRED` | Guest reached protected page; redirected to login |
| `acl_denied` | `AccessLog::ACL_DENIED` | Logged-in user lacks necessary role |
| `acl_missing` | `AccessLog::ACL_MISSING` | Valid controller action missing from `acl.ini` (configuration bug) |
| `csrf_failed` | `AccessLog::CSRF_FAILED` | Form submission failed CSRF token verification |
| `login_failed` | `AccessLog::LOGIN_FAILED` | Bad credentials or failed authentication attempt |
| `token_invalid` | `AccessLog::TOKEN_INVALID` | Expired, forged, or mismatched security token |
| `unsafe_path` | `AccessLog::UNSAFE_PATH` | Path traversal attempt (`../`, control characters) |
| `unknown_resource` | `AccessLog::UNKNOWN_RESOURCE` | XHR request targeting non-existent resource |
| `http_forbidden` | `AccessLog::HTTP_FORBIDDEN` | 401/403 response not logged by a more specific event |
| `access_redirected` | `AccessLog::ACCESS_REDIRECTED` | Access refused by redirecting the user elsewhere |
| `not_found_masked` | `AccessLog::NOT_FOUND_MASKED` | Access refused by answering "not found", to hide that the resource exists (e.g. reviewer invitation of another journal, statistics of a reviewer the user may not see) |

### Checking the Log Locally

`scripts/check-security-log.sh` sends real HTTP requests to the local Docker environment and checks the events written to `logs/security-*.log` (requires `curl`, `jq` and the running Docker stack):

```bash
bash scripts/check-security-log.sh
# journal prefixed URLs of the *-epi-manager branches
BASE_URL=https://manager-dev.episciences.org/dev bash scripts/check-security-log.sh
```

Each scenario uses its own User-Agent, so only the events of the run are read:

| Scenario | Expected event |
|----------|----------------|
| Guest on a protected page | `auth_required` (INFO) |
| Unknown URL | nothing |
| Existing action removed from `acl.ini` (restored on exit) | `acl_missing` (ERROR) |
| Reviewer invitation of another journal | `not_found_masked` (NOTICE) |
| Wrong password | `login_failed` (NOTICE), the password never written |
| Member on an editorial page | `acl_denied` (WARNING) |
| AJAX POST without request token | `csrf_failed` (WARNING) and a 403 response |

- The journal is read from `BASE_URL`: its first path segment when there is one, otherwise the first label of the host name; `JOURNAL_CODE` overrides it. A journal served under a prefix needs `REVIEW.is_new_front_switched = 'yes'`.
- The logged-in scenarios need the MySQL authentication adapter (`"AUTH_ADAPTER_NAME": "MYSQL"` in `config/pwd.json`) and a member-only account of the journal created by `make init-dev-users`; they are skipped under CAS. `MEMBER_USERNAME` and `MEMBER_PASSWORD` select another account.
- The script exits with a non-zero status when a scenario fails.

### Parameter Redaction (`ParamRedactor`)
Sensitive query parameters (passwords, auth tokens, session cookies, API secrets) are stripped or masked before being written to disk.

The security log also masks the `email` route and query parameters (`AccessLog::PERSONAL_PARAMS`): a page address may hold the e-mail of a person, which is of no use to analyse a denial. The rest of the event (user, page, reason, other parameters) is kept.

---

## 6. CSRF & Anti-Abuse Defenses

- **CSRF Tokens:** All state-changing POST requests (`user/*`, `paper/*`, `review/*`) validate a session-scoped token via `Episciences\Csrf\Helper`.
- **ALTCHA Proof-of-Work:** Account creation and login endpoints integrate ALTCHA challenges (`user/altcha-challenge`) to mitigate automated brute-force attacks without user-tracking cookies.

---

## 7. Names, Logins & Output Escaping

### Typed Names and Logins

| Rule | Class | Where it applies |
| :--- | :--- | :--- |
| First, middle and last names are plain text: no `<` or `>`, no control character, no HTML character reference, with or without its final semicolon. A lone `&` is allowed (`Smith & Sons`). | `Episciences\User\Validate\PersonName` | Account creation and edition forms, invitation of a new reviewer, account created when an invitation is accepted on behalf of a reviewer |
| First, middle, last and displayed names, title and login have no character beyond U+FFFF (e.g. an emoji): the account tables are in `utf8mb3`. To remove once they are in `utf8mb4`. | `Episciences\User\Validate\SupportedCharacters` | Account creation and edition forms, account created when an invitation is accepted on behalf of a reviewer (first and last names) |
| A login has 3 to 100 letters, digits, spaces and `_ - . @ +` | `Episciences\User\Validate\Username` | Account creation, account created on behalf of a reviewer |

- **Existing accounts are not checked.** Some were created before these rules or by other applications, and they must keep working: validate a name where it is typed, never in the setters of the user models.
- **Invitation of a new reviewer:** `public/js/administratepaper/invitereviewer-modal.js` applies the same rule before the e-mail is written, so that nothing is lost; the server decides. A change of `PersonName` must be made in both files.
- **Acceptance on behalf of a reviewer:** when the names of the temporary account are refused, no account is created (`InvalidPersonNameException`). The editor is told that the reviewer can accept the invitation with the link received by e-mail, and type their names themselves.
- **Account created from an invitation:** the text fields are stored as the form filtered them (trimmed, tags of the biography removed), not as they were posted.

### Displaying Names and Titles

As stored values may contain markup, views always escape them with `$this->escape()`.

Tooltips (`data-toggle="tooltip"`) display their `title` attribute as HTML (`activateTooltips()` in `public/js/functions.js`). A stored value is therefore escaped **twice**: once for the tooltip, once for the attribute.

```php
title="<?= $this->escape($this->escape($title)) ?>"
```

`tests/unit/modules/journal/views/AdminViewsOutputEscapingTest.php` renders the views with markup in these values: add a case there for each new view that displays them.

### Names of Volumes and Sections

The names are stored in the JSON columns `VOLUME.titles` and `SECTION.titles`, one per language, as they were typed: `{"en": "Special issue", "fr": "Numéro spécial"}`. `getNameKey()` returns the name in the current language. The management pages (page of a paper, lists of papers, of volumes and of sections) show it as typed:

```php
<?= $this->escape($volume->getNameKey()) ?>
```

- **No Markdown:** do not call `Episciences_Tools::convertMarkdownToHtml()` on a name in these pages. It changes the text (`A\_B` becomes `A_B`), so the page would no longer show the stored name.
- **No `translate()`:** the name is already in the right language. A section named "Rubrique" would be displayed as "Section" in English, because this word is also a key of the translation catalogue.
- **Form lists:** `Zend_Form_Element_Multiselect` and `Zend_Form_Element_Select` escape their options, but also translate them. Give them the raw name, set `disableTranslator` before `multiOptions`, and translate the label yourself (see the section field of `Episciences_View_Helper_PaperFilter`).
- **Tooltips:** escape the name twice, as explained above.

The volumes page of the PHP site (`partials/volume.phtml`) still interprets Markdown in the names.

`tests/unit/modules/journal/views/VolumeSectionNamesEscapingTest.php` renders these views with markup, entities, quotes and accents in the names: add a case there for each new management view that displays them.

---

## 8. Escaping in Mails

`Episciences_Mail_Sender::send()` decodes the HTML body once more than it is written. Values are therefore escaped in one place, for the context they are used in; callers always give **raw** values to `addTag()`.

| Context | Escaping | Applied by |
| :--- | :--- | :--- |
| HTML body, text tags | `HtmlBody::escapeTextTagsForDecodedHtmlBody()` (twice, one level is decoded by `send()`) | `Episciences_Mail::replaceTags()`, automatic |
| Subject | None: plain text, raw values | `Episciences_Mail::setSubject()`, automatic |
| Text prefilled in the mail editor of a window | `HtmlBody::escapeTextTagsForEditor()` (once); in JavaScript, `htmlEntities()` | The code that prefills the window |
| HTML posted by the mail editor | `HtmlBody::fromEditor()`, given to `setRawBody()` | The controller that sends the mail |
| Mail history (`administratemail/view`) | Stored body decoded once, like the sent mail, then filtered by `Episciences_HTMLPurifier` | `Episciences_Mail::toArray(true)` and the view |

### Text Tags (`Episciences_Mail_Tags::TEXT_TAGS`)
List of the tags that hold plain text typed by a user or imported from a repository: names, usernames, e-mail addresses, article title, authors, volume editors, free texts of the refusal form of an invitation. Line breaks are kept.

When adding a mail tag:

- **Plain text:** add it to `TEXT_TAGS` and pass its raw value. Do not escape it in the caller: it would be escaped again. `MailTextTagsTest` covers every tag of the list.
- **Intended HTML** (e.g. `%%PAPER_RATINGS%%`): keep it out of `TEXT_TAGS`, its markup would be shown as text. The code that builds the value must escape the user data it contains.

### Tag Menu of the Mail Editor (`inserttag` TinyMCE plugin)
Values are inserted as text. Only a tag declared with `html: true`, whose HTML is rendered by the server, is inserted as markup. Load the plugin with `ES_TAGS_PLUGIN_URL` (`public/js/tinymce/tinymce_patch.js`), which carries the application version, so that browsers do not keep an old copy.
