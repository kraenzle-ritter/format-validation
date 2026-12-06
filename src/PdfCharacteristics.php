<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * What a PDF is made of (anton#713, NDSA Cn-1.1): the essential characteristics
 * Anton's docs/admin/formate-pdf.md names, measured where FormatValidation
 * reads the file anyway, and kept in the object's `metadata/characteristics.json`.
 *
 * - pdfinfo: version, pages, size and rotation of every page, form
 * - pdffonts: fonts, and those without a ToUnicode map. Their text may
 *   still extract where the font uses a standard encoding, but PDF/A-2u
 *   requires one; in a sample of 1015 PDF from archive holdings 424 had such a font,
 *   so it is a characteristic, not a risk
 * - pdfimages: images, and those in JBIG2, whose lossy pattern matching can
 *   swap characters (KOST advises against it); 60 of the 1015, 40 of them
 *   at one tenant
 * - pdfdetach: embedded files, which the archive does not keep as objects of their
 *   own (PDF/A-3 is not accepted, AK 23.10.2026); none of the 1015
 * - qpdf --json: annotations and form fields, and the actions that reach
 *   outside the file; one pass, scanned as it comes, never kept
 *
 * A tool that is missing or runs out of time leaves its facts out; nothing
 * here decides whether the file is valid.
 */
final class PdfCharacteristics
{
    public const Command = 'pdf_characteristics';

    /** Annotation subtypes (ISO 32000-2, 12.5.6.1) but Widget and Popup. */
    private const Annotations = ['Text', 'Link', 'FreeText', 'Line', 'Square', 'Circle', 'Polygon', 'PolyLine', 'Highlight', 'Underline', 'Squiggly', 'StrikeOut', 'Caret', 'Stamp', 'Ink', 'FileAttachment', 'Sound', 'Movie', 'Screen', 'PrinterMark', 'TrapNet', 'Watermark', '3D', 'Redact', 'Projection', 'RichMedia'];

    /** Actions that reach outside the file. */
    private const Actions = ['Launch', 'GoToR', 'URI'];

    /** Above this, page sizes are read from the first pages only. */
    private const MaxPages = 2000;

    /**
     * @return array{command: string, tool: string, version: string|null, facts: array<string, scalar|null>, actions: array<string, int>}
     */
    public function measure(string $path, int $timeout): array
    {
        $facts = [];
        $info = $this->output('pdfinfo', [$path], $timeout);
        if ($info !== null) {
            $facts += $this->info($path, $info, $timeout);
        }

        $fonts = $this->output('pdffonts', [$path], $timeout);
        if ($fonts !== null) {
            $rows = array_map(fn (string $line): array => preg_split('/\s+/', trim($line)) ?: [], array_slice(self::lines($fonts), 2));
            $facts['fonts'] = count($rows);
            $facts['fonts_without_unicode'] = count(array_filter($rows, fn (array $fields): bool => count($fields) >= 6 && $fields[count($fields) - 3] === 'no'));
        }

        $images = $this->output('pdfimages', ['-list', $path], $timeout);
        if ($images !== null) {
            $rows = array_map(fn (string $line): array => preg_split('/\s+/', trim($line)) ?: [], array_slice(self::lines($images), 2));
            $facts['images'] = count($rows);
            $facts['jbig2_images'] = count(array_filter($rows, fn (array $fields): bool => ($fields[8] ?? null) === 'jbig2'));
        }

        $attachments = $this->output('pdfdetach', ['-list', $path], $timeout);
        if ($attachments !== null) {
            $lines = self::lines($attachments);
            $facts['embedded_files'] = preg_match('/^(\d+) embedded files?/', $lines[0] ?? '', $count) === 1 ? (int) $count[1] : 0;
            $types = [];
            foreach (array_slice($lines, 1) as $line) {
                $extension = strtolower(pathinfo(preg_replace('/^\d+:\s*/', '', $line) ?? '', PATHINFO_EXTENSION));
                $types[] = $extension !== '' ? $extension : '?';
            }
            if ($types !== []) {
                $facts['embedded_types'] = implode(', ', array_values(array_unique($types)));
            }
        }

        $objects = $this->scanObjects($path, $timeout);
        if ($objects !== null) {
            $facts['annotations'] = $objects['annotations'];
            $facts['form_fields'] = $objects['widgets'];
        }

        return [
            'command' => self::Command,
            'tool' => 'poppler',
            'version' => $this->version(),
            'facts' => $facts,
            'actions' => $objects['actions'] ?? [],
        ];
    }

    /**
     * @return array<string, scalar|null>
     */
    private function info(string $path, string $info, int $timeout): array
    {
        $facts = [];
        if (preg_match('/^PDF version:\s+(\S+)/m', $info, $match) === 1) {
            $facts['pdf_version'] = $match[1];
        }
        if (preg_match('/^Form:\s+(\S+)/m', $info, $match) === 1 && $match[1] !== 'none') {
            $facts['form'] = $match[1];
        }
        $pages = preg_match('/^Pages:\s+(\d+)/m', $info, $match) === 1 ? (int) $match[1] : 0;
        $facts['pages'] = $pages;
        if ($pages === 0) {
            return $facts;
        }

        $perPage = $this->output('pdfinfo', ['-f', '1', '-l', (string) min($pages, self::MaxPages), $path], $timeout) ?? '';
        preg_match_all('/^Page\s+(\d+) size:\s+([\d.]+) x ([\d.]+) pts/m', $perPage, $sizes, PREG_SET_ORDER);
        preg_match_all('/^Page\s+(\d+) rot:\s+(\d+)/m', $perPage, $rotations, PREG_SET_ORDER);
        $rotation = [];
        foreach ($rotations as [, $page, $degrees]) {
            $rotation[(int) $page] = (int) $degrees % 360;
        }

        $counted = [];
        $landscape = 0;
        foreach ($sizes as [, $page, $width, $height]) {
            // Millimetres, rounded: 595.276 × 841.89 pt is A4, 210 × 297.
            [$w, $h] = [(int) round((float) $width * 25.4 / 72), (int) round((float) $height * 25.4 / 72)];
            $turned = in_array($rotation[(int) $page] ?? 0, [90, 270], true);
            [$w, $h] = $turned ? [$h, $w] : [$w, $h];
            $key = "{$w} × {$h} mm";
            $counted[$key] = ($counted[$key] ?? 0) + 1;
            $landscape += (int) ($w > $h);
        }
        if ($counted !== []) {
            arsort($counted);
            $facts['page_size'] = (string) array_key_first($counted);
            $facts['page_sizes'] = count($counted);
            $facts['landscape_pages'] = $landscape;
            $facts['rotated_pages'] = count(array_filter($rotation, fn (int $degrees): bool => $degrees !== 0));
        }

        return $facts;
    }

    /**
     * Annotations, form fields and outward actions, from `qpdf --json`. Its
     * output runs to many megabytes for a large PDF, so it is scanned as it
     * comes; a match may straddle two chunks, so the end of the last one is
     * carried over and not counted twice.
     *
     * @return array{annotations: int, widgets: int, actions: array<string, int>}|null
     */
    private function scanObjects(string $path, int $timeout): ?array
    {
        $qpdf = self::binary('qpdf');
        if ($qpdf === null) {
            return null;
        }

        $needles = ['widgets' => ['"/Subtype": "/Widget"']];
        foreach (self::Annotations as $subtype) {
            $needles['annotations'][] = '"/Subtype": "/'.$subtype.'"';
        }
        foreach (self::Actions as $type) {
            $needles[$type] = ['"/S": "/'.$type.'"'];
        }
        $counts = array_fill_keys(array_keys($needles), 0);

        $process = new Process([$qpdf, '--json=2', '--json-key=qpdf', $path]);
        $process->setTimeout(max(1, $timeout));

        try {
            $process->start();
            $tail = '';
            foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $chunk) {
                $text = $tail.$chunk;
                foreach ($needles as $key => $list) {
                    foreach ($list as $needle) {
                        $counts[$key] += substr_count($text, $needle) - substr_count($tail, $needle);
                    }
                }
                $tail = substr($text, -48);
            }
        } catch (ProcessTimedOutException) {
            return null;
        }

        if ($process->getExitCode() !== 0 && $process->getExitCode() !== 3) {
            return null;
        }

        return [
            'annotations' => $counts['annotations'],
            'widgets' => $counts['widgets'],
            'actions' => array_intersect_key($counts, array_flip(self::Actions)),
        ];
    }

    /**
     * @param  list<string>  $arguments
     */
    private function output(string $tool, array $arguments, int $timeout): ?string
    {
        $binary = self::binary($tool);
        if ($binary === null) {
            return null;
        }

        $process = new Process([$binary, ...$arguments]);
        $process->setTimeout(max(1, $timeout));

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return null;
        }

        return $process->isSuccessful() ? $process->getOutput() : null;
    }

    /** poppler's version, once per instance; false: not asked yet. */
    private string|false|null $version = false;

    private function version(): ?string
    {
        if ($this->version !== false) {
            return $this->version;
        }

        $binary = self::binary('pdfinfo');
        if ($binary === null) {
            return $this->version = null;
        }
        $process = new Process([$binary, '-v']);
        $process->setTimeout(30);
        $process->run();

        return $this->version = preg_match('/version\s+([0-9][0-9.]*)/i', $process->getErrorOutput().$process->getOutput(), $match) === 1 ? $match[1] : null;
    }

    /**
     * A tool's binary: the path `format-validation.binaries` names, else from the PATH.
     */
    private static function binary(string $name): ?string
    {
        return Tools::find($name);
    }

    /**
     * @return list<string>
     */
    private static function lines(string $output): array
    {
        return array_values(array_filter(array_map('rtrim', explode("\n", $output)), fn (string $line): bool => trim($line) !== ''));
    }
}
