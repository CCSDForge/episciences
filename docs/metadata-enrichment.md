# Metadata Enrichment Pipeline

Episciences enriches published papers with external scholarly metadata harvested from authoritative third-party academic APIs (OpenAIRE, Crossref, OpenCitations, OpenAlex, zbMATH Open, Scholexplorer, and Software Heritage).

This pipeline runs asynchronously (typically via automated nightly cron jobs or manual CLI execution) to supplement author-provided submission metadata with persistent identifiers, citation metrics, funding acknowledgments, classifications, dataset links, and peer review notices.

---

## Architecture Overview

```mermaid
flowchart TD
    Paper["Published Paper (PAPERS.DOCUMENT)"]

    subgraph ExternalAPIs["External Scholarly APIs"]
        OpenAire["OpenAIRE Research Graph v3"]
        Crossref["Crossref & OpenCitations v2"]
        OpenAlex["OpenAlex API"]
        Zbmath["zbMATH Open API"]
        Schol["Scholexplorer v3 API"]
    end

    subgraph Repos["Source Repository APIs"]
        HAL["HAL (OAI-DC / TEI XML)"]
        ArXiv["arXiv API"]
        Zenodo["Zenodo / BAOBAB (DataCite)"]
    end

    subgraph Caches["PSR-6 Cache Pools (cache/)"]
        CP_OA["openAireResearchGraph"]
        CP_Auth["enrichmentAuthors"]
        CP_Fund["enrichmentFunding"]
        CP_Schol["scholexplorerLinkData"]
    end

    subgraph DB["Database Storage"]
        DocJson["PAPERS.DOCUMENT (JSON cache)"]
        Record["PAPERS.RECORD (OAI-DC / TEI)"]
        Citations["PAPER_CITATIONS & PAPER_LINK"]
    end

    subgraph Downstream["Downstream Consumers"]
        SolrQueue["Solr Indexing (solr:index)"]
        NextISR["Next.js Cache Revalidation"]
    end

    Paper -->|"Enrichment CLI Commands"| ExternalAPIs
    Paper -->|"Enrichment CLI Commands"| Repos

    ExternalAPIs --> Caches
    Caches --> DB
    Repos --> DB

    DB --> Downstream
```

---

## Enrichment Channels & Commands

All enrichment commands live in `scripts/` and run via `php scripts/console.php`. Every command supports:
- `--dry-run`: Preview updates without writing to the database.
- `--rvcode=<code>`: Restrict processing to a single journal.

| Data Domain | Console Command | External Service / API | Stored In |
|-------------|-----------------|------------------------|-----------|
| **Bibliographic References** | [`enrichment:extract-biblio-refs`](./console-commands.md#enrichmentextract-biblio-refs) | [Biblioref API](./biblioref-extraction.md) (GROBID) | `DOCUMENT.bibliographical_references` |
| **Author ORCID & Affiliations** | [`enrichment:creators`](./console-commands.md#enrichmentcreators) | OpenAIRE Graph API v3 & HAL TEI | `DOCUMENT.authors`, `RECORD` |
| **Funding & Grants** | [`enrichment:funding`](./console-commands.md#enrichmentfunding) | OpenAIRE Graph API v3 & HAL | `DOCUMENT.funding` |
| **Citation Counts & Metrics** | [`enrichment:citations`](./console-commands.md#enrichmentcitations) | OpenCitations v2, OpenAlex, Crossref | `PAPER_CITATIONS`, `DOCUMENT.citations` |
| **Dataset & Software Links** | [`enrichment:links`](./console-commands.md#enrichmentlinks) | Scholexplorer API v3, Software Heritage | `PAPER_LINK`, `DOCUMENT.datasets` |
| **Economics Classifications** | [`enrichment:classifications-jel`](./console-commands.md#enrichmentclassifications-jel) | OpenAIRE Graph API v3 | `DOCUMENT.classifications.jel` |
| **Math Classifications** | [`enrichment:classifications-msc`](./console-commands.md#enrichmentclassifications-msc) | zbMATH Open API | `DOCUMENT.classifications.msc` |
| **Peer Review Notices** | [`enrichment:zb-reviews`](./console-commands.md#enrichmentzb-reviews) | zbMATH Open API | `DOCUMENT.reviews.zbmath` |
| **SPDX Licences** | [`enrichment:licences`](./console-commands.md#enrichmentlicences) | Source Repository APIs | `PAPERS.DOCUMENT`, `PAPERS.LICENCE` |

---

## Service Integrations & Protocols

### 1. OpenAIRE Research Graph API v3
- **Class:** `Episciences\Api\OpenAireApiClient` / `Episciences_OpenAireResearchGraphTools`
- **Protocol:** REST API with OAuth2 / AAI client-credentials flow (`OPENAIRE.CLIENT_ID`, `OPENAIRE.CLIENT_SECRET`).
- **Enrichments provided:**
  - Author ORCIDs and verified ROR affiliation identifiers.
  - Research grants, project names, and funder IDs (EU Horizon, ANR, etc.).
  - JEL classification codes for economics articles.
- **Throttling:** Honors API quotas and exponential backoff on HTTP 429.

### 2. OpenCitations & OpenAlex & Crossref
- **Classes:** `Episciences_OpencitationsTools`, `Episciences_OpenalexTools`, `Episciences_CrossrefTools`
- **Protocol:** REST APIs querying by paper DOI (`doi:10.xxxx/...`).
- **OpenCitations v2:** Queries `https://api.opencitations.net/index/v2/citations/` with rate-limiting.
- **OpenAlex:** Enriches normalized citation counts, concepts, and related works.

### 3. Scholexplorer v3 & Software Heritage
- **Class:** `Episciences\Api\ScholexplorerApiClient` / `Episciences_SoftwareHeritageTools`
- **Protocol:** Scholexplorer REST API v3 with JWT authentication token flow.
- **Dataset Linking:** Identifies bilateral links between papers and research datasets (Zenodo, Dataverse, Figshare, Pangaea).
  The Scholix relation type is stored in the linked data vocabulary (`IsRelatedTo` and unknown types as `isRelatedMaterial`),
  see [Linked Data Relationships](./linked-data-relationships.md#inbound-datacite--scholix-to-stored).
- **Software Heritage:** Generates SWH persistent identifiers (SWHIDs) for software deposits deposited via HAL.

### 4. zbMATH Open
- **Class:** `Episciences_ZbjatsTools`
- **Protocol:** REST queries using journal ISSN and paper MSC/zbMATH identifiers.
- **Enrichments:** Extracts MSC 2020 classification codes and links to published zbMATH Open expert reviews.

---

## Stored authors and versions

The authors shown on the paper page and used by the exports (`authors` table, `DOCUMENT.authors`)
come from the repository, then are completed by the enrichments (HAL TEI, OpenAIRE) and by hand
(ORCID and affiliations added from the paper page).

- **Synchronization:** when a new version is saved (submission, COAR Notify inbox) and when the metadata
  of the latest version are updated, the stored authors are synchronized with the repository
  (`Episciences_Paper_Authors_Repository::syncFromPaper()`): the author list, its order and the names
  come from the repository (OAI-DC, the HAL TEI when it lists the same authors, or the contributors given
  by the repository; when the repository gives contributors, the OAI-DC authors do not overwrite them);
  the ORCID and affiliations already stored are kept for the same authors
  (`Episciences\Paper\Authors\AuthorListMerger`): first the same ORCID, anywhere in the list; then the
  same identity at the same position; then the same identity elsewhere, homonyms taken in order. The
  identity is the family name (case, accent, space and hyphen insensitive) with compatible given names:
  each given name supplied by both is the same or the initial of the other ("J." matches "Jean",
  "Marie C." matches "Marie Claire", "Marie Anne" does not; "Wei" does not match "Li"; a missing given
  name matches any); a name without comma ("Jane Doe") is also read as given name + family name.
- **ORCID conflicts:** only for the same identity at the same position, a stored ORCID wins over another
  ORCID given by the repository; the conflict is logged (and listed by `enrichment:creators --dry-run -v`).
  Elsewhere in the list, two different ORCID are two persons.
- **Stored data not kept:** a stored author not recognized in the repository list (e.g. family name
  written differently, "van der Berg" / "Berg") is dropped with the list; its stored ORCID and affiliations
  are logged as a warning and listed by `enrichment:creators --dry-run -v`, to be added again by hand.
- Nothing is written when the repository gives no author, nor for a version that is not the latest one.
  The reference row is replaced in a transaction, only if the version is still the latest one and the
  row did not change since it was read; otherwise the synchronization fails (reported, to be run again).
  Every write of the authors drops the cached exports of all the versions of the paper
  (`Episciences_Paper::deleteAllMetadataCache()`; the exports are cached per version, tagged by paper).
- **One row per paper, one per former version only when needed:** the `authors` row with `docid` NULL
  holds the authors of the latest version. When a new version changes the author list (other authors,
  or another order, homonyms included), each former version without row of its own first gets a copy of
  the former list (`docid` set), so that it keeps showing its own authors. A unique key allows a single
  row per version. The copy is made from the list stored when the change happens: for a paper that
  already had several versions before this mechanism was deployed, the former versions get the list
  stored at that time, not the one they were submitted with (lists that were never stored cannot be
  rebuilt).
- **Author changes from a former version:** a former version whose authors were kept apart shows no
  ORCID nor affiliation controls; those controls change the authors of the latest version. They are
  refused when the author list changed after the page was loaded (the names sent back by the form, or the
  name and ORCID of the author chosen for the affiliations, are checked against the stored list), and the
  write itself only replaces the authors that were read.
- **Known limit:** removing a submitted paper (`PaperController::removeAction()`) deletes all the author
  rows of its `paperid`, those of the former versions included.
- **Batch scripts:** `papers:update-document` and `UpdatePapersNewJsonFieldDocument` update the records
  without synchronizing the authors (they only insert missing ones), contributors given by the repository
  included; use `enrichment:creators`, with `--dry-run -v` first, to synchronize existing papers.
  `enrichment:creators` only selects **published** papers with a **DOI**, also with `--paperid`: the
  other papers are synchronized at their next version or metadata update.

---

## Caching Strategy & Cache Purge

To prevent redundant API queries across repeated cron ticks or web requests, responses from external providers are cached using Symfony PSR-6 `FilesystemAdapter` pools inside `cache/`:

| Pool Name | Used By | Default TTL |
|-----------|---------|-------------|
| `openAireResearchGraph` | `enrichment:creators`, `enrichment:funding`, `enrichment:classifications-jel` | 30 days |
| `enrichmentAuthors` | `enrichment:creators` (HAL & OpenAIRE parsed authors) | 30 days |
| `enrichmentFunding` | `enrichment:funding` | 30 days |
| `scholexplorerLinkData` | `enrichment:links` | 30 days |
| `scholexplorerAuthToken` | `ScholexplorerApiClient` (JWT token) | Dynamic (from token expiry) |

### Invalidation: `enrichment:clear-cache`
When external API response formats change (e.g. migration from OpenAIRE v1 to v3), existing cache keys (`md5($doi)`) would otherwise continue returning stale schemas. Purge the cache using:

```bash
# Purge OpenAIRE cache pools
php scripts/console.php enrichment:clear-cache

# Purge Scholexplorer pools
php scripts/console.php enrichment:clear-cache --scholexplorer

# Purge all enrichment cache pools
php scripts/console.php enrichment:clear-cache --all
```

---

## Downstream Effects (Search & Frontend)

Whenever an enrichment modifies a paper's metadata in `PAPERS.DOCUMENT`:
1. **Solr Search Index:** An indexing task is automatically queued (`SolrIndexing::enqueueIndex($docid)`). The worker re-extracts the updated keywords, authors, classifications, and funding into the Solr core.
2. **Next.js Frontend:** A cache revalidation tag message is dispatched (`RevalidationService::enqueueTag('article-' . $docid)`) to invalidate the static ISR cache on the public frontend.

---

## Recommended Production Cron Schedule

Enrichment tasks are non-blocking and should run periodically during low-traffic windows:

```cron
# Pre-extract bibliographic references (GROBID / Biblioref)
30 0 * * * www-data php /var/www/htdocs/scripts/console.php enrichment:extract-biblio-refs -q

# Enrich author ORCIDs and affiliations (OpenAIRE & HAL)
0 1 * * 1 www-data php /var/www/htdocs/scripts/console.php enrichment:creators -q

# Enrich funding acknowledgments
0 2 * * 1 www-data php /var/www/htdocs/scripts/console.php enrichment:funding -q

# Refresh citations counts (OpenCitations, OpenAlex, Crossref)
0 3 * * 0 www-data php /var/www/htdocs/scripts/console.php enrichment:citations -q

# Discover zbMATH reviews & MSC classifications
0 4 * * 0 www-data php /var/www/htdocs/scripts/console.php enrichment:zb-reviews -q
30 4 * * 0 www-data php /var/www/htdocs/scripts/console.php enrichment:classifications-msc -q

# Enrich dataset links (Scholexplorer v3)
0 5 * * 0 www-data php /var/www/htdocs/scripts/console.php enrichment:links -q
```
