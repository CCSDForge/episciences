# HAL SWORD client

`Episciences\Hal\Sword` deposits documents in HAL with its [SWORD API](https://api.archives-ouvertes.fr/docs/sword).
It knows nothing about journals, papers or reviews: the caller builds the TEI and decides what to do with the answers.

## Usage

```php
$client = new SwordClient(new \GuzzleHttp\Client(), new SwordConfig($url, 'hal', $login, $password));

$errors = (new AofrValidator())->validate($tei);          // [] when the TEI is valid
$package = DepositPackage::create($tei, ['report.pdf' => $path]);
$receipt = $client->deposit($package, new DepositOptions(OnBehalfOf::uid(42)));

$report = $client->status($receipt->document);            // DocumentStatus and comment of the moderators
$client->replace($receipt->document, $package, $options); // metadata and files
$client->updateMetadata($receipt->document, $tei, $options);
$client->delete($receipt->document, $options);
```

- `SwordConfig` takes the base URL without the portal, HTTPS only.
- `DepositOptions(test: true)` sends `X-test: 1`: HAL checks the deposit without doing it. The receipt has no document.
- The names of the files are the `target` of the `<ref type="file">` of the TEI. Use `DepositPackage::safeFileName()`.
- The receipt holds the password of the HAL document: do not log it.
- `status()`, `updateMetadata()` and `delete()` need the version of the document.

## Failures

Every failure is a `SwordException`, with the HTTP status when HAL answered.

| Exception | Meaning | Send again? |
|---|---|---|
| `SwordAuthenticationException` | Account refused, or no right on the document | No |
| `SwordDuplicateException` | HAL holds the document already; `$document` is set when HAL names it | No |
| `SwordMetadataException` | Metadata, files or headers refused | After a correction |
| `SwordUnavailableException` | Nothing was done | Yes |
| `SwordUnknownResultException` | The deposit may exist in HAL, its answer was lost | Never blindly |

Only `status()` tries again by itself. A `POST` whose answer is lost may have created a document: sending it again
would create a duplicate.

## Pitfalls of the API

- The metadata file is named `hal.xml`: a second dot (`hal.tei.xml`) is refused. `Content-Disposition` names this
  file, not the archive.
- `Packaging` is also sent as `X-Packaging`.
- The first author has `role="crp"`, otherwise HAL reports a missing contributor. The authors are repeated in
  `titleStmt` and `analytic`.
- A file is `<ref type="file" subtype="author" n="1" target="..." id="file-1"/>`, and its licence refers to it with
  `<ref corresp="#file-1"/>`.
- A metadata update must not mention files: `updateMetadata()` removes `editionStmt` and the `ref` of the licence.
- The ORCID is `<idno type="ORCID">` in `<author>`; the lowercase `orcid` type is refused.
- HAL describes a duplicate as JSON inside `sword:verboseDescription`, in two forms: identifiers as keys, or a text
  with a link.

## Schema

`library/Episciences/Hal/Sword/schema/` holds a copy of the HAL schema, so that the check needs no network access:

- `aofr-sword.xsd`: the schema of HAL, where only the two imported `schemaLocation` are local paths;
- `xml.xsd`: the copy of the W3C;
- `gmlce-stub.xsd`: stands in for `geometryCompact.xsd`, which imports about sixty schemas for a single element
  (`SimpleRectangle`), whose content is not checked.

When HAL changes its schema: download <https://hal.archives-ouvertes.fr/documents/aofr-sword.xsd>, set the two
`schemaLocation` to `xml.xsd` and `gmlce-stub.xsd`, then run the tests of `tests/unit/library/Episciences/Hal/Sword`.
