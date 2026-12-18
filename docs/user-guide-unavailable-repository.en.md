# Unavailable repository — User guide

*[English](user-guide-unavailable-repository.en.md) · [Français](user-guide-unavailable-repository.fr.md)*

This guide explains what happens when the repository of a paper (arXiv, HAL…) does not answer while the journal
team updates its metadata or edits its version.

## In short

| Key points | |
|---|---|
| When? | The repository is overloaded, too slow or temporarily down. |
| arXiv papers | The metadata are read from DataCite, as at submission. A message says so. |
| Other repositories (HAL…) | No fallback source: nothing is changed, try again later. |
| Document unknown to the repository | This is not an unavailability: the usual error message is shown. |

## Updating the metadata

**Update metadata** button, on the paper page or its management page.

- **The repository answers**: usual update from the repository.
- **arXiv does not answer, DataCite does**: the metadata are updated from DataCite and this message is shown:
  "The open archive is not responding at the moment: the metadata of this article were read from DataCite.
  The next update will read them from the open archive again."
  DataCite gives the same information as arXiv (title, authors, abstract, categories). The MSC classes of the
  record are those supplied by DataCite; the MSC classes stored for the paper are not changed.
- **Neither the repository nor DataCite answers** (or the repository has no fallback source): the metadata are not
  changed and this message is shown:
  "The open archive is not responding at the moment: the metadata of this article have not been changed.
  Please try again later."

## Editing the version of an arXiv paper

**Edit** button (pencil icon) next to the latest version, on the paper management page.

- **List of versions**: when arXiv does not answer, the versions are read from DataCite. DataCite is updated a few
  hours after arXiv: a version just online may be missing, and the form may then show "The current version is the
  most recent version.". Try again once arXiv answers.
- **Neither arXiv nor DataCite answers when the form opens**: no version is offered, so the new version cannot be
  saved. This message is shown:
  "The open archive is not responding at the moment: its versions could not be read. Please try again later."
- **Saving the new version**:
  - when the metadata are read from DataCite, the version is saved and the same message as for the update is shown
    ("… were read from DataCite …");
  - when arXiv and DataCite stop answering between the opening of the form and the saving, the new version (and the
    chosen status) stay saved, but not its metadata. This message is shown:
    "The new version has been saved, but some of its data (files, linked data, authors or enrichments) could not
    be stored: update its metadata from the article page."
    Click **Update metadata** later.

## What to do

- After a "read from DataCite" message: nothing is required. To get the arXiv record back, click
  **Update metadata** again once arXiv answers.
- After a "try again later" message: wait a few minutes, then try again.
