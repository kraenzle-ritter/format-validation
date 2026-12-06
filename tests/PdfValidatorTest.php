<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation\Tests;

use KraenzleRitter\FormatValidation\PdfValidationResult;
use KraenzleRitter\FormatValidation\PdfValidator;
use KraenzleRitter\FormatValidation\Tools;
use Symfony\Component\Process\ExecutableFinder;

/**
 * PDF validation with qpdf and pdftocairo, ported from Anton's
 * PdfValidatorTest (a broken web PDF of a holding, 2.9 MB, is left out;
 * the diagnostics filter is shown on corrupted-pdf.pdf).
 */
final class PdfValidatorTest extends TestCase
{
    private const JPX_STDERR = "Syntax Error: Expected a SOC marker\nSyntax Error: Did no succeed opening JPX Stream.\n";

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = self::fixturePath().'/';

        if (! PdfValidator::isAvailable()) {
            $this->markTestIncomplete('Neither qpdf nor pdftocairo installed; run the tests in DDEV');
        }
    }

    public function test_validates_a_correct_pdf(): void
    {
        $result = PdfValidator::validate($this->fixtures.'correct.pdf');

        $this->assertTrue($result->passed, 'correct.pdf should pass validation');
        $this->assertEmpty($result->errors);
    }

    public function test_detects_a_severely_corrupted_pdf(): void
    {
        $result = PdfValidator::validate($this->fixtures.'corrupted-pdf.pdf');

        $this->assertFalse($result->passed, 'corrupted-pdf.pdf must fail validation');
        $this->assertNotEmpty($result->errors);
    }

    public function test_qpdf_diagnostics_filter_drops_header_noise(): void
    {
        if (! self::binaryExists('qpdf')) {
            $this->markTestIncomplete('qpdf not installed; run the tests in DDEV');
        }

        // A broken file produces qpdf header chatter ("checking …",
        // "PDF Version: 1.5", "File is not encrypted", "File is linearized")
        // on stdout. Only the WARNING/error/qpdf: lines should reach the
        // result payload.
        $result = PdfValidator::validate($this->fixtures.'corrupted-pdf.pdf');

        $this->assertFalse($result->passed);
        $this->assertSame('qpdf', $result->tool);

        foreach ($result->errors as $line) {
            $this->assertDoesNotMatchRegularExpression(
                '/^(checking |PDF Version|File is not encrypted|File is linearized)/',
                $line,
                'qpdf header lines must not leak into result errors: '.$line
            );
        }
    }

    public function test_timeout_returns_failed_result_instead_of_throwing(): void
    {
        // Run qpdf/pdftocairo against a real PDF but with a sub-millisecond
        // timeout so the underlying process is guaranteed to exceed it. The
        // bug: ProcessTimedOutException used to propagate up and abort an
        // entire bulk validate-pdfs run on the first pathological file
        // (an empty 0-page PDF that hangs qpdf).
        // After the fix the timeout is captured and surfaced as a normal
        // failed PdfValidationResult so the loop can carry on.
        $result = PdfValidator::validate($this->fixtures.'correct.pdf', timeout: 0.001);

        $this->assertFalse($result->passed);
        $this->assertSame(-1, $result->exitCode);
        $this->assertNotEmpty($result->errors);
        $this->assertStringContainsString('timeout', strtolower($result->errors[0]));
    }

    public function test_returns_failure_when_file_does_not_exist(): void
    {
        $result = PdfValidator::validate($this->fixtures.'does-not-exist.pdf');

        $this->assertFalse($result->passed);
        $this->assertSame('none', $result->tool);
        $this->assertStringContainsString('File not found', $result->errors[0] ?? '');
    }

    public function test_returns_failure_for_empty_file(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pdfvalidate_empty_');
        $this->assertNotFalse($tmp);

        try {
            $result = PdfValidator::validate($tmp);

            $this->assertFalse($result->passed);
            $this->assertStringContainsString('empty', $result->errors[0] ?? '');
        } finally {
            @unlink($tmp);
        }
    }

    public function test_returns_failure_for_non_pdf_file(): void
    {
        $result = PdfValidator::validate($this->fixtures.'not-a-pdf.jpg');

        $this->assertFalse($result->passed);
        $this->assertStringContainsString('Not a PDF', $result->errors[0] ?? '');
    }

    public function test_deep_mode_runs_when_pdftocairo_is_available(): void
    {
        if (! self::binaryExists('pdftocairo')) {
            $this->markTestIncomplete('pdftocairo not installed; run the tests in DDEV');
        }

        $result = PdfValidator::validate($this->fixtures.'correct.pdf', PdfValidator::MODE_DEEP);

        $this->assertTrue($result->passed);
        $this->assertNotEmpty($result->tool);
    }

    public function test_result_serialises_to_array(): void
    {
        $result = PdfValidator::validate($this->fixtures.'correct.pdf');

        $array = $result->toArray();
        $this->assertArrayHasKey('passed', $array);
        $this->assertArrayHasKey('tool', $array);
        $this->assertArrayHasKey('errors', $array);
        $this->assertArrayHasKey('warnings', $array);
        $this->assertArrayHasKey('pageCount', $array);
        $this->assertArrayHasKey('exitCode', $array);
    }

    /**
     * Reproduces the qpdf 11.9 verdict for a broken file found in a holding:
     * exit code 3 ("warnings only") but stdout contains a fatal verdict
     * "qpdf: <file>: unable to find page tree". Older versions of the
     * validator treated this as ok-with-warnings — anton#138 — so we
     * assert that the verdict line is the source of truth, not the exit
     * code.
     */
    public function test_exit_3_with_fatal_qpdf_verdict_is_failed(): void
    {
        $stdout = <<<'OUT'
            WARNING: webpdf.pdf: file is damaged
            WARNING: webpdf.pdf (object 73 0, offset 2885759): expected n n obj
            WARNING: webpdf.pdf: Attempting to reconstruct cross-reference table
            qpdf: webpdf.pdf: unable to find page tree
            OUT;

        $result = PdfValidator::interpretQpdfOutput(3, $stdout, '');

        $this->assertFalse($result->passed, 'fatal "qpdf: <file>: ..." verdict must override exit-3');
        $this->assertSame(3, $result->exitCode);
        $this->assertNotEmpty($result->errors);
    }

    public function test_exit_3_with_only_benign_warnings_passes(): void
    {
        // qpdf "succeeded with warnings" — recoverable noise, no fatal verdict.
        $stdout = <<<'OUT'
            checking correct.pdf
            PDF Version: 1.6
            File is not encrypted
            File is linearized
            WARNING: correct.pdf: page 0 has shared identifier entries
            WARNING: correct.pdf: page 0: shared object 20: in hint table but not computed list
            qpdf: operation succeeded with warnings
            OUT;

        $result = PdfValidator::interpretQpdfOutput(3, $stdout, '');

        $this->assertTrue($result->passed, 'exit-3 without a "qpdf: <file>: ..." line is a soft warning, not a failure');
        $this->assertNotEmpty($result->warnings);
    }

    public function test_exit_2_is_always_failed(): void
    {
        $stdout = "qpdf: corrupted.pdf: root of pages tree has no /Kids array\n";

        $result = PdfValidator::interpretQpdfOutput(2, $stdout, '');

        $this->assertFalse($result->passed);
        $this->assertSame(2, $result->exitCode);
    }

    public function test_exit_0_is_always_passed(): void
    {
        $stdout = "checking foo.pdf\nPDF Version: 1.6\nFile is not encrypted\nFile is not linearized\nNo syntax or stream encoding errors found\n";

        $result = PdfValidator::interpretQpdfOutput(0, $stdout, '');

        $this->assertTrue($result->passed);
        $this->assertSame(0, $result->exitCode);
    }

    /**
     * A broken embedded ICC profile (anton#692). poppler falls back
     * to the alternate colour space, renders and exits 0 — warnings, not an
     * invalid file.
     */
    public function test_a_broken_icc_profile_is_valid_with_warnings(): void
    {
        if (! self::binaryExists('pdftocairo')) {
            $this->markTestIncomplete('pdftocairo not installed; run the tests in DDEV');
        }

        $result = PdfValidator::validate($this->fixtures.'broken-icc-profile.pdf', PdfValidator::MODE_DEEP);

        $this->assertTrue($result->passed);
        $this->assertSame([], $result->errors);
        $this->assertContains('Syntax Warning: read ICCBased color space profile error', $result->warnings);
    }

    /**
     * A defect poppler renders past is still one: the CCITTFax stream of the
     * last page is broken, pdftocairo exits 0.
     */
    public function test_a_broken_ccitt_stream_stays_invalid_in_deep_mode(): void
    {
        if (! self::binaryExists('pdftocairo')) {
            $this->markTestIncomplete('pdftocairo not installed; run the tests in DDEV');
        }

        $result = PdfValidator::validate($this->fixtures.'last_page_corrupted.pdf', PdfValidator::MODE_DEEP);

        $this->assertFalse($result->passed);
        $this->assertStringContainsString('CCITTFax', implode("\n", $result->errors));
    }

    public function test_a_missing_optional_content_group_list_is_a_warning(): void
    {
        $result = PdfValidator::interpretPdftocairoOutput(0, "Syntax Error: Expected the optional content group list, but wasn't able to find it\n");

        $this->assertTrue($result->passed);
        $this->assertSame(["Syntax Error: Expected the optional content group list, but wasn't able to find it"], $result->warnings);
    }

    public function test_the_real_defects_of_the_first_nightly_run_stay_errors(): void
    {
        foreach ([
            "Syntax Error: Couldn't find trailer dictionary",
            'Syntax Error (151432): Bad two dim code (0000) in CCITTFax stream',
            'Syntax Error (27543670): CCITTFax row is wrong length (4265)',
        ] as $line) {
            $result = PdfValidator::interpretPdftocairoOutput(0, "Syntax Warning: not an ICC profile, invalid signature\n".$line."\n");

            $this->assertFalse($result->passed, $line);
            $this->assertSame([$line], $result->errors);
            $this->assertSame(['Syntax Warning: not an ICC profile, invalid signature'], $result->warnings);
        }
    }

    /**
     * Found in nightly runs over archive holdings, each in a PDF that renders
     * whole (anton#694): a reconstructed xref, a form without its Fields
     * array, a font not embedded with Identity encoding in an OCR layer.
     */
    public function test_errors_poppler_renders_past_are_warnings(): void
    {
        foreach ([
            'Internal Error: xref num 51 not found but needed, try to reconstruct',
            'Syntax Error: Invalid XRef entry 51',
            "Syntax Error: Can't get Fields array",
            'Syntax Error: non-embedded font using identity encoding: ArialMT',
        ] as $line) {
            $result = PdfValidator::interpretPdftocairoOutput(0, $line."\n");

            $this->assertTrue($result->passed, $line);
            $this->assertSame([$line], $result->warnings);
        }
    }

    public function test_a_recovered_error_beside_a_real_one_is_invalid(): void
    {
        $result = PdfValidator::interpretPdftocairoOutput(0, "Syntax Error: Can't get Fields array\nSyntax Error (27543670): CCITTFax row is wrong length (4265)\n");

        $this->assertFalse($result->passed);
        $this->assertSame(['Syntax Error (27543670): CCITTFax row is wrong length (4265)'], $result->errors);
    }

    public function test_a_recovered_error_with_an_exit_other_than_0_is_invalid(): void
    {
        $this->assertFalse(PdfValidator::interpretPdftocairoOutput(1, "Syntax Error: Invalid XRef entry 51\n")->passed);
    }

    public function test_an_exit_other_than_0_fails_even_with_warnings_only(): void
    {
        $result = PdfValidator::interpretPdftocairoOutput(1, "Syntax Warning: not an ICC profile, invalid signature\n");

        $this->assertFalse($result->passed);
        $this->assertSame(1, $result->exitCode);
    }

    public function test_no_output_is_valid(): void
    {
        $result = PdfValidator::interpretPdftocairoOutput(0, '');

        $this->assertTrue($result->passed);
        $this->assertSame([], $result->warnings);
    }

    /**
     * Lines are capped at eight for the event; an error after many warnings
     * must not be cut off before it is judged.
     */
    public function test_an_error_after_many_warnings_is_still_found(): void
    {
        $warnings = implode("\n", array_map(fn (int $page): string => "Syntax Warning: page {$page}: not an ICC profile, invalid signature", range(1, 12)));

        $result = PdfValidator::interpretPdftocairoOutput(0, $warnings."\nSyntax Error: Couldn't find trailer dictionary\n");

        $this->assertFalse($result->passed);
        $this->assertSame(["Syntax Error: Couldn't find trailer dictionary"], $result->errors);
        $this->assertCount(9, $result->warnings, 'eight lines and the note on the rest');
    }

    /**
     * poppler fails on some JPEG 2000 codestreams other renderers open
     * (anton#694, from Anton's PdfJpxSecondOpinionTest). A failure of JPX
     * errors alone goes to MuPDF: if it renders, it is a warning; if it fails
     * too, or is missing, the file stays invalid.
     */
    public function test_jpx_errors_mupdf_renders_past_are_a_warning(): void
    {
        $this->fakeMutool("exit 0\n");

        $result = $this->secondOpinion(self::JPX_STDERR);

        $this->assertTrue($result->passed);
        $this->assertSame([], $result->errors);
        $this->assertContains(PdfValidator::JPX_POPPLER_ONLY, $result->warnings);
        $this->assertContains('Syntax Error: Expected a SOC marker', $result->warnings);
    }

    public function test_jpx_errors_mupdf_fails_on_too_stay_invalid(): void
    {
        $this->fakeMutool("echo 'error: cannot decode jpx image' >&2\nexit 0\n");
        $this->assertFalse($this->secondOpinion(self::JPX_STDERR)->passed, 'an error line from MuPDF');

        $this->fakeMutool("exit 1\n");
        $this->assertFalse($this->secondOpinion(self::JPX_STDERR)->passed, 'an exit other than 0');
    }

    public function test_without_mupdf_jpx_errors_stay_invalid(): void
    {
        Tools::configure(['mutool' => $this->workDir.'/no-mutool']);

        $this->assertFalse($this->secondOpinion(self::JPX_STDERR)->passed);
    }

    /**
     * Any other error beside the JPX ones, also one beyond the eight lines
     * kept for the event, keeps the file invalid without asking MuPDF.
     */
    public function test_another_error_beside_jpx_is_not_given_a_second_opinion(): void
    {
        $this->fakeMutool("exit 0\n");
        $many = implode("\n", array_map(fn (int $offset): string => "Syntax Error ({$offset}): Expected a SOC marker", range(1, 12)));

        $result = $this->secondOpinion($many."\nSyntax Error (27543670): CCITTFax row is wrong length (4265)\n");

        $this->assertFalse($result->passed);
    }

    public function test_a_pdftocairo_exit_other_than_0_is_not_given_a_second_opinion(): void
    {
        $this->fakeMutool("exit 0\n");

        $this->assertFalse($this->secondOpinion(self::JPX_STDERR, exit: 1)->passed);
    }

    private function secondOpinion(string $stderr, int $exit = 0): PdfValidationResult
    {
        return PdfValidator::secondOpinionOnJpx(PdfValidator::interpretPdftocairoOutput($exit, $stderr), $exit, $stderr, $this->fixtures.'correct.pdf', 10);
    }

    private function fakeMutool(string $body): void
    {
        $script = $this->workDir.'/mutool';
        file_put_contents($script, "#!/bin/sh\n".$body);
        chmod($script, 0755);
        Tools::configure(['mutool' => $script]);
    }

    private static function binaryExists(string $name): bool
    {
        $finder = new ExecutableFinder;

        return $finder->find($name) !== null;
    }
}
