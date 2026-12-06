<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * The character encoding of a plain text file (anton#715). A TXT does not say
 * which it is in; KOST takes TXT without hesitation where the encoding is
 * known and recorded. libmagic (`file --mime-encoding`) tells it, the first
 * bytes whether there is a byte order mark, and the line ends are counted.
 *
 * libmagic names 8-bit text `iso-8859-1` when it uses no byte between 0x80
 * and 0x9F and `unknown-8bit` when it does, which is what Windows-1252 does
 * with its quotes and dashes; both are read as Windows-1252, which agrees
 * with ISO-8859-1 wherever that is defined.
 */
final class TextCharacteristics
{
    public const Command = 'text_characteristics';

    /** What is measured and read as text: plain text, and CSV (anton#719). */
    public const MimeTypes = ['text/plain', 'text/csv', 'application/csv'];

    /** CSV delimiters, by name. */
    private const Delimiters = ['comma' => ',', 'semicolon' => ';', 'tab' => "\t", 'pipe' => '|'];

    /** libmagic's name → iconv's. */
    private const Iconv = [
        'us-ascii' => 'UTF-8',
        'utf-8' => 'UTF-8',
        'iso-8859-1' => 'WINDOWS-1252',
        'unknown-8bit' => 'WINDOWS-1252',
        'utf-16le' => 'UTF-16LE',
        'utf-16be' => 'UTF-16BE',
        'utf-32le' => 'UTF-32LE',
        'utf-32be' => 'UTF-32BE',
    ];

    /** Byte order marks, longest first. */
    private const Boms = [
        "\xFF\xFE\x00\x00" => 'utf-32le',
        "\x00\x00\xFE\xFF" => 'utf-32be',
        "\xEF\xBB\xBF" => 'utf-8',
        "\xFF\xFE" => 'utf-16le',
        "\xFE\xFF" => 'utf-16be',
    ];

    /** Line ends are counted in this much of the file. */
    private const Scanned = 8 << 20;

    /**
     * @return array{command: string, tool: string, version: string|null, facts: array<string, scalar|null>}
     */
    public function measure(string $path): array
    {
        $head = (string) @file_get_contents($path, false, null, 0, 4);
        $bom = null;
        foreach (self::Boms as $bytes => $name) {
            if (str_starts_with($head, $bytes)) {
                $bom = $name;
                break;
            }
        }
        $encoding = $this->encoding($path);
        $wide = str_starts_with((string) $encoding, 'utf-16') || str_starts_with((string) $encoding, 'utf-32');

        return [
            'command' => self::Command,
            'tool' => 'libmagic',
            'version' => $this->version(),
            'facts' => array_filter([
                'encoding' => $encoding,
                'bom' => $bom,
                'line_endings' => $wide ? null : self::lineEndings($path),
                ...(self::isCsv($path) ? $this->csv($path, $encoding) : []),
            ], fn (mixed $value): bool => $value !== null),
        ];
    }

    /**
     * A CSV by its content or, where libmagic calls it plain text, by its
     * extension.
     */
    private static function isCsv(string $path): bool
    {
        $mime = (string) @mime_content_type($path);

        return in_array($mime, ['text/csv', 'application/csv'], true)
            || ($mime === 'text/plain' && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'csv');
    }

    /**
     * The delimiter of a CSV and the fields of its first line: of comma,
     * semicolon, tab and pipe the one that splits the first line, quotes
     * respected, into the most fields.
     *
     * @return array{delimiter?: string, fields?: int}
     */
    private function csv(string $path, ?string $encoding): array
    {
        $text = $this->toUtf8($path, $encoding);
        if ($text === false) {
            return [];
        }
        $first = strtok($text, "\r\n");
        if ($first === false || trim($first) === '') {
            return [];
        }

        $best = null;
        $fields = 1;
        foreach (self::Delimiters as $name => $delimiter) {
            $count = count(str_getcsv($first, $delimiter, '"', ''));
            if ($count > $fields) {
                [$best, $fields] = [$name, $count];
            }
        }

        return $best === null ? ['fields' => 1] : ['delimiter' => $best, 'fields' => $fields];
    }

    /**
     * The text of a file in UTF-8: decoded from the encoding recorded for
     * it, else from the one libmagic finds now; a byte order mark goes.
     */
    public function toUtf8(string $path, ?string $encoding = null): string|false
    {
        $text = @file_get_contents($path);
        if ($text === false) {
            return false;
        }

        $from = self::Iconv[strtolower($encoding ?? (string) $this->encoding($path))] ?? null;
        if ($from === null) {
            return false;
        }

        $text = $from === 'UTF-8' ? $text : (string) mb_convert_encoding($text, 'UTF-8', $from);
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;

        return mb_check_encoding($text, 'UTF-8') ? $text : (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    /**
     * The encoding iconv names, for the access copy: the one recorded in the
     * object's characteristics, else the one libmagic finds in the file now.
     *
     * @param  array<string, mixed>|null  $characteristics  as {@see measure()} gave them, from `metadata/characteristics.json`
     */
    public function iconvName(?array $characteristics, string $path): string
    {
        $recorded = ($characteristics['command'] ?? null) === self::Command ? ($characteristics['facts']['encoding'] ?? null) : null;

        return self::Iconv[strtolower((string) ($recorded ?? $this->encoding($path)))] ?? 'UTF-8';
    }

    /**
     * libmagic's name for the encoding; null where it is not text.
     */
    private function encoding(string $path): ?string
    {
        $file = Tools::find('file');
        if ($file !== null) {
            $process = new Process([$file, '-b', '--mime-encoding', $path]);
            $process->setTimeout(60);
            try {
                $process->run();
                $encoding = strtolower(trim($process->getOutput()));
            } catch (ProcessTimedOutException) {
                $encoding = '';
            }
        } else {
            $encoding = strtolower((string) @finfo_file(finfo_open(FILEINFO_MIME_ENCODING), $path));
        }

        return $encoding === '' || $encoding === 'binary' ? null : $encoding;
    }

    /**
     * `LF`, `CRLF`, `CR`, `mixed`, or null for a single line.
     */
    private static function lineEndings(string $path): ?string
    {
        $text = (string) @file_get_contents($path, false, null, 0, self::Scanned);
        $crlf = substr_count($text, "\r\n");
        $found = array_keys(array_filter([
            'CRLF' => $crlf,
            'LF' => substr_count($text, "\n") - $crlf,
            'CR' => substr_count($text, "\r") - $crlf,
        ]));

        return match (count($found)) {
            0 => null,
            1 => $found[0],
            default => 'mixed',
        };
    }

    private function version(): ?string
    {
        $file = Tools::find('file');
        if ($file === null) {
            return null;
        }
        $process = new Process([$file, '--version']);
        $process->setTimeout(30);
        $process->run();

        return preg_match('/file-([0-9][0-9.]*)/', $process->getOutput(), $match) === 1 ? $match[1] : null;
    }
}
