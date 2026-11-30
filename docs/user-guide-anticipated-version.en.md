# New version sent from an open archive while the article is being processed

An author may deposit a new version of their article on an open archive (HAL for instance) and send it to the journal (COAR Notify)
while the article is being processed and the journal has not asked for a new version: for instance
during the review or the copy editing.

## What Episciences does

- The version is **not imported**: the article keeps its current version and status.
- The notification is **never processed again automatically**, even if the journal asks for a new
  version later: the version deposited in advance is not necessarily the one the journal expects.
- If the article is still being processed, two automatic emails are sent:
  - to the author (co-authors in copy): "Your article is being processed: your new version has not
    been taken into account"
    (template `inbox_anticipated_version_author_copy`);
  - to the editors and copy editors of the article, according to the journal's notification
    settings: "New version deposited on the open archive while the article is being processed"
    (template `inbox_anticipated_version_editor_copy`).

  Both emails link to the version deposited on the open archive.
- Nobody is notified for a published, refused, abandoned, obsolete, deleted or removed article.
- Articles whose version can still be replaced (submitted, waiting for reviewing with no review started, ready
  to publish after copy editing, formatting approved by the author waiting for final publication) are
  not affected: the new version replaces the current one, as before.

## What to do

- **The journal wants this version**: it requests a new version from the author on the article
  management page. The author then sends the version again from the open archive, and it is imported.
- **The journal does not want it**: nothing to do. The article continues its process.

## Customising the emails

Both templates can be edited like the others in the *Mails > Templates* menu, "Paper - submission"
group.
