# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.2] - 2026-12-08

### Fixed
- `Tools::find()` no longer starts a process. Symfony's ExecutableFinder fell back to `command -v` in a shell for a tool it did not find; under load such a fork failed and the tool was taken for missing (anton, lindau media-53). The lookup asks `is_executable()` in each directory of the PATH.
- `Tools::find()` also looks in `/usr/local/bin`, `/usr/bin` and `/bin` after the PATH (`Tools::UsualDirectories`). Cron runs a job with `/usr/bin:/bin`, which left out a self-built ImageMagick in `/usr/local/bin`.
- A name with a slash is taken as a path; a tool not found is looked for again on the next call, a tool found is remembered.

## [0.1.1] - 2026-12-06

### Changed
- Tests: the PDF with an embedded file and a turned page is a fixture made by `make-pdfs.py` (`attached.pdf`), no longer made by qpdf during the test; on the CI runner qpdf 12.3 could not read the attachment from the temporary folder.
- README: badges for CI, version, downloads, license and PHP.

## [0.1.0] - 2026-12-06

### Added
- Format validation and characteristics, moved out of Anton (`Anton\Services\Formats`, `Anton\Helpers\PdfValidator`) and Lotte (`App\Formats`), which had each kept a copy: `FormatValidation` (validate by format group, consistency of extension, content and PRONOM id, `mimeOf()`), `StructuralValidation` (text, CSV, XML, JSON, OOXML, ODF, DOC/XLS/PPT with LibreOffice and its import filters, ZIP/TAR/GZ), `PdfValidator` and `PdfValidationResult` (qpdf, pdftocairo, MuPDF as second opinion; `timeoutFor()` grows with the file, anton#869), `PdfCharacteristics`, `TextCharacteristics`, `AvCharacteristics`, `AvFormats`, `CameraRaw`.
- `Tools`: where each tool is, a configured path or the PATH; replaces the copies' own lookups and `PdfValidator::clearBinaryCache()` (`Tools::reset()`).
- `FormatValidationServiceProvider`: tool paths from `config('format-validation.binaries')`, timeouts from `format-validation.timeout` and `deep_timeout`, the application's log.

- Test fixtures of our own: the PDFs are made by `tests/fixtures/make-pdfs.py` (a scan with an OCR layer, a damaged one, a damaged CCITT page, a JBIG2 page) instead of scans from a holding.

### Changed (against the copies in Anton and Lotte)
- `FormatValidation` takes its timeouts, logger and helpers through its constructor; `enabled()`, `atIngest()` and `record()` stay in the applications, as does refusing an invalid file at ingest.
- `TextCharacteristics::iconvName()` takes the recorded characteristics (an array), not a medium.
