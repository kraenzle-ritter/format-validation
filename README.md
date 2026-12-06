# kraenzle-ritter/format-validation

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="art/koala-dark.png">
    <img src="art/koala.png" alt="A koala clinging to a branch, drawn in the style of a wood engraving" width="240">
  </picture>
</p>

[![CI](https://github.com/kraenzle-ritter/format-validation/actions/workflows/ci.yml/badge.svg)](https://github.com/kraenzle-ritter/format-validation/actions/workflows/ci.yml)
[![Latest Version](https://img.shields.io/packagist/v/kraenzle-ritter/format-validation)](https://packagist.org/packages/kraenzle-ritter/format-validation)
[![Downloads](https://img.shields.io/packagist/dt/kraenzle-ritter/format-validation)](https://packagist.org/packages/kraenzle-ritter/format-validation)
[![License](https://img.shields.io/github/license/kraenzle-ritter/format-validation)](LICENSE)
[![PHP Version](https://img.shields.io/badge/PHP-8.2%2B-blue)](https://www.php.net/)

Its animal is a koala: it sits still and looks closely at every leaf.

Is a file what it says, and is it intact? Each file is checked with the tool of its format group and the outcome returned; recording it, and refusing a file at ingest, is the caller's work. Used by Anton and Lotte (Kraenzle & Ritter), which kept a copy each before (anton#674, NDSA Cn-2.1).

| Group | Tool (quick) | Deep |
|---|---|---|
| PDF | qpdf, veraPDF where the file claims PDF/A, MuPDF as second opinion | pdftocairo |
| TIFF | tiffinfo | `tiffinfo -D` |
| other images, HEIC, camera raw | ImageMagick (every pixel decoded) | |
| audio, video | ffprobe | full ffmpeg decode |
| text, CSV, XML, JSON | encoding and structure, in PHP | |
| OOXML, ODF | the ZIP and its main parts | |
| DOC, XLS, PPT | LibreOffice with the format's import filters | |
| ZIP, TAR, GZ | their own checksums | |

An outcome is `['status' => 'ok'|'failed'|'info', 'details' => [...]]`: `ok` valid, `failed` invalid, `info` not validated (tool missing or timed out), which is never «valid». Formats without a validator give `null`.

```php
use KraenzleRitter\FormatValidation\FormatValidation;

$validation = new FormatValidation(timeout: 120, deepTimeout: 3600);
$outcome = $validation->validate($path, FormatValidation::QUICK, $puid);      // or DEEP
$finding = $validation->consistency($path, 'pdf', 'fmt/95', 'application/pdf'); // null: nothing contradicts
FormatValidation::mimeOf($path);                                               // the content type, corrected for camera raw and AV
```

Characteristics (what a file is made of): `PdfCharacteristics::measure()`, `AvCharacteristics::measure()`, `TextCharacteristics::measure()`; PDF and AV validation return theirs in `details.characteristics`.

## Tools

`Tools::find($name)` gives a tool's binary: a path set with `Tools::configure(['verapdf' => '/opt/verapdf/verapdf'])`, else the PATH. A configured path that is not executable means the tool is missing. In Laravel the service provider sets them from `config('format-validation.binaries')` and the timeouts from `format-validation.timeout` and `deep_timeout`.

## Testing

The fixtures are files of our own; the PDFs are made by `tests/fixtures/make-pdfs.py` (ImageMagick, ocrmypdf, img2pdf, pikepdf). The tests call the real tools and are incomplete where one is missing; the CI installs them (see `.github/workflows/ci.yml`).

```bash
composer test
composer analyse
```
