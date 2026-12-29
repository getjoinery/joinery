# PDF Writer

`PdfWriter` (`includes/PdfWriter.php`) is the one door for making and stamping PDFs. A feature hands it a description of a PDF, a **recipe**, and gets the finished bytes back. A recipe can start from somebody else's PDF, put pictures and text on its pages, add pages of its own, and ask for the result to be sealed so that any later change is detectable.

No feature touches a PDF library itself. Reading a PDF's text is `DocumentText` ([Document Text](document_text.md)).

## Calls

```php
PdfWriter::available(): array        // ['ok', 'reason', 'sources', 'seal']
PdfWriter::normalize(string $pdf): array   // ['status', 'bytes', 'warnings', 'detail']
PdfWriter::describe(string $pdf): array    // ['status', 'pages' => [['width', 'height'], ...], 'warnings', 'detail']
PdfWriter::compose(array $recipe): array   // ['status', 'bytes', 'pages', 'recipe_pages', 'warnings', 'seal', 'replaced', 'detail']
```

None of them throws. `status` is one of:

| Status | Meaning |
|---|---|
| `ok` | Done |
| `secured` | The PDF needs a password to open |
| `too_large` | Over a limit below |
| `failed` | Damaged file, timeout, out of memory, or a refusal; `detail` says which |
| `unavailable` | A piece is missing on this box; `detail` names it |

`unavailable` is decided from what is installed, before anything runs: the library, the fonts, the `qpdf` program, a parser-jail launcher that can hand `qpdf` a file, the sealing identity. `available()` reports the same: `sources` is whether an outside PDF can be taken, `seal` whether a result can be sealed. A recipe with no outside PDF and no seal needs neither. One case comes later: a timestamp that was asked for and not given ([The timestamp](#the-timestamp)).

### `normalize()`

The one treatment every outside PDF gets before anything else looks at it: a file its author locked against editing is unlocked, and form values and annotation appearances are baked into the page. Without it, a value typed into a fillable form is missing from the stamped copy.

A feature that shows a PDF to people and later stamps it stores the normalized copy once and uses it for both, so what was seen is what gets stamped. Normalizing a normalized file is harmless.

`warnings` tells the caller what was done to the file, because the caller may need to tell a person:

| Warning | Meaning |
|---|---|
| `restrictions_removed` | The author's "no editing" restriction was removed. Tell the person who uploaded it. |
| `signature_removed` | The file carried a digital signature, which rewriting it destroyed. |
| `characters_replaced` | (`compose()`) A character no font here has was drawn as `?`; `replaced` holds the characters. |

A place reserved for a signature and still empty is not a signature, and neither is Adobe's usage-rights signature, which many fillable forms carry so that Reader can save them.

### `describe()`

Normalizes, then returns each page's width and height in points, as displayed (rotation applied).

### `compose()`

```php
$result = PdfWriter::compose(array(
    'source' => $pdf_bytes,          // optional: an outside PDF to start from
    'pages'  => array(               // optional; default is every source page in order
        array('source' => 1),
        array('blank' => array(612, 792)),
    ),
    'images' => array('sig1' => $png_bytes),     // PNG or JPEG
    'marks'  => array(
        array('page' => 1, 'kind' => 'image', 'image' => 'sig1', 'x' => 72, 'y' => 650, 'w' => 150, 'h' => 50),
        array('page' => 1, 'kind' => 'text',  'text' => 'Jane Example', 'x' => 72, 'y' => 715, 'size' => 10, 'color' => '#0000a0'),
        array('page' => 2, 'kind' => 'html',  'html' => '<h2>Certificate</h2>...', 'x' => 72, 'y' => 72, 'w' => 468),
    ),
    'title' => 'Service agreement',
    'seal'  => true,
    'seal_reason' => 'Document completed',
    'timestamp'   => PdfSeal::timestampUrl(),   // the outside clock the seal must carry, or '' for none
));
```

- Positions are in points from the top-left corner of the page as displayed. `page` numbers the recipe's pages from 1. A page stored rotated comes out upright, at the size `describe()` reported. A cropped page comes out cropped: what a PDF reader shows of the page (its crop box, cut to its media box) fills the finished page.
- A text mark is one line; its `y` is the baseline, and a tab or line break in it is a space. `size` is in points, `color` is `#rrggbb`, and `bold` is a flag.
- A `source` is always normalized first, so its warnings appear in the result.
- With no `source`, `pages` is required and every page is blank.
- `html` is the library's own HTML subset: headings, paragraphs, tables. It reads no file and no URL; an `<img>` draws nothing.
- An HTML mark that does not fit continues on added pages of the same size, placed directly after its page; recipe pages after it move down. It starts at its `x` and `y` and keeps its `w` throughout. `top` is the space kept clear at the top of each added page and `bottom` the space kept clear at the bottom of every page it touches, 36 points each unless given. The clear space belongs to the page: where a page's HTML marks give different values, the largest is used.
- A page's HTML marks are drawn after its other marks, in the order listed, each starting on the recipe's own page. A second one that runs over continues on the pages the first added.
- `pages` in the answer is the finished file's pages, added ones included. `recipe_pages` holds, for each page of the recipe in order, the number of the finished page it became. A mark's `page` is always a recipe page.
- Text is drawn in Helvetica when every character is in it and in DejaVu Sans otherwise. DejaVu Sans covers Latin, Greek and Cyrillic; it has no Chinese, Japanese or Korean. A character neither font has is drawn as `?`, with the warning above.
- With `seal`, the result carries `'seal' => ['fingerprint' => <SHA-256 of the certificate>, 'timestamp' => ['time' => <UTC>, 'by' => <the service's name>]]`; `timestamp` is null for a seal with none.

Limits, each a constant on `PdfWriter`: a source of 15 MB (`MAX_SOURCE_BYTES`), 500 pages (`MAX_PAGES`), images of 4 MB together (`MAX_IMAGE_BYTES`), 2,000 marks (`MAX_MARKS`). The finished PDF has a ceiling of about 23 MB, which is `DocumentText::MAX_ANSWER_BYTES` once it is base64. A limit that can be told from the recipe is `too_large` before anything is opened; the page count of a source, the pages an HTML mark adds and the size of the result are found while composing. Added pages count toward the 500.

## The seal

A sealed PDF carries a signature over every byte of the file (PAdES B-B). A PDF reader shows it as valid and **its issuer as not trusted**: the certificate is the site's own, not one a certificate authority issued. The seal shows that the file has not changed since this site wrote it, and nothing more. With no timestamp it reads as expired once its certificate's ten years are over.

### The timestamp

A seal can carry the time from an outside clock (PAdES B-T). An RFC 3161 timestamp service signs the SHA-256 of the seal's signature together with its own time, so the sealed file is shown to have existed then by somebody other than this site, and the seal does not expire with this site's certificate. The setting `pdf_seal_timestamp_url` (admin settings, **Sealed PDFs**) names the service; its default is DigiCert's, which is free and needs no account, and blank means none. A recipe asks for it by passing `timestamp`.

- **What is sent** is that one hash and a random number, about 60 bytes. The document is never sent.
- **What is believed.** Most services answer over plain http, so the answer proves itself: the library checks that it is over this hash, answers this request, gives a time near this server's, and is signed by a certificate made only for timestamping. `PdfSeal::stamp()` then checks that the certificate traces to an authority in this server's own trust store.
- **Never a seal without it.** When the service does not answer (two tries of up to 8 seconds each) or its answer does not hold, `compose()` answers `unavailable` and no file: the caller tries again later. A caller that would rather have a seal with no timestamp passes `''`.
- The time is known only once the file is sealed, so nothing printed in the document can state it. A caller keeps it from the answer.

### Reading a seal back

`PdfSeal::check($cms, $content_sha256)` says what a signature taken from a PDF is: `ours` (this site's own key made it, with a certificate used now or once), `holds` (and it is over exactly those bytes), `fingerprint` and `timestamp`. It is handed the signature and the hash of the bytes it covers, never the PDF, so no parser is involved. The key decides: our certificate copied beside somebody else's signature is not ours. `PdfSeal::certificates()` lists every certificate this site has sealed with. Joinery Sign's public [Check a document](../plugins/sign/docs/overview.md#checking-a-finished-pdf) page is built on both.

### The identity

`PdfSeal` (`includes/PdfSeal.php`) holds the identity:

- The certificate and its private key are one sealed setting, `pdf_seal_identity`. `update_database` mints it through `PdfSeal::provisionIdentity()` and renews it there when under a year remains; no request mints one. It is a regenerable sealed secret: a value that cannot be opened on this site (a database copied from another) is cleared and minted again by the sealed-secret reconciler.
- A mint never overwrites a value another process wrote first, and a renewal replaces exactly the value it judged.
- A new identity retires nothing. A sealed PDF carries its own certificate and still verifies as unchanged.
- Every certificate ever minted has a row in `psc_pdf_seal_certificates` (`PdfSealCertificate`), public part only. `PdfSeal::isOurs($fingerprint)` answers whether a seal was this site's, before or after a renewal.
- The certificate is named for the site's host when it was minted (`<host> document seal`). The name is a label; the fingerprint is the identity. A site copied together with its secret key shares the identity with its original.

## How it runs

Every step that opens an outside PDF or an outside image runs in the parser jail's subprocess ([Document Text](document_text.md) § The parser jail). The web worker parses nothing.

1. **Classify and normalize** (only with a `source`): two runs of the `qpdf` program through `DocumentText::runTool()`, which hands it the PDF as a file. `qpdf --requires-password` answers by exit code: 0 needs a password (`secured`), 3 is owner-restricted (`restrictions_removed`), 2 is a plain file. Then `qpdf --decrypt --generate-appearances --flatten-annotations=all`.
2. **Build**: `DocumentText::parseWith('PdfComposer', …)`. `PdfComposer` (`includes/PdfComposer.php`) is a `SandboxParserInterface` class and the only file that names the PDF library's document classes (`tecnickcom/tc-lib-pdf`). It imports the pages, draws the marks, and, for a seal, leaves room for the signature. It is given no key.
3. **Seal** (only when asked), in the caller's process: `PdfSeal::apply()`. The subprocess answered the document with the signature's room closed up, and the byte range of the finished file. That answer came from a process that parsed a stranger's file, so the range is checked before anything is signed: four non-negative whole numbers, starting at the first byte, covering exactly the bytes answered, with room of an even size between 4 and 65,536 bytes. The signature is over every byte answered and is written into the room, with its timestamp when one is asked for (`PdfComposer` leaves more room then). No PDF is parsed in this step.

The subprocess runs with `DocumentText::PARSER_EXTENSIONS` and nothing else. The library's file package names twelve `CURLOPT_*` and `CURLPROTO_*` constants when it loads; `PdfComposer` defines them, and the `curl` extension is not loaded.

Each stage frees what it replaced before the next starts, so a compose at every limit at once stays inside a web worker's 128 MB.

## Fonts

The library ships no fonts. `includes/pdf_fonts/` holds the definitions `PdfComposer` reads: the 14 standard PDF fonts (`core/`, metrics only) and DejaVu Sans regular and bold (`dejavu/`), each with its licence. `PdfComposer::sandboxReads()` names that folder, which is how the fenced subprocess is allowed to read it. Nothing writes there at run time.

`maintenance_scripts/dev_tools/build_pdf_fonts.php` regenerates the folder from the library's own build. Run it by hand when the library is upgraded, and commit what it writes.

## Dependencies

- `tecnickcom/tc-lib-pdf` in `composer.json`. The lock file pins its 14 packages; upgrade it on purpose, then rebuild the fonts and run the tests.
- `qpdf`, a system package (`composer.json` `extra.joinery-system-packages`), installed at the platform's root moments.
- The parser-jail launcher 2.2.0 or later for outside PDFs under the jail (`stdin-file` on its features line). A box with an older launcher answers `unavailable` for a recipe with a source until the next root moment installs the current one; a recipe with no source composes meanwhile.

## Tests

- `tests/unit/pdf_writer_test.php` (safe tier): marks, fonts and replaced characters, HTML reading no file or URL, an HTML mark that runs past its page (the finished page list, the map from recipe pages, order, the page limit, a second mark on the same page, the clear space), the limits, the seal verified by `openssl`, every refused byte range, the key staying out of the subprocess, the subprocess's extensions, typed form values, locked and password-protected files, an earlier signature, a rotated page, every limit at once in 128 MB, and the font folder left unchanged. Checks that start from an outside PDF are skipped where `qpdf` is absent.
- `tests/unit/pdf_seal_timestamp_test.php` (safe tier): the timestamp's time and name, what the service is sent, every answer that is refused with no file made, and a seal read back: changed bytes, another key's seal, our certificate beside another key's signature. The service is a stand-in with its own authority (`tests/lib/fake_timestamp_service.php`), so no suite asks a real one.
- `tests/functional/pdf_seal_identity_test.php` (test-db tier): the first mint, a mint and a renewal that lose a race, a value that cannot be opened, and old certificates staying known.
- `tests/unit/document_text_test.php` covers a handler's declared folders and `runTool()` handing a program a file.
- `tests/security/parser_surfaces_test.php` pins where the library and `qpdf` may be named.
- `maintenance_scripts/install_tools/joinery_jail/` holds the launcher's own tests for `--stdin-file` (`go test`).
