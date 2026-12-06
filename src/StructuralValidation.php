<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use XMLReader;
use ZipArchive;

/**
 * Text, office documents and packages (anton#795, NDSA Cn-2.1): formats no
 * decoder of their own reads, checked by their structure.
 *
 * - **Text:** readable in the encoding libmagic measures ({@see TextCharacteristics});
 *   a CSV with as many fields in every record as in the first; XML well
 *   formed; JSON parsable. Bytes the encoding does not read and records of
 *   another length are warnings — the text is there. XML or JSON that does
 *   not parse is invalid: a parser cannot read it. An XML Schema is not
 *   checked: a medium is stored alone, and a schema on the web is not
 *   fetched.
 * - **OOXML and ODF** (DOCX, XLSX, PPTX, ODT, ODS, ODP): a sound ZIP, the
 *   parts the format requires (`[Content_Types].xml` and the main part the
 *   package relationships name; `mimetype`, `content.xml`, the manifest),
 *   those parts well formed; the deep check reads every entry, which tests
 *   its checksum.
 * - **Older binary formats** (DOC, XLS, PPT): LibreOffice opens and saves
 *   them, as for the access copy; nothing else reads their structure.
 * - **Packages kept as a file** (ZIP, TAR, GZ): the archive's own checksums,
 *   tested without unpacking (`unzip -t`, `gzip -t`, `tar -t`).
 *
 * Each check returns the verdict the caller turns into a `format-validation`
 * outcome: `valid` true or false, or null for «not validated» with a reason.
 */
final class StructuralValidation
{
    /** OOXML and ODF, by the MIME type finfo gives them. */
    public const OpenOfficeTypes = [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation',
    ];

    /**
     * The binary formats before OOXML, and the OLE2 container they are in:
     * libmagic names a damaged DOC only by that.
     */
    public const LegacyOfficeTypes = ['application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint', 'application/x-ole-storage', 'application/CDFV2', 'application/CDFV2-corrupt'];

    public const TextTypes = ['text/plain', 'text/csv', 'application/csv', 'text/xml', 'application/xml', 'application/json'];

    public const PackageTypes = ['application/zip', 'application/x-tar', 'application/gzip', 'application/x-gzip'];

    /** What is read into memory at once; a larger part or text is not parsed whole. */
    private const InMemory = 64 << 20;

    /** Records of another length named in a warning. */
    private const Named = 5;

    /** Bytes Windows-1252 leaves undefined. */
    private const Undefined1252 = "\x81\x8D\x8F\x90\x9D";

    /** LibreOffice saves a legacy document as its ODF counterpart, by type or, in a bare OLE2 container, by extension. */
    private const OdfOf = [
        'application/msword' => 'odt', 'application/vnd.ms-excel' => 'ods', 'application/vnd.ms-powerpoint' => 'odp',
        'doc' => 'odt', 'dot' => 'odt', 'xls' => 'ods', 'xlt' => 'ods', 'ppt' => 'odp', 'pps' => 'odp', 'pot' => 'odp',
    ];

    /**
     * The import filters a legacy Office file must load with, tried in
     * order, by the format it is saved as (5.12.2026). Left to
     * detect the type, LibreOffice 26.8 reads a DOC or XLS it cannot load as
     * plain text and saves that, so a damaged file passed. The filters also
     * read the templates (DOT, XLT, POT, PPS).
     *
     * @var array<string, list<string>>
     */
    private const ImportFiltersOf = [
        'odt' => ['MS Word 97', 'MS Word 95', 'MS WinWord 6.0', 'MS WinWord 5'],
        'ods' => ['MS Excel 97', 'MS Excel 95', 'MS Excel 5.0/95'],
        'odp' => ['MS PowerPoint 97'],
    ];

    public function __construct(
        private readonly TextCharacteristics $text = new TextCharacteristics,
    ) {}

    /**
     * The group of a MIME type this class checks, or null.
     */
    public static function group(?string $mime): ?string
    {
        return match (true) {
            in_array($mime, self::TextTypes, true) => 'text',
            in_array($mime, [...self::OpenOfficeTypes, ...self::LegacyOfficeTypes], true) => 'office',
            in_array($mime, self::PackageTypes, true) => 'package',
            default => null,
        };
    }

    /**
     * @param  string  $mime  by content ({@see FormatValidation::mimeOf()})
     * @param  string  $extension  of the file as it is stored: libmagic calls CSV and XML without a declaration plain text
     * @return array{valid: bool|null, tool: string, version?: string|null, errors?: list<string>, warnings?: list<string>, reason?: string}
     */
    public function validate(string $path, string $mime, string $extension, string $depth, int $timeout): array
    {
        $extension = strtolower($extension);

        return match (true) {
            in_array($mime, self::OpenOfficeTypes, true) => $this->openOffice($path, $mime, $depth),
            in_array($mime, self::LegacyOfficeTypes, true) => $this->legacyOffice($path, $mime, $extension, $timeout),
            in_array($mime, self::PackageTypes, true) => $this->package($path, $mime, $extension, $timeout),
            in_array($mime, ['text/xml', 'application/xml'], true) || ($mime === 'text/plain' && $extension === 'xml') => $this->xml($path),
            $mime === 'application/json' || ($mime === 'text/plain' && $extension === 'json') => $this->json($path),
            default => $this->plainText($path),
        };
    }

    /**
     * Readable in the measured encoding; for a CSV, every record as long as
     * the first.
     *
     * @return array{valid: bool, tool: string, version: string|null, warnings: list<string>}
     */
    private function plainText(string $path): array
    {
        $measured = $this->text->measure($path);
        $facts = $measured['facts'];
        $encoding = strtolower((string) ($facts['encoding'] ?? ''));
        $warnings = [];

        $unreadable = $this->unreadableIn($path, $encoding);
        if ($unreadable !== null) {
            $warnings[] = $unreadable;
        }

        if (isset($facts['delimiter'])) {
            $uneven = $this->unevenRecords($path, (string) $facts['delimiter'], $encoding);
            if ($uneven !== null) {
                $warnings[] = $uneven;
            }
        }

        return ['valid' => true, 'tool' => 'libmagic', 'version' => $measured['version'], 'warnings' => $warnings];
    }

    /**
     * What the encoding does not read, or null. UTF-8 is checked in slices
     * through the whole file; UTF-16 and UTF-32 whole, up to the memory
     * limit; Windows-1252 by the five bytes it leaves undefined.
     */
    private function unreadableIn(string $path, string $encoding): ?string
    {
        return match (true) {
            $encoding === '' => 'no text encoding recognised',
            in_array($encoding, ['us-ascii', 'utf-8'], true) => $this->invalidUtf8($path),
            in_array($encoding, ['iso-8859-1', 'unknown-8bit'], true) => $this->undefined1252($path),
            in_array($encoding, ['utf-16le', 'utf-16be', 'utf-32le', 'utf-32be'], true) => filesize($path) <= self::InMemory && ! mb_check_encoding((string) file_get_contents($path), strtoupper($encoding))
                ? "not readable throughout as {$encoding}"
                : null,
            default => "encoding {$encoding} is not one the archive reads",
        };
    }

    private function invalidUtf8(string $path): ?string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return 'not readable';
        }

        $carry = '';
        $offset = 0;
        while (! feof($handle)) {
            $chunk = $carry.(string) fread($handle, 1 << 20);
            // A character cut by the slice goes on to the next one.
            $cut = self::incompleteTail($chunk);
            $carry = $cut > 0 && ! feof($handle) ? substr($chunk, -$cut) : '';
            $whole = $carry === '' ? $chunk : substr($chunk, 0, -$cut);

            if (! mb_check_encoding($whole, 'UTF-8')) {
                fclose($handle);

                return 'bytes that are not UTF-8 after byte '.number_format($offset, 0, '.', "'");
            }
            $offset += strlen($whole);
        }
        fclose($handle);

        return null;
    }

    /**
     * How many bytes at the end begin a UTF-8 character the chunk does not
     * finish.
     */
    private static function incompleteTail(string $chunk): int
    {
        $length = strlen($chunk);
        for ($back = 1; $back <= min(3, $length); $back++) {
            $byte = ord($chunk[$length - $back]);
            if (($byte & 0xC0) !== 0x80) {
                $needed = match (true) {
                    ($byte & 0xE0) === 0xC0 => 2,
                    ($byte & 0xF0) === 0xE0 => 3,
                    ($byte & 0xF8) === 0xF0 => 4,
                    default => 1,
                };

                return $needed > $back ? $back : 0;
            }
        }

        return 0;
    }

    private function undefined1252(string $path): ?string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return 'not readable';
        }

        $offset = 0;
        while (! feof($handle)) {
            $chunk = (string) fread($handle, 1 << 20);
            $at = strcspn($chunk, self::Undefined1252);
            if ($at < strlen($chunk)) {
                fclose($handle);

                return 'byte 0x'.strtoupper(bin2hex($chunk[$at])).' at '.number_format($offset + $at, 0, '.', "'").' is not defined in Windows-1252';
            }
            $offset += strlen($chunk);
        }
        fclose($handle);

        return null;
    }

    /**
     * Records with another number of fields than the first, or null. Quoted
     * fields may span lines; blank lines are no records.
     */
    private function unevenRecords(string $path, string $delimiterName, string $encoding): ?string
    {
        $delimiter = ['comma' => ',', 'semicolon' => ';', 'tab' => "\t", 'pipe' => '|'][$delimiterName] ?? null;
        if ($delimiter === null) {
            return null;
        }

        // Delimiters and quotes are ASCII, so UTF-8 and the 8-bit encodings
        // are read as they are; UTF-16 and UTF-32 are decoded first.
        if (str_starts_with($encoding, 'utf-16') || str_starts_with($encoding, 'utf-32')) {
            if (filesize($path) > self::InMemory) {
                return null;
            }
            $handle = fopen('php://temp', 'w+b');
            fwrite($handle, (string) $this->text->toUtf8($path, $encoding));
            rewind($handle);
        } else {
            $handle = @fopen($path, 'rb');
        }
        if ($handle === false) {
            return null;
        }

        $expected = null;
        $record = 0;
        $uneven = [];
        $count = 0;
        while (($fields = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            if ($fields === [null]) {
                continue;
            }
            $record++;
            $expected ??= count($fields);
            if (count($fields) !== $expected) {
                $count++;
                if (count($uneven) < self::Named) {
                    $uneven[] = $record.' ('.count($fields).')';
                }
            }
        }
        fclose($handle);

        return $count === 0 ? null : "{$count} of {$record} records do not have the {$expected} fields of the first: ".implode(', ', $uneven).($count > self::Named ? ', …' : '');
    }

    /**
     * Well formed, read as a stream. No DTD is loaded and no entity
     * expanded, and nothing is fetched from the network.
     *
     * @return array{valid: bool, tool: string, version: string, errors: list<string>}
     */
    private function xml(string $path): array
    {
        $errors = self::xmlErrors(fn (XMLReader $reader): bool => $reader->open($path, null, LIBXML_NONET));

        return ['valid' => $errors === [], 'tool' => 'libxml', 'version' => LIBXML_DOTTED_VERSION, 'errors' => $errors];
    }

    /**
     * @param  callable(XMLReader): bool  $open
     * @return list<string>
     */
    private static function xmlErrors(callable $open): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $reader = new XMLReader;
        $errors = [];
        if (! $open($reader)) {
            $errors[] = 'could not be opened';
        } else {
            while (@$reader->read()) {
                // Only the well-formedness is asked for.
            }
            $reader->close();
        }

        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR && count($errors) < 20) {
                $errors[] = 'line '.$error->line.': '.trim($error->message);
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $errors;
    }

    /**
     * @return array{valid: bool|null, tool: string, version: string, errors?: list<string>, reason?: string}
     */
    private function json(string $path): array
    {
        if (filesize($path) > self::InMemory) {
            return ['valid' => null, 'tool' => 'php-json', 'version' => PHP_VERSION, 'reason' => 'larger than '.(self::InMemory >> 20).' MB'];
        }

        $text = (string) file_get_contents($path);
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;

        return json_validate($text)
            ? ['valid' => true, 'tool' => 'php-json', 'version' => PHP_VERSION]
            : ['valid' => false, 'tool' => 'php-json', 'version' => PHP_VERSION, 'errors' => [json_last_error_msg()]];
    }

    /**
     * OOXML or ODF: a sound ZIP holding the parts the format requires, and
     * those parts well formed. The deep check reads every entry, which tests
     * its checksum.
     *
     * @return array{valid: bool, tool: string, version: string, errors?: list<string>, warnings?: list<string>}
     */
    private function openOffice(string $path, string $mime, string $depth): array
    {
        $tool = ['tool' => 'php-zip', 'version' => ZipArchive::LIBZIP_VERSION];
        $zip = new ZipArchive;
        $opened = $zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY);
        if ($opened !== true) {
            return ['valid' => false, ...$tool, 'errors' => [self::zipError($opened)]];
        }

        $errors = [];
        $warnings = [];
        $required = str_contains($mime, 'opendocument') ? $this->odfParts($zip, $mime, $errors, $warnings) : $this->ooxmlParts($zip, $errors);

        foreach ($required as $name) {
            $errors = [...$errors, ...$this->partErrors($zip, $name)];
        }

        if ($depth === FormatValidation::DEEP) {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat !== false && $stat['size'] <= self::InMemory && ! in_array($stat['name'], $required, true) && $zip->getFromIndex($index) === false) {
                    $errors[] = "{$stat['name']}: cannot be read (checksum)";
                }
            }
        }
        $zip->close();

        return ['valid' => $errors === [], ...$tool, 'errors' => array_slice($errors, 0, 20), 'warnings' => $warnings];
    }

    /**
     * `[Content_Types].xml`, the package relationships, and the main part
     * they name.
     *
     * @param  list<string>  $errors
     * @return list<string> the parts that are there and are read
     */
    private function ooxmlParts(ZipArchive $zip, array &$errors): array
    {
        $parts = [];
        foreach (['[Content_Types].xml', '_rels/.rels'] as $name) {
            if ($zip->locateName($name) === false) {
                $errors[] = "{$name} is missing";
            } else {
                $parts[] = $name;
            }
        }

        $rels = in_array('_rels/.rels', $parts, true) ? $zip->getFromName('_rels/.rels') : false;
        if ($rels === false) {
            return $parts;
        }

        $main = preg_match('~<Relationship\b[^>]*Type="[^"]*/officeDocument"[^>]*>~', $rels, $relationship) === 1
            && preg_match('~\bTarget="/?([^"]+)"~', $relationship[0], $target) === 1
                ? $target[1]
                : null;
        if ($main === null) {
            $errors[] = '_rels/.rels names no main document';
        } elseif ($zip->locateName($main) === false) {
            $errors[] = "{$main} (the main document) is missing";
        } else {
            $parts[] = $main;
        }

        return $parts;
    }

    /**
     * `mimetype` with the format's type, `content.xml`, the manifest. The
     * specification puts `mimetype` first and uncompressed; otherwise is a
     * warning, many readers find it anyway.
     *
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     * @return list<string> the XML parts that are there and are read
     */
    private function odfParts(ZipArchive $zip, string $mime, array &$errors, array &$warnings): array
    {
        $declared = $zip->getFromName('mimetype');
        if ($declared === false) {
            $errors[] = 'mimetype is missing';
        } else {
            if (trim($declared) !== $mime) {
                $errors[] = 'mimetype says '.trim($declared);
            }
            $first = $zip->statIndex(0);
            if ($first === false || $first['name'] !== 'mimetype' || $first['comp_method'] !== ZipArchive::CM_STORE) {
                $warnings[] = 'mimetype is not the first, uncompressed entry';
            }
        }

        $parts = [];
        foreach (['content.xml', 'META-INF/manifest.xml'] as $name) {
            if ($zip->locateName($name) === false) {
                $errors[] = "{$name} is missing";
            } else {
                $parts[] = $name;
            }
        }

        return $parts;
    }

    /**
     * @return list<string>
     */
    private function partErrors(ZipArchive $zip, string $name): array
    {
        $stat = $zip->statName($name);
        if ($stat !== false && $stat['size'] > self::InMemory) {
            return [];
        }

        $content = $zip->getFromName($name);
        if ($content === false) {
            return ["{$name}: cannot be read (checksum)"];
        }
        if (! str_ends_with($name, '.xml') && ! str_ends_with($name, '.rels')) {
            return [];
        }

        return array_map(fn (string $error): string => "{$name}: {$error}", self::xmlErrors(fn (XMLReader $reader): bool => $reader->XML($content, null, LIBXML_NONET)));
    }

    /**
     * DOC, XLS, PPT: saved by LibreOffice as their ODF counterpart, with a
     * profile of their own, as for the access copy. A file LibreOffice
     * cannot load gives nothing. An OLE2 container that is none of the three
     * (Outlook's MSG, a Thumbs.db) is not validated.
     *
     * @return array{valid: bool|null, tool: string, version?: string|null, errors?: list<string>, reason?: string}
     */
    private function legacyOffice(string $path, string $mime, string $extension, int $timeout): array
    {
        $target = self::OdfOf[$mime] ?? self::OdfOf[$extension] ?? null;
        if ($target === null) {
            return ['valid' => null, 'tool' => 'libreoffice', 'reason' => 'an OLE2 file that is not DOC, XLS or PPT'];
        }

        $binary = self::binary('soffice');
        if ($binary === null) {
            return ['valid' => null, 'tool' => 'libreoffice', 'reason' => 'not installed'];
        }
        if (! str_starts_with((string) @file_get_contents($path, false, null, 0, 8), "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            return ['valid' => false, 'tool' => 'libreoffice', 'errors' => ['not an OLE2 compound file (signature missing)']];
        }

        $valid = false;
        foreach (self::ImportFiltersOf[$target] as $filter) {
            $valid = $this->savesWithLibreOffice($binary, $path, $target, $filter, $timeout);
            if ($valid !== false) {
                break;
            }
        }

        return match ($valid) {
            null => ['valid' => null, 'tool' => 'libreoffice', 'reason' => 'exceeded '.min($timeout, 300).'s'],
            true => ['valid' => true, 'tool' => 'libreoffice'],
            false => ['valid' => false, 'tool' => 'libreoffice', 'errors' => ['LibreOffice could not open it']],
        };
    }

    /**
     * Whether LibreOffice saves the file as `$target`, read with `$filter`;
     * null on timeout.
     */
    private function savesWithLibreOffice(string $binary, string $path, string $target, string $filter, int $timeout): ?bool
    {
        $work = sys_get_temp_dir().'/lotte-validate-'.bin2hex(random_bytes(6));
        @mkdir($work.'/out', 0775, true);
        $process = new Process([$binary, '--headless', '--norestore', '-env:UserInstallation=file://'.$work.'/profile', '--infilter='.$filter, '--convert-to', $target, '--outdir', $work.'/out', $path]);
        $process->setTimeout(max(1, min($timeout, 300)));

        try {
            $process->run();
            $saved = glob($work.'/out/*') ?: [];

            return $saved !== [] && (int) filesize($saved[0]) > 0;
        } catch (ProcessTimedOutException) {
            return null;
        } finally {
            self::removeDirectory($work);
        }
    }

    /**
     * The archive's checksums, tested without unpacking. Encrypted ZIP
     * entries are not tested: the password is not known.
     *
     * @return array{valid: bool|null, tool: string, errors?: list<string>, warnings?: list<string>, reason?: string}
     */
    private function package(string $path, string $mime, string $extension, int $timeout): array
    {
        if ($mime === 'application/zip') {
            $zip = new ZipArchive;
            $opened = $zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY);
            if ($opened !== true) {
                return ['valid' => false, 'tool' => 'unzip', 'errors' => [self::zipError($opened)]];
            }
            $encrypted = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                $encrypted += $stat !== false && $stat['encryption_method'] !== ZipArchive::EM_NONE ? 1 : 0;
            }
            $zip->close();
            if ($encrypted > 0) {
                return ['valid' => true, 'tool' => 'php-zip', 'warnings' => ["{$encrypted} encrypted entries, their checksums not tested"]];
            }

            return $this->tool('unzip', ['-tqq', $path], $timeout);
        }

        if ($mime === 'application/x-tar') {
            return $this->tool('tar', ['-tf', $path], $timeout);
        }

        $gzip = $this->tool('gzip', ['-t', $path], $timeout);
        if ($gzip['valid'] !== true || ! in_array($extension, ['tgz', 'tar.gz'], true) && ! str_ends_with(strtolower($path), '.tar.gz')) {
            return $gzip;
        }

        return $this->tool('tar', ['-tzf', $path], $timeout);
    }

    /**
     * @param  list<string>  $arguments
     * @return array{valid: bool|null, tool: string, errors?: list<string>, reason?: string}
     */
    private function tool(string $name, array $arguments, int $timeout): array
    {
        $binary = self::binary($name);
        if ($binary === null) {
            return ['valid' => null, 'tool' => $name, 'reason' => 'not installed'];
        }

        $process = new Process([$binary, ...$arguments]);
        $process->setTimeout(max(1, $timeout));

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return ['valid' => null, 'tool' => $name, 'reason' => "exceeded {$timeout}s"];
        }

        if ($process->getExitCode() === 0) {
            return ['valid' => true, 'tool' => $name];
        }

        $lines = array_values(array_filter(array_map('trim', explode("\n", $process->getErrorOutput().$process->getOutput())), fn (string $line): bool => $line !== ''));

        return ['valid' => false, 'tool' => $name, 'errors' => array_slice($lines === [] ? ['exited with '.$process->getExitCode()] : $lines, 0, 20)];
    }

    private static function binary(string $name): ?string
    {
        return Tools::find($name);
    }

    private static function zipError(int $code): string
    {
        return match ($code) {
            ZipArchive::ER_NOZIP => 'not a ZIP archive',
            ZipArchive::ER_INCONS => 'ZIP archive inconsistent',
            ZipArchive::ER_CRC => 'ZIP checksum wrong',
            ZipArchive::ER_READ, ZipArchive::ER_SEEK => 'ZIP archive cannot be read (cut off?)',
            default => "ZIP archive cannot be opened (libzip error {$code})",
        };
    }

    /** Remove a working directory and everything in it. */
    private static function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            /** @var \SplFileInfo $entry */
            $entry->isDir() && ! $entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($directory);
    }
}
