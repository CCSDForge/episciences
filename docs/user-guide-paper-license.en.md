# Paper license — User guide

*[English](user-guide-paper-license.en.md) · [Français](user-guide-paper-license.fr.md)*

This guide explains where the license of a paper comes from, what happens to it from one version to the
next, and when an alert is shown on the paper management page.

## In short

| Key points | |
|---|---|
| Where does the license come from? | From the repository where the paper is deposited (HAL, arXiv, Zenodo…), retrieved at submission. |
| Who can change it? | The editorial secretaries, administrators and chief editors of the journal, from the paper management page. |
| What about a new version? | A license chosen by the journal applies to every version. Otherwise, the new version gets the repository license, or else the license of the previous version. |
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

The license is also updated when the metadata of the paper are updated from its management page.

## A license chosen by the journal

By submitting a paper to a journal, the author accepts the license of the journal. When the journal changes
the license of a paper (see [Change the license](#change-the-license-of-a-paper)), this choice:

- applies to **every following version** of the paper;
- is **never replaced** by the repository license, neither when a new version is submitted nor when the
  metadata are updated.

## New version of a paper

Each version has its own license. When the author deposits a new version:

| Situation | License of the new version |
|---|---|
| The journal chose the license of the previous version | The one chosen by the journal |
| The repository returns a license | The repository license |
| The repository returns nothing | The license of the previous version |

A temporary version (answer to a revision request without a new deposit) gets the license of the previous
version.

## Change the license of a paper

1. Open the paper management page.
2. On the **Licence:** line, click **Edit**. If the paper has no license, you can also click
   **Set the license** in the "Missing license" alert.
3. Choose the license and click **Save**.

If the journal has allowed licenses, only those are offered. The change appears in the paper history
("License updated").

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
