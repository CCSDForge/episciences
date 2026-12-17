# Authors of a paper — User guide

*[English](user-guide-paper-authors.en.md) · [Français](user-guide-paper-authors.fr.md)*

This guide explains where the authors shown on a paper page come from, what happens to them when the
metadata are updated or when a new version is submitted, and what happens to the ORCID and affiliations
added by hand.

## In short

| Key points | |
|---|---|
| Where do the authors come from? | From the repository where the paper is deposited (HAL, arXiv, Zenodo…). |
| Who decides the list and the names? | The repository: the list, the order and the names (first names included) are those of the repository. |
| What about the ORCID and affiliations added by hand? | They are kept for the same authors when the authors are updated from the repository, even if the repository gives another ORCID. |
| When are the authors updated? | When a new version is submitted, and when the metadata of the latest version are updated. |
| And the former versions? | If a new version changes the list of authors, each former version keeps its own list. |

## Where do the authors come from?

At submission, Episciences takes the authors from the repository where the paper is deposited. For HAL,
the detailed record of the document is used when it lists the same authors: it gives the full first
names (middle names included), the ORCID and the affiliations.

The authors can then be completed:

- automatically, with the ORCID and affiliations found in HAL or in the OpenAIRE Research Graph;
- by hand, from the paper page: the **Update the ORCID** button and the affiliations of each author.

## Update of the authors

The authors are updated from the repository:

- when a **new version** is submitted;
- when the **metadata are updated** from the paper page (latest version only).

The repository decides the list of authors, their order and their names. For example, an author stored
with an initial ("J. Doe") gets the first name given by the repository ("Jane Doe").

The ORCID and affiliations already stored, added by hand or by an earlier enrichment, are **kept** for the
same authors: an author is recognized by its ORCID, otherwise by its family name with a compatible first
name ("J." and "Jean" are the same author, "Wei Wang" and "Li Wang" are two). When the author stays at the
same position, a stored ORCID is kept even when the repository gives another one; the difference is
logged, and the ORCID can be corrected from the paper page.

An author whose name is written too differently by the repository (for example "van der Berg" and "Berg")
is not recognized: their stored ORCID and affiliations are not carried over to the new list. They are
logged, so that the journal can add them again from the paper page.

If the repository gives no author, the stored authors are left as they are.

## New version with other authors

When a new version adds, removes or reorders authors:

- the paper page of the new version shows the new list;
- each former version keeps showing its own list of authors, with its ORCID and affiliations.

When a new version keeps the same authors in the same order, only their names or details are updated (for
example "J. Doe" becomes "Jane Doe"): the former versions then show the updated names too, as they share
the list of the latest version.

For a paper that already had several versions before this update of Episciences, the former versions keep
the list stored at the time of the first change, which may differ from the list they were submitted with.

The ORCID and affiliation controls change the authors of the latest version: they are not shown on a
former version whose list of authors differs. If the list of authors changes while the page is open (a new
version was submitted meanwhile), the changes are refused: reload the page and try again.
