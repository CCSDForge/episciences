# Paper license — User guide

*[English](user-guide-paper-license.en.md) · [Français](user-guide-paper-license.fr.md)*

This guide explains where the license of a paper comes from, what happens to it from one version to the
next, and when an alert is shown on the paper management page.

## In short

| Key points | |
|---|---|
| Where does the license come from? | From the repository where the paper is deposited (HAL, arXiv, Zenodo…), retrieved at submission. |
| Who can change it? | The editorial secretaries, administrators and chief editors of the journal, from the paper management page. |
| What about a new version? | It gets the repository license, like a first version, even if the journal chose the license of the previous version. Without a repository license, it has none. A temporary version gets the license of the version it comes from. |
| When is an alert shown? | Once the paper is accepted, if its license is missing, not recognized, or not one of the licenses allowed by the journal. |

## Where does the license of a paper come from?

At submission, Episciences retrieves the license declared in the repository where the paper is deposited.

| Repository | Source of the license |
|---|---|
| HAL, arXiv, Zenodo, ARCHE, BAOBAB | Request to the repository when the paper is saved |
| bioRxiv, medRxiv, Dataverse (DaRUS, Recherche Data Gouv), DSpace (RepositóriUM), Cryptology ePrint | Repository metadata read when the document is looked up |
| Other repositories (e.g. Software Heritage) | None: the journal sets the license manually |

Only web addresses (http or https) and [SPDX](https://spdx.org/licenses/) identifiers (e.g. `CC-BY-4.0`)
are kept. A free statement such as "All rights reserved" is ignored: the paper then has no license and the
"Missing license" alert asks the journal to set one.

When the repository metadata cite several licenses (e.g. the terms of use of a dataset, with one license for the
software and another one for the data):

- the same license cited several times counts once; a link to a license file is ignored when a recognized
  license is also cited (a license file cited alone is kept);
- if several different licenses remain, only those matching the document type are kept: software licenses
  (MIT, GPL, BSD…) for a software, content and data licenses (Creative Commons, Etalab…) for the other documents;
- if a single one remains, it is chosen; otherwise the paper has no license and the journal chooses it (a license
  stored from earlier metadata of the repository is removed, a license chosen by the journal is kept).

For HAL, which gives a license per file, the license of the main file is chosen.

For DSpace, the access right ("open access", "restricted access") is not a license: the license condition of the
record and the rights statements that are not an access right are read.

A GNU license (GPL, LGPL, AGPL) given with its version only, e.g. "GPL-3.0" or the address of its text, is recorded
for this version only (`GPL-3.0-only`); "or later" (`GPL-3.0-or-later`, `GPL-3.0+`) is kept when the repository
states it.

The license is also updated when the metadata of the paper are updated from its management page.

## A license chosen by the journal

When the journal changes the license of a paper (see [Change the license](#change-the-license-of-a-paper)), this choice:

- is **never replaced** by the repository license when the metadata are updated;
- applies to **this version only**: a new version gets the repository license
  (see [New version of a paper](#new-version-of-a-paper)).

## New version of a paper

Each version has its own license. When the author deposits a new version:

| Situation | License of the new version |
|---|---|
| The repository returns a license | The repository license, even if the journal chose the license of the previous version |
| The repository returns nothing | None: the journal can set it (see [Change the license](#change-the-license-of-a-paper)) |

The license of the previous version is not copied. One exception: a temporary version (answer to a revision
request without a new deposit in the repository) gets the license of the version it comes from, including a
license chosen by the journal.

## Change the license of a paper

1. Open the paper management page.
2. On the **Licence:** line, click **Edit**. If the paper has no license, you can also click
   **Set the license** in the "Missing license" alert.
3. Choose the license and click **Save**.

If the journal has allowed licenses, only those are offered. Two options are always added:

- **No license (protected by copyright)**, at the top of the list, for a paper that the journal publishes without
  license: it is then displayed and exported without license, and the "Missing license" alert disappears;
- the current license of the paper when it is not one of the offered licenses, so that it is not lost, followed by
  "current license, outside the offered licenses". Only a recognized license is offered: a license that is not
  recognized as an SPDX license does not appear in the list.

If the paper has no recognized license, the default license of the journal is pre-selected.

The change appears in the paper history ("License updated").

## Alerts on the paper page

Once the paper is accepted, an alert is shown at the top of its management page when its license is an
issue. No alert is shown for a temporary version or for a paper that is not accepted yet.

| Situation | Alert |
|---|---|
| The paper has no license | **Missing license** |
| The journal has allowed licenses and the license of the paper is not one of them (or is not recognized) | **Non-compliant license** |
| The journal has no allowed licenses and the license of the paper is not recognized as an SPDX license | **Unrecognized license** |

An alert does not prevent publication: it asks to check the license. It disappears as soon as the paper has
a license accepted by the journal.

The default license and the allowed licenses of the journal are set from the **Journal › Licenses** menu
(address `/review/licenses`).
