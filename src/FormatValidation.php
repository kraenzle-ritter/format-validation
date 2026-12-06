<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Is the file what it says it is, and is it intact (anton#674, NDSA Cn-2.1)?
 * Every check returns its outcome; recording it, and refusing a file at
 * ingest, is the caller's work.
 *
 * - **Validation** with the tool of the format group, judged by the content
 *   (finfo), not the name: PDF with qpdf (deep: plus pdftocairo), and veraPDF
 *   when the file claims to be PDF/A; TIFF with tiffinfo (deep: `-D`, every
 *   strip decoded); other images, HEIC and camera raw with ImageMagick,
 *   which decodes every pixel; audio and video with ffprobe (deep: a full
 *   ffmpeg decode). One outcome per check: `ok` valid, `failed` invalid,
 *   `info` not validated — the tool is missing or timed out, which is never
 *   «valid».
 * - **Consistency** of extension, MIME type and PUID. A contradiction is an
 *   outcome with status `info` — a warning, not a refusal.
 *
 * - **Text, office documents and packages** by their structure
 *   ({@see StructuralValidation}, anton#795): text in its encoding, CSV, XML and
 *   JSON; OOXML and ODF as the ZIP they are, DOC, XLS and PPT with
 *   LibreOffice; ZIP, TAR and GZ by their own checksums.
 *
 * Formats without a validator (RTF, HTML, 7-Zip, …) get no outcome.
 *
 * Tools are found by {@see Tools}; the timeouts are the constructor's.
 */
final class FormatValidation
{
    /**
     * Messages from libjpeg's table (jerror.h) that mean lost image data (anton#847).
     *
     * @var list<string>
     */
    private const JPEG_DAMAGE = [
        'Premature end of JPEG file',
        'premature end of data segment',
        'bad Huffman code',
        'bad arithmetic code',
        'instead of RST',
        'Invalid SOS parameters',
        'Inconsistent progression sequence',
    ];

    /** The statuses of an outcome. */
    public const STATUS_OK = 'ok';

    public const STATUS_FAILED = 'failed';

    public const STATUS_INFO = 'info';

    public const QUICK = 'quick';

    public const DEEP = 'deep';

    /** PRONOM ids of PDF/A, 1a to 4f. */
    private const PdfaPuids = ['fmt/95', 'fmt/354', 'fmt/476', 'fmt/477', 'fmt/478', 'fmt/479', 'fmt/480', 'fmt/481', 'fmt/1910', 'fmt/1911', 'fmt/1912'];

    /** Images ImageMagick decodes, besides TIFF and camera raw. */
    private const ImageTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/jp2', 'image/jpx', 'image/bmp', 'image/x-ms-bmp', 'image/heic', 'image/heif'];

    /** Content types that say nothing about what a file is. */
    private const Undecided = ['application/octet-stream', 'application/zip', 'inode/x-empty', 'application/x-empty'];

    /** @var array<string, string|null> */
    private array $versions = [];

    /**
     * @param  int  $timeout  seconds per tool call in a quick check (at ingest)
     * @param  int  $deepTimeout  seconds per tool call in a deep check
     */
    public function __construct(
        private readonly int $timeout = 120,
        private readonly int $deepTimeout = 3600,
        private readonly LoggerInterface $logger = new NullLogger,
        private readonly PdfCharacteristics $pdfCharacteristics = new PdfCharacteristics,
        private readonly AvCharacteristics $avCharacteristics = new AvCharacteristics,
        private readonly StructuralValidation $structuralValidation = new StructuralValidation,
    ) {}

    /** Seconds a tool may take per call at this depth. */
    public function timeout(string $depth): int
    {
        return $depth === self::DEEP ? $this->deepTimeout : $this->timeout;
    }

    /**
     * The format group of a file, by its content; null when there is no
     * validator for it.
     */
    public static function group(?string $mime): ?string
    {
        return match (true) {
            $mime === 'application/pdf' => 'pdf',
            $mime === 'image/tiff' => 'tiff',
            in_array($mime, self::ImageTypes, true) => 'image',
            CameraRaw::isRaw($mime) => 'raw',
            AvFormats::collection($mime) !== null => 'av',
            default => StructuralValidation::group($mime),
        };
    }

    /**
     * The MIME types a holding-wide run looks at.
     *
     * @return array{exact: list<string>, prefixes: list<string>}
     */
    public static function validatedMimeTypes(): array
    {
        return [
            'exact' => [
                'application/pdf', 'image/tiff', ...self::ImageTypes, ...CameraRaw::mimeTypes(), ...AvFormats::VideoOutsideVideo,
                ...StructuralValidation::TextTypes, ...StructuralValidation::OpenOfficeTypes, ...StructuralValidation::LegacyOfficeTypes, ...StructuralValidation::PackageTypes,
            ],
            'prefixes' => ['video/', 'audio/'],
        ];
    }

    /**
     * @param  string|null  $extension  of the file as it is stored, when the path does not carry it
     * @return array{status: string, details: array<string, mixed>}|null null when there is no validator for the format
     */
    public function validate(string $path, string $depth = self::QUICK, ?string $puid = null, ?string $extension = null): ?array
    {
        $mime = self::mimeOf($path, $extension);
        $group = self::group($mime);
        if ($group === null) {
            return null;
        }

        $timeout = $this->timeout($depth);

        $outcome = match ($group) {
            'pdf' => $this->pdf($path, $depth, $timeout, $puid),
            'tiff' => $this->libtiff($path, $depth, $timeout),
            'image', 'raw' => $this->imageMagick($path, $timeout),
            'text', 'office', 'package' => $this->structural($path, (string) $mime, $extension ?? pathinfo($path, PATHINFO_EXTENSION), $depth, $timeout),
            default => $this->ffmpeg($path, $depth, $timeout),
        };

        $outcome['details'] = ['group' => $group, 'depth' => $depth] + $outcome['details'];

        return $outcome;
    }

    /**
     * Does the extension fit the content, and the PUID either? Only
     * contradictions are returned; what cannot be judged is not one.
     *
     * @return array{status: string, details: array<string, mixed>}|null
     */
    public function consistency(string $path, string $extension, ?string $puid = null, ?string $puidMime = null): ?array
    {
        $extension = strtolower(ltrim($extension, '.'));
        $mime = self::mimeOf($path, $extension);
        $expected = $extension === '' ? [] : MimeTypes::getDefault()->getMimeTypes($extension);
        $findings = [];

        if ($mime !== null && $expected !== [] && ! self::fits($mime, $expected)) {
            $findings[] = "the extension .{$extension} does not fit the content ({$mime})";
        }
        // PRONOM names some formats otherwise than the extension map: DNG is
        // `image/dng` there and `image/x-adobe-dng` here (anton#790). The same
        // correction as for the content.
        $puidMime = CameraRaw::refine($puidMime !== '' ? $puidMime : null, $extension);
        if ($puidMime !== null && $expected !== [] && ! self::fits($puidMime, $expected)) {
            $findings[] = "the extension .{$extension} does not fit {$puid} ({$puidMime})";
        }

        if ($findings === []) {
            return null;
        }

        return [
            'status' => self::STATUS_INFO,
            'details' => array_filter([
                'result' => 'mismatch',
                'extension' => $extension,
                'mime' => $mime,
                'puid' => $puid,
                'puid_mime' => $puidMime,
                'findings' => $findings,
            ], fn (mixed $value): bool => $value !== null && $value !== ''),
        ];
    }

    /**
     * What the content is; for camera raw, which finfo mostly calls TIFF or
     * nothing, what the extension names (anton#711).
     *
     * @param  string|null  $extension  when the path does not carry the file's own
     */
    public static function mimeOf(string $path, ?string $extension = null): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $mime = @mime_content_type($path);

        $extension ??= pathinfo($path, PATHINFO_EXTENSION);

        return AvFormats::refine(CameraRaw::refine(is_string($mime) && $mime !== '' ? $mime : null, $extension), $extension);
    }

    /**
     * @return array{status: string, details: array<string, mixed>}
     */
    private function pdf(string $path, string $depth, int $timeout, ?string $puid): array
    {
        if (! PdfValidator::isAvailable()) {
            return $this->notValidated('qpdf', 'not installed');
        }

        $result = PdfValidator::validate($path, $depth === self::DEEP ? PdfValidator::MODE_DEEP : PdfValidator::MODE_QUICK, $timeout);

        if ($result->exitCode === -1) {
            return $this->notValidated($result->tool, implode('; ', $result->errors), $this->version('qpdf'));
        }

        $outcome = self::judged($result->passed, $result->tool, $this->version(str_starts_with($result->tool, 'qpdf') ? 'qpdf' : 'pdftocairo'), $result->errors, $result->warnings);
        if ($result->pageCount !== null) {
            $outcome['details']['pages'] = $result->pageCount;
        }

        // What the PDF is made of (anton#713), kept as the object's characteristics.
        $characteristics = $this->pdfCharacteristics->measure($path, $timeout);
        $actions = $characteristics['actions'];
        unset($characteristics['actions']);
        if ($characteristics['facts'] !== []) {
            $outcome['details']['characteristics'] = $characteristics;
        }

        // What makes a sound PDF hard to keep (anton#682): it renders today, but not
        // necessarily the same tomorrow. Warnings, never invalid.
        $risks = [...$this->pdfRisks($path, $timeout), ...self::structuralRisks($actions, $characteristics['facts'])];
        if ($risks !== []) {
            $outcome['details']['risks'] = $risks;
        }

        $claimed = $this->claimedPdfa($path, $puid);
        if ($claimed !== null) {
            $pdfa = $this->veraPdf($path, $timeout) + ['claimed' => $claimed];
            $outcome['details']['pdfa'] = $pdfa;

            // A PDF that claims PDF/A and is not is still whole and readable:
            // a warning, not invalid (anton#694). «Invalid» means damaged or
            // unreadable; a Word export off by one glyph width would otherwise
            // be refused under FORMAT_VALIDATION_INVALID=reject. details.pdfa
            // keeps the verdict, which Preservation Planning counts.
            if (($pdfa['compliant'] ?? null) === false) {
                $outcome['details']['warnings'] = [...(array) ($outcome['details']['warnings'] ?? []), ($claimed === 'unknown' ? 'not compliant with PDF/A' : "not compliant with PDF/A-{$claimed}").' (veraPDF)'];
            }
        }

        return $outcome;
    }

    /**
     * Preservation risks of a PDF: fonts not embedded (it renders with
     * substitutes and looks different, without anyone noticing), encryption
     * or a password, JavaScript. Read with poppler (pdfinfo, pdffonts), which
     * pdftocairo comes with; without it nothing is said.
     *
     * @return list<string>
     */
    private function pdfRisks(string $path, int $timeout): array
    {
        $risks = [];

        $pdfinfo = $this->binary('pdfinfo');
        if ($pdfinfo !== null) {
            $process = new Process([$pdfinfo, $path]);
            $process->setTimeout(max(1, $timeout));

            try {
                $process->run();
            } catch (ProcessTimedOutException) {
                return [];
            }

            if (str_contains($process->getErrorOutput(), 'Incorrect password')) {
                return ['password protected'];
            }
            if (preg_match('/^Encrypted:\s+yes(?:\s+\((.*)\))?/m', $process->getOutput(), $match) === 1) {
                $risks[] = 'encrypted'.(isset($match[1]) && $match[1] !== '' ? ' ('.$match[1].')' : '');
            }
            if (preg_match('/^JavaScript:\s+yes/m', $process->getOutput()) === 1) {
                $risks[] = 'contains JavaScript';
            }
        }

        $pdffonts = $this->binary('pdffonts');
        if ($pdffonts !== null) {
            $process = new Process([$pdffonts, $path]);
            $process->setTimeout(max(1, $timeout));

            try {
                $process->run();
            } catch (ProcessTimedOutException) {
                return $risks;
            }

            // name … emb sub uni <object> <generation>: «emb» is the fifth field from the end.
            $missing = [];
            foreach (array_slice(self::lines($process->getOutput()), 2) as $line) {
                $fields = preg_split('/\s+/', $line) ?: [];
                if (count($fields) >= 6 && $fields[count($fields) - 5] === 'no') {
                    $missing[] = $fields[0];
                }
            }
            $missing = array_values(array_unique($missing));
            if ($missing !== [] && $this->onlyInvisibleText($path, $timeout)) {
                $missing = [];
            }
            if ($missing !== []) {
                $risks[] = 'fonts not embedded: '.implode(', ', array_slice($missing, 0, 5)).(count($missing) > 5 ? ' (+'.(count($missing) - 5).')' : '');
            }
        }

        return $risks;
    }

    /**
     * Risks in what the PDF is made of ({@see PdfCharacteristics}): actions
     * that reach outside the file (anton#682); embedded files, which the archive does
     * not keep as objects of their own, and JBIG2 images, whose lossy pattern
     * matching can swap characters (anton#713).
     *
     * @param  array<string, int>  $actions  outward actions by type
     * @param  array<string, scalar|null>  $facts
     * @return list<string>
     */
    private static function structuralRisks(array $actions, array $facts): array
    {
        $risks = [];
        $labels = ['Launch' => 'launch action (starts a program)', 'GoToR' => 'links to other files', 'URI' => 'links to the web'];
        foreach ($labels as $type => $label) {
            if (($actions[$type] ?? 0) > 0) {
                $risks[] = $label.' ('.$actions[$type].')';
            }
        }
        if ((int) ($facts['embedded_files'] ?? 0) > 0) {
            $risks[] = 'embedded files ('.$facts['embedded_files'].(isset($facts['embedded_types']) ? ': '.$facts['embedded_types'] : '').')';
        }
        if ((int) ($facts['jbig2_images'] ?? 0) > 0) {
            $risks[] = 'JBIG2 images ('.$facts['jbig2_images'].')';
        }

        return $risks;
    }

    /**
     * Whether the PDF shows no text at all — a scan whose only text is an
     * invisible OCR layer (render mode 3 Tr). A font not embedded there is
     * never seen, so it is no risk; in a nightly run over a large holding that
     * was every one of 2178 such warnings, and the few PDFs with visible text
     * in a missing font were lost among them (anton#694).
     *
     * MuPDF's trace tells the two apart, `ignore_text` from `fill_text`;
     * poppler does not. Any visible text keeps the warning, and so does a
     * missing mutool, a failed trace or one that runs out of time.
     */
    private function onlyInvisibleText(string $path, int $timeout): bool
    {
        $mutool = $this->binary('mutool');
        if ($mutool === null) {
            return false;
        }

        $process = new Process([$mutool, 'trace', $path]);
        $process->setTimeout(max(1, $timeout));
        $visible = '/<(fill|stroke|clip|clip_stroke)_text\b/';
        $invisible = false;

        try {
            $process->start();
            $tail = '';
            foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $chunk) {
                $text = $tail.$chunk;
                if (preg_match($visible, $text) === 1) {
                    $process->stop(0);

                    return false;
                }
                $invisible = $invisible || str_contains($text, '<ignore_text');
                $tail = substr($text, -32);
            }
        } catch (ProcessTimedOutException) {
            return false;
        }

        return $process->getExitCode() === 0 && $invisible;
    }

    /**
     * Which PDF/A the file claims to be: the `pdfaid` entry of its XMP
     * metadata, else its PUID. PDF/A keeps the metadata stream unfiltered, so
     * the claim is readable in the bytes; read in slices, never whole.
     */
    private function claimedPdfa(string $path, ?string $puid): ?string
    {
        $handle = @fopen($path, 'rb');
        if ($handle !== false) {
            $tail = '';
            while (! feof($handle)) {
                $chunk = $tail.fread($handle, 1 << 20);
                if (preg_match('/pdfaid:part(?:>|=["\'])\s*(\d)/', $chunk, $part) === 1) {
                    preg_match('/pdfaid:conformance(?:>|=["\'])\s*([A-Za-z])/', $chunk, $conformance);
                    fclose($handle);

                    return $part[1].strtolower($conformance[1] ?? '');
                }
                $tail = substr($chunk, -256);
            }
            fclose($handle);
        }

        return $puid !== null && in_array($puid, self::PdfaPuids, true) ? 'unknown' : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function veraPdf(string $path, int $timeout): array
    {
        $binary = $this->binary('verapdf');
        if ($binary === null) {
            return ['verified' => false, 'reason' => 'veraPDF not installed'];
        }

        $process = new Process([$binary, '--format', 'text', '--flavour', '0', $path]);
        $process->setTimeout($timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return ['verified' => false, 'reason' => "veraPDF exceeded {$timeout}s", 'tool' => 'verapdf', 'version' => $this->version('verapdf')];
        }

        $verdict = preg_match('/^(PASS|FAIL)\s/m', $process->getOutput(), $match) === 1 ? $match[1] : null;
        if ($verdict === null) {
            return ['verified' => false, 'reason' => self::lines($process->getErrorOutput().$process->getOutput())[0] ?? 'no verdict', 'tool' => 'verapdf', 'version' => $this->version('verapdf')];
        }

        return ['verified' => true, 'compliant' => $verdict === 'PASS', 'tool' => 'verapdf', 'version' => $this->version('verapdf')];
    }

    /**
     * libtiff reads every directory; `-D` decodes every strip too. Lines with
     * «Warning» are warnings, the exit code decides.
     *
     * @return array{status: string, details: array<string, mixed>}
     */
    private function libtiff(string $path, string $depth, int $timeout): array
    {
        $binary = $this->binary('tiffinfo');
        if ($binary === null) {
            return $this->notValidated('tiffinfo', 'not installed');
        }

        $run = $this->run(array_values(array_filter([$binary, $depth === self::DEEP ? '-D' : null, $path])), $timeout);
        if ($run === null) {
            return $this->notValidated('tiffinfo', "exceeded {$timeout}s", $this->version('tiffinfo'));
        }

        [$warnings, $errors] = self::split($run['stderr']);

        return self::judged($run['exit'] === 0, 'tiffinfo', $this->version('tiffinfo'), $errors, $warnings);
    }

    /**
     * ImageMagick decodes every pixel into nothing (`null:`); a damaged
     * image ends with a non-zero exit, what it could still read gives
     * warnings. `identify` alone reads no further than the header for HEIC,
     * JPEG 2000 and camera raw, and calls a file cut in half sound (anton#711).
     *
     * @return array{status: string, details: array<string, mixed>}
     */
    private function imageMagick(string $path, int $timeout): array
    {
        $tool = $this->binary('magick') !== null ? 'magick' : 'convert';
        $binary = $this->binary($tool);
        if ($binary === null) {
            return $this->notValidated('imagemagick', 'not installed');
        }

        $run = $this->run([$binary, $path, 'null:'], $timeout);
        if ($run === null) {
            return $this->notValidated('imagemagick', "exceeded {$timeout}s", $this->version($tool));
        }

        $lines = array_map(fn (string $line): string => preg_replace('/^(magick|convert):\s*/', '', $line) ?? $line, self::lines($run['stderr']));
        $warnings = array_values(array_filter($lines, fn (string $line): bool => str_contains($line, '@ warning/')));
        $damage = array_values(array_filter($warnings, self::isJpegDamage(...)));
        $warnings = array_values(array_diff($warnings, $damage));
        $errors = [...array_values(array_diff($lines, $warnings, $damage)), ...$damage];

        return self::judged($run['exit'] === 0 && $damage === [], 'imagemagick', $this->version($tool), $errors, $warnings);
    }

    /**
     * libjpeg warnings that mean image data is lost or cannot be decoded.
     *
     * libjpeg reports a JPEG cut short or with broken entropy-coded data only
     * through its warning handler, and ImageMagick then exits with 0: a camera
     * image cut to a third counted as valid and passed `reject` (anton#847).
     * Bytes libjpeg merely skips («extraneous bytes before marker») or an
     * unknown colour transform leave the image whole and stay warnings.
     */
    private static function isJpegDamage(string $line): bool
    {
        if (! str_contains($line, '@ warning/jpeg.c/')) {
            return false;
        }

        foreach (self::JPEG_DAMAGE as $message) {
            if (str_contains($line, $message)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ffprobe reads the container; the deep check decodes every frame. ffmpeg
     * reports decoding errors and still exits with 0, so any line it writes at
     * `-v error` counts.
     *
     * @return array{status: string, details: array<string, mixed>}
     */
    private function ffmpeg(string $path, string $depth, int $timeout): array
    {
        $tool = $depth === self::DEEP ? 'ffmpeg' : 'ffprobe';
        $binary = $this->binary($tool);
        if ($binary === null) {
            return $this->notValidated($tool, 'not installed');
        }

        $command = $depth === self::DEEP
            ? [$binary, '-nostdin', '-v', 'error', '-i', $path, '-f', 'null', '-']
            : [$binary, '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=nw=1', $path];

        $run = $this->run($command, $timeout);
        if ($run === null) {
            return $this->notValidated($tool, "exceeded {$timeout}s", $this->version($tool));
        }

        $errors = self::lines($run['stderr']);
        $outcome = self::judged($run['exit'] === 0 && $errors === [], $tool, $this->version($tool), $errors, []);

        // What the file is made of, stream by stream (anton#717), kept as the object's characteristics.
        $characteristics = $this->avCharacteristics->measure($path, $timeout);
        if ($characteristics !== null && $characteristics['facts'] !== []) {
            $outcome['details']['characteristics'] = $characteristics;
        }

        return $outcome;
    }

    /**
     * Text, office documents and packages, by their structure (anton#795).
     *
     * @return array{status: string, details: array<string, mixed>}
     */
    private function structural(string $path, string $mime, string $extension, string $depth, int $timeout): array
    {
        $verdict = $this->structuralValidation->validate($path, $mime, $extension, $depth, $timeout);
        $version = array_key_exists('version', $verdict) ? $verdict['version'] : $this->version($verdict['tool'] === 'libreoffice' ? 'soffice' : $verdict['tool']);

        if ($verdict['valid'] === null) {
            return $this->notValidated($verdict['tool'], (string) ($verdict['reason'] ?? ''), $version);
        }

        return self::judged($verdict['valid'], $verdict['tool'], $version, $verdict['errors'] ?? [], $verdict['warnings'] ?? []);
    }

    /**
     * @param  list<string>  $command
     * @return array{exit: int, stderr: string}|null null on timeout
     */
    private function run(array $command, int $timeout): ?array
    {
        $process = new Process($command);
        $process->setTimeout(max(1, $timeout));

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return null;
        }

        return ['exit' => $process->getExitCode() ?? -1, 'stderr' => $process->getErrorOutput()];
    }

    /**
     * A tool's binary: the configured path, else from the PATH.
     */
    private function binary(string $name): ?string
    {
        return Tools::find($name);
    }

    /**
     * The tool's version, once per process.
     */
    private function version(string $name): ?string
    {
        if (array_key_exists($name, $this->versions)) {
            return $this->versions[$name];
        }

        $binary = $this->binary($name);
        if ($binary === null) {
            return $this->versions[$name] = null;
        }

        $flag = match ($name) {
            'tiffinfo' => null,
            'pdftocairo', 'unzip' => '-v',
            'magick', 'convert', 'ffmpeg', 'ffprobe' => '-version',
            default => '--version',
        };

        $process = new Process(array_values(array_filter([$binary, $flag])));
        $process->setTimeout(30);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return $this->versions[$name] = null;
        }

        $output = $process->getOutput()."\n".$process->getErrorOutput();

        return $this->versions[$name] = preg_match('/version:?\s+(?:ImageMagick\s+)?v?([0-9][0-9A-Za-z.\-]*)/i', $output, $match) === 1
            ? $match[1]
            : (preg_match('/(?:veraPDF|UnZip|GNU tar\)|gzip|LibreOffice|bsdtar)\s+([0-9][0-9.]*)/', $output, $match) === 1 ? $match[1] : null);
    }

    /**
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     * @return array{status: string, details: array<string, mixed>}
     */
    private static function judged(bool $valid, string $tool, ?string $version, array $errors, array $warnings): array
    {
        return [
            'status' => $valid ? self::STATUS_OK : self::STATUS_FAILED,
            'details' => array_filter([
                'tool' => $tool,
                'version' => $version,
                'result' => $valid ? 'valid' : 'invalid',
                'errors' => array_slice($valid ? [] : ($errors === [] ? ['exited with an error'] : $errors), 0, 20),
                'warnings' => array_slice($warnings, 0, 20),
            ], fn (mixed $value): bool => $value !== null && $value !== []),
        ];
    }

    /**
     * @return array{status: string, details: array<string, mixed>}
     */
    private function notValidated(string $tool, string $reason, ?string $version = null): array
    {
        $this->logger->warning('FormatValidation: not validated', ['tool' => $tool, 'reason' => $reason]);

        return [
            'status' => self::STATUS_INFO,
            'details' => array_filter(['tool' => $tool, 'version' => $version, 'result' => 'not validated', 'reason' => $reason], fn (mixed $value): bool => $value !== null),
        ];
    }

    /**
     * Text fits any text type; SubRip is text, though Symfony names it only
     * `application/x-subrip` (anton#690).
     *
     * @param  list<string>  $expected
     */
    private static function fits(string $mime, array $expected): bool
    {
        return in_array($mime, self::Undecided, true)
            || in_array($mime, $expected, true)
            || (str_starts_with($mime, 'text/') && array_filter($expected, fn (string $type): bool => str_starts_with($type, 'text/') || $type === 'application/x-subrip') !== []);
    }

    /**
     * @return array{0: list<string>, 1: list<string>} warnings, errors
     */
    private static function split(string $output): array
    {
        $warnings = [];
        $errors = [];
        foreach (self::lines($output) as $line) {
            if (stripos($line, 'warning') !== false) {
                $warnings[] = $line;
            } else {
                $errors[] = $line;
            }
        }

        return [$warnings, $errors];
    }

    /**
     * @return list<string>
     */
    private static function lines(string $output): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $output)), fn (string $line): bool => $line !== ''));
    }
}
