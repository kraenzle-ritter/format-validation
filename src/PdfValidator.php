<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Validates PDF files. Supports two modes:
 *  - quick: structural check via `qpdf --check` (fast; no rendering).
 *           Falls back to `pdftocairo -pdf` round-trip when qpdf is absent.
 *  - deep:  always runs `pdftocairo -pdf` round-trip in addition to qpdf,
 *           catching renderer-level issues qpdf would not detect.
 */
final class PdfValidator
{
    public const MODE_QUICK = 'quick';

    public const MODE_DEEP = 'deep';

    private const DEFAULT_TIMEOUT = 60;

    /** Seconds per megabyte on top of the default for a large file (anton#869). */
    private const SECONDS_PER_MB = 1.0;

    /**
     * Errors pdftocairo reports and renders past: a broken embedded ICC
     * profile (poppler falls back to the alternate colour space) and a
     * missing optional content group list (the layers are shown, anton#692); a
     * cross-reference entry poppler reconstructs, a form dictionary without
     * its Fields array, a font not embedded with Identity encoding (anton#694 —
     * whether that font is ever visible is a risk of its own, not damage).
     *
     * Never a CCITT error: there the scan image breaks off, and that is what
     * «invalid» is for.
     */
    private const RECOVERED_PDFTOCAIRO_ERRORS = [
        '/\bICC/',
        '/optional content group list/i',
        '/xref num \d+ not found but needed, try to reconstruct/i',
        '/Invalid XRef entry/i',
        "/Can't get Fields array/i",
        '/non-embedded font using identity encoding/i',
    ];

    /**
     * JPEG 2000 errors poppler raises on some codestreams that other
     * renderers open (anton#694): a second opinion from MuPDF decides.
     */
    private const JPX_ERRORS = [
        '/\bJPX\b/',
        '/Expected a SOC marker/i',
    ];

    /** The note on a JPX failure MuPDF renders past. */
    public const JPX_POPPLER_ONLY = 'JPX: poppler only, MuPDF renders';

    /**
     * The wait for checking this file: the default, and a second per
     * megabyte on top (anton#869). On a server with one CPU qpdf --check took 75 s for a
     * valid web version of 70 MB and 94 s for its master of 123 MB; a fixed
     * 60 s threw the finished web version away and its five minutes of
     * Ghostscript with it, every night.
     */
    public static function timeoutFor(string $path): float
    {
        $bytes = is_file($path) ? (int) @filesize($path) : 0;

        return (float) self::DEFAULT_TIMEOUT + round($bytes / 1048576 * self::SECONDS_PER_MB);
    }

    public static function validate(
        string $path,
        string $mode = self::MODE_QUICK,
        float $timeout = self::DEFAULT_TIMEOUT,
    ): PdfValidationResult {
        if (! is_file($path)) {
            return PdfValidationResult::failed('none', ['File not found: '.$path]);
        }

        if (filesize($path) === 0) {
            return PdfValidationResult::failed('none', ['File is empty (0 bytes)']);
        }

        if (! self::isPdfMime($path)) {
            return PdfValidationResult::failed('none', ['Not a PDF (mime type mismatch)']);
        }

        $qpdf = Tools::find('qpdf');
        $pdftocairo = Tools::find('pdftocairo');

        if ($qpdf === null && $pdftocairo === null) {
            return PdfValidationResult::failed('none', [
                'No PDF validator binary found (need qpdf or pdftocairo)',
            ]);
        }

        if ($qpdf !== null) {
            $result = self::runQpdf($qpdf, $path, $timeout);

            if ($mode === self::MODE_QUICK || ! $result->passed) {
                return $result;
            }

            if ($pdftocairo !== null) {
                $deep = self::runPdftocairo($pdftocairo, $path, $timeout);
                if (! $deep->passed) {
                    return $deep;
                }

                return new PdfValidationResult(
                    passed: true,
                    tool: 'qpdf+pdftocairo',
                    warnings: array_merge($result->warnings, $deep->warnings),
                    pageCount: $result->pageCount,
                    exitCode: 0,
                );
            }

            return $result;
        }

        return self::runPdftocairo($pdftocairo, $path, $timeout);
    }

    public static function isAvailable(): bool
    {
        return Tools::find('qpdf') !== null
            || Tools::find('pdftocairo') !== null;
    }

    private static function runQpdf(string $binary, string $path, float $timeout): PdfValidationResult
    {
        $process = new Process([$binary, '--check', $path]);
        $process->setTimeout($timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return PdfValidationResult::failed(
                tool: 'qpdf',
                errors: ["qpdf --check exceeded timeout of {$timeout}s"],
                exitCode: -1,
            );
        }

        $exit = $process->getExitCode() ?? -1;
        $stdout = trim($process->getOutput());
        $stderr = trim($process->getErrorOutput());

        return self::interpretQpdfOutput($exit, $stdout, $stderr);
    }

    /**
     * Interpret a qpdf --check invocation outcome.
     *
     * qpdf --check exit codes (per qpdf docs):
     *   0 = no errors or warnings
     *   2 = errors (file is damaged in a way qpdf considers fatal)
     *   3 = warnings only (qpdf could recover; file *may* still be readable)
     *
     * Exit 3 is unreliable across qpdf versions: qpdf 11 can return 3 for files
     * that qpdf 12 returns 2 for (same file, same damage). To stay portable we
     * also scan for a fatal verdict line of the form "qpdf: <file>: <message>"
     * (e.g. "unable to find page tree", "root of pages tree has no /Kids array").
     * The benign success line "qpdf: operation succeeded with warnings" lacks the
     * "<file>:" segment so it is not matched. See anton#138.
     *
     * @internal exposed for unit tests; production code should call validate()
     */
    public static function interpretQpdfOutput(int $exit, string $stdout, string $stderr): PdfValidationResult
    {
        $pageCount = self::parseQpdfPageCount($stdout);

        if ($exit === 0) {
            return PdfValidationResult::ok('qpdf', $pageCount);
        }

        $combined = $stdout."\n".$stderr;
        $hasFatalVerdict = preg_match('/^qpdf:\s+\S+:\s+\S/m', $combined) === 1;

        if ($exit === 3 && ! $hasFatalVerdict) {
            return PdfValidationResult::ok(
                tool: 'qpdf',
                pageCount: $pageCount,
                warnings: self::extractQpdfDiagnostics($stdout, $stderr),
            );
        }

        return PdfValidationResult::failed(
            tool: 'qpdf',
            errors: self::extractQpdfDiagnostics($stdout, $stderr),
            exitCode: $exit,
        );
    }

    /**
     * Pull only diagnostic lines (WARNING / error / qpdf:) out of qpdf's output.
     * Drops header noise like "checking <path>", "PDF Version", "File is not
     * encrypted", "File is linearized" so logs and event payloads stay focused.
     *
     * @return array<int, string>
     */
    private static function extractQpdfDiagnostics(string $stdout, string $stderr): array
    {
        $combined = trim($stdout."\n".$stderr);
        if ($combined === '') {
            return [];
        }

        $diagnostic = array_filter(
            preg_split('/\r?\n/', $combined) ?: [],
            fn (string $line): bool => preg_match(
                '/^(WARNING:|qpdf:|.*[Ee]rror)/',
                trim($line)
            ) === 1
        );

        if (empty($diagnostic)) {
            return self::splitLines($combined);
        }

        return self::splitLines(implode("\n", $diagnostic));
    }

    private static function runPdftocairo(string $binary, string $path, float $timeout): PdfValidationResult
    {
        $process = new Process([$binary, '-pdf', $path, '-']);
        $process->setTimeout($timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return PdfValidationResult::failed(
                tool: 'pdftocairo',
                errors: ["pdftocairo round-trip exceeded timeout of {$timeout}s"],
                exitCode: -1,
            );
        }

        $exit = $process->getExitCode() ?? -1;

        return self::secondOpinionOnJpx(self::interpretPdftocairoOutput($exit, $process->getErrorOutput()), $exit, $process->getErrorOutput(), $path, $timeout);
    }

    /**
     * Map pdftocairo's exit code and stderr to a result.
     *
     * poppler reports on stderr what it recovered from and still exits 0. Only
     * what it could not get past makes the file invalid (anton#692): an exit other
     * than 0, or an error line that is not one poppler is known to render past.
     * «Syntax Warning» lines and those recovered errors are warnings — in the
     * first nightly run they were 665 of 670 findings (broken ICC profiles,
     * missing optional content group lists), every one of the PDFs rendering
     * normally, and the five real defects disappeared among them.
     *
     * @internal exposed for unit tests; production code should call validate()
     */
    public static function interpretPdftocairoOutput(int $exit, string $stderr): PdfValidationResult
    {
        $lines = self::uniqueLines($stderr);
        $errors = array_values(array_filter($lines, fn (string $line): bool => self::isPdftocairoError($line)));
        $warnings = array_values(array_diff($lines, $errors));

        if ($exit !== 0 || $errors !== []) {
            return PdfValidationResult::failed('pdftocairo', self::capLines($errors), self::capLines($warnings), exitCode: $exit);
        }

        return PdfValidationResult::ok('pdftocairo', warnings: self::capLines($warnings));
    }

    /**
     * A pdftocairo failure that consists of JPEG 2000 errors alone goes to
     * MuPDF (`mutool draw`). If MuPDF renders the whole document without an
     * error, it is a warning that only poppler failed; if MuPDF fails too, or
     * is not there, the file stays invalid — a real JPX defect looks the same
     * to poppler (anton#694).
     *
     * @internal exposed for unit tests; production code should call validate()
     */
    public static function secondOpinionOnJpx(PdfValidationResult $deep, int $exit, string $stderr, string $path, float $timeout): PdfValidationResult
    {
        if ($deep->passed || $exit !== 0) {
            return $deep;
        }

        // All of stderr, not the eight lines kept for the event: with 200
        // codestreams the one other error may be among the suppressed.
        $errors = array_filter(self::uniqueLines($stderr), fn (string $line): bool => self::isPdftocairoError($line));
        if ($errors === [] || array_filter($errors, fn (string $line): bool => ! self::matchesAny($line, self::JPX_ERRORS)) !== []) {
            return $deep;
        }

        $mutool = self::mutool();
        if ($mutool === null) {
            return $deep;
        }

        $process = new Process([$mutool, 'draw', '-o', '/dev/null', $path]);
        $process->setTimeout($timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return $deep;
        }

        $mupdfErrors = array_filter(self::uniqueLines($process->getErrorOutput()), fn (string $line): bool => str_starts_with(strtolower($line), 'error'));
        if ($process->getExitCode() !== 0 || $mupdfErrors !== []) {
            return $deep;
        }

        return PdfValidationResult::ok('pdftocairo', warnings: self::capLines([...$deep->errors, ...$deep->warnings, self::JPX_POPPLER_ONLY]));
    }

    /** MuPDF's `mutool`, where it is there. */
    private static function mutool(): ?string
    {
        return Tools::find('mutool');
    }

    /**
     * @param  list<string>  $patterns
     */
    private static function matchesAny(string $line, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $line) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * An error line, unless it is a «Syntax Warning» or one of the errors
     * poppler renders past.
     */
    private static function isPdftocairoError(string $line): bool
    {
        if (stripos($line, 'error') === false || str_starts_with($line, 'Syntax Warning')) {
            return false;
        }

        return ! self::matchesAny($line, self::RECOVERED_PDFTOCAIRO_ERRORS);
    }

    private static function isPdfMime(string $path): bool
    {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            return false;
        }
        $mime = finfo_file($finfo, $path);

        return $mime === 'application/pdf';
    }

    private static function parseQpdfPageCount(string $output): ?int
    {
        if (preg_match('/File is not encrypted.*?\n.*?(\d+) pages/is', $output, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/(\d+) pages/i', $output, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * Split stderr into trimmed unique lines, capped to keep logs readable.
     * pdftocairo in particular spams the same error across every page.
     *
     * @return array<int, string>
     */
    private static function splitLines(string $text, int $maxLines = 8): array
    {
        return self::capLines(self::uniqueLines($text), $maxLines);
    }

    /**
     * @return list<string>
     */
    private static function uniqueLines(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }

        $lines = array_filter(
            array_map('trim', preg_split('/\r?\n/', $text) ?: []),
            fn (string $line): bool => $line !== '',
        );

        return array_values(array_unique($lines));
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private static function capLines(array $lines, int $maxLines = 8): array
    {
        if (count($lines) > $maxLines) {
            $remaining = count($lines) - $maxLines;
            $lines = array_slice($lines, 0, $maxLines);
            $lines[] = "... ({$remaining} more unique line(s) suppressed)";
        }

        return $lines;
    }
}
