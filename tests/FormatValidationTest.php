<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation\Tests;

use KraenzleRitter\FormatValidation\FormatValidation;
use KraenzleRitter\FormatValidation\Tools;

/**
 * Format validation (anton#674, NDSA Cn-2.1), ported from Anton's
 * FormatValidationTest: every file is checked with the tool for its format
 * group; extension, MIME type and PUID are compared.
 */
final class FormatValidationTest extends TestCase
{
    public function test_a_sound_tiff_is_valid_and_names_the_tool(): void
    {
        $this->requireTool('tiffinfo');

        $outcome = $this->validation()->validate($this->fixture('lzw.tif', 'scan.tif'), FormatValidation::DEEP);

        $this->assertSame(FormatValidation::STATUS_OK, $outcome['status']);
        $this->assertSame(['tiff', 'deep', 'tiffinfo', 'valid'], [$outcome['details']['group'], $outcome['details']['depth'], $outcome['details']['tool'], $outcome['details']['result']]);
        $this->assertNotEmpty($outcome['details']['version']);
    }

    public function test_a_truncated_tiff_is_invalid(): void
    {
        $this->requireTool('tiffinfo');

        $outcome = $this->validation()->validate($this->truncated('lzw.tif', 'scan.tif', 3000));

        $this->assertSame(FormatValidation::STATUS_FAILED, $outcome['status']);
        $this->assertSame('invalid', $outcome['details']['result']);
        $this->assertNotEmpty($outcome['details']['errors']);
    }

    public function test_a_damaged_jpeg_is_invalid(): void
    {
        $this->requireTool('identify');
        $source = self::fixturePath('cmyk_no_profile.jpg');

        $this->assertSame(FormatValidation::STATUS_OK, $this->validation()->validate($this->fixture('cmyk_no_profile.jpg', 'photo.jpg'))['status']);

        $outcome = $this->validation()->validate($this->truncated('cmyk_no_profile.jpg', 'broken.jpg', intdiv((int) filesize($source), 3)));
        $this->assertSame(FormatValidation::STATUS_FAILED, $outcome['status']);
        $this->assertSame('imagemagick', $outcome['details']['tool']);
    }

    /**
     * libjpeg reports a JPEG cut short only as a warning and ImageMagick exits
     * with 0, so a camera image cut to a third counted as valid and passed
     * `reject` (anton#847). The warnings that mean lost image data are errors.
     */
    public function test_a_jpeg_cut_short_is_invalid(): void
    {
        $this->requireTool('identify');
        $sound = $this->photo('photo.jpg');
        $this->assertSame(FormatValidation::STATUS_OK, $this->validation()->validate($sound)['status']);

        $outcome = $this->validation()->validate($this->cut($sound, 'cut.jpg', intdiv((int) filesize($sound), 3)));

        $this->assertSame([FormatValidation::STATUS_FAILED, 'invalid', 'imagemagick'], [$outcome['status'], $outcome['details']['result'], $outcome['details']['tool']]);
        $this->assertStringContainsString('Premature end of JPEG file', implode("\n", $outcome['details']['errors']));
    }

    public function test_a_jpeg_without_its_end_marker_is_invalid(): void
    {
        $this->requireTool('identify');
        $sound = $this->photo('photo.jpg');

        $outcome = $this->validation()->validate($this->cut($sound, 'no-end.jpg', (int) filesize($sound) - 2));

        $this->assertSame(FormatValidation::STATUS_FAILED, $outcome['status']);
    }

    /**
     * Zero bytes after the end marker (anton#837) and superfluous bytes
     * before a marker leave the image whole: valid, the latter with its
     * warning.
     */
    public function test_bytes_beside_a_whole_jpeg_do_not_make_it_invalid(): void
    {
        $this->requireTool('identify');
        $sound = $this->photo('photo.jpg');
        $padded = $this->workDir.'/padded.jpg';
        file_put_contents($padded, file_get_contents($sound).str_repeat("\0", 100000));

        $outcome = $this->validation()->validate($padded);
        $this->assertSame([FormatValidation::STATUS_OK, 'valid'], [$outcome['status'], $outcome['details']['result']]);

        $bytes = (string) file_get_contents($sound);
        $sos = strpos($bytes, "\xFF\xDA");
        $this->assertIsInt($sos);
        $extraneous = $this->workDir.'/extraneous.jpg';
        file_put_contents($extraneous, substr($bytes, 0, $sos)."\x00\x00\x00".substr($bytes, $sos));

        $outcome = $this->validation()->validate($extraneous);
        $this->assertSame(FormatValidation::STATUS_OK, $outcome['status']);
        $this->assertStringContainsString('extraneous bytes', implode("\n", $outcome['details']['warnings'] ?? []));
    }

    public function test_a_pdf_is_checked_with_qpdf(): void
    {
        $this->requireTool('qpdf');

        $this->assertSame(FormatValidation::STATUS_OK, $this->validation()->validate($this->fixture('correct.pdf', 'letter.pdf'))['status']);

        $broken = $this->validation()->validate($this->fixture('corrupted-pdf.pdf', 'broken.pdf'));
        $this->assertSame(FormatValidation::STATUS_FAILED, $broken['status']);
        $this->assertSame('qpdf', $broken['details']['tool']);
    }

    public function test_a_sound_pdf_with_embedded_fonts_carries_no_risks(): void
    {
        $this->requireTool('qpdf');
        $this->requireTool('pdffonts');

        $outcome = $this->validation()->validate($this->fixture('correct.pdf', 'letter.pdf'));

        // Its one font, the OCR layer's, is embedded; the scan is CCITT G4.
        $this->assertArrayNotHasKey('risks', $outcome['details']);
    }

    public function test_jbig2_images_are_a_risk(): void
    {
        $this->requireTool('qpdf');
        $this->requireTool('pdfimages');

        $outcome = $this->validation()->validate($this->fixture('jbig2.pdf', 'scan.pdf'));

        // Lossy JBIG2 may swap characters by pattern matching (anton#713).
        $this->assertSame(FormatValidation::STATUS_OK, $outcome['status']);
        $this->assertSame(['JBIG2 images (1)'], $outcome['details']['risks']);
    }

    public function test_fonts_not_embedded_are_a_risk_not_an_invalid_file(): void
    {
        $this->requireTool('qpdf');
        $this->requireTool('pdffonts');

        $outcome = $this->validation()->validate($this->pdfWithoutEmbeddedFont());

        $this->assertSame(FormatValidation::STATUS_OK, $outcome['status'], 'it renders today: a warning, never invalid (anton#682)');
        $this->assertSame(['fonts not embedded: Helvetica'], $outcome['details']['risks']);
    }

    public function test_actions_that_reach_outside_the_file_are_risks(): void
    {
        $this->requireTool('qpdf');

        $outcome = $this->validation()->validate($this->pdfWithActions());

        $this->assertSame(FormatValidation::STATUS_OK, $outcome['status'], 'a link is a dependency, not damage (anton#682)');
        $this->assertSame([
            'launch action (starts a program) (1)',
            'links to other files (1)',
            'links to the web (2)',
        ], $outcome['details']['risks']);
    }

    /**
     * A scan with an invisible OCR layer in a font not embedded: the font is
     * never shown, so it is no risk (anton#694). Visible text in a missing
     * font keeps the warning, as does a missing mutool.
     */
    public function test_fonts_only_in_invisible_text_are_no_risk(): void
    {
        $this->requireTool('qpdf');
        $this->requireTool('pdffonts');
        $this->requireTool('mutool');

        $invisible = $this->validation()->validate($this->pdfWithoutEmbeddedFont('BT 3 Tr /F1 24 Tf 20 100 Td (Hello) Tj ET'));
        $this->assertArrayNotHasKey('risks', $invisible['details']);

        $mixed = $this->validation()->validate($this->pdfWithoutEmbeddedFont('BT 3 Tr /F1 24 Tf 20 100 Td (Hello) Tj ET BT 0 Tr /F1 12 Tf 20 50 Td (Hi) Tj ET'));
        $this->assertSame(['fonts not embedded: Helvetica'], $mixed['details']['risks']);

        Tools::configure(['mutool' => $this->workDir.'/no-mutool']);
        $withoutMutool = $this->validation()->validate($this->pdfWithoutEmbeddedFont('BT 3 Tr /F1 24 Tf 20 100 Td (Hello) Tj ET'));
        $this->assertSame(['fonts not embedded: Helvetica'], $withoutMutool['details']['risks'], 'without MuPDF nothing tells the layers apart');
    }

    public function test_encryption_and_a_password_are_risks(): void
    {
        $this->requireTool('qpdf');
        $this->requireTool('pdfinfo');
        $plain = $this->pdfWithoutEmbeddedFont();

        $encrypted = $this->workDir.'/encrypted.pdf';
        exec('qpdf --encrypt "" owner 256 -- '.escapeshellarg($plain).' '.escapeshellarg($encrypted));
        $risks = $this->validation()->validate($encrypted)['details']['risks'];
        $this->assertStringStartsWith('encrypted (', $risks[0]);

        $protected = $this->workDir.'/protected.pdf';
        exec('qpdf --encrypt secret owner 256 -- '.escapeshellarg($plain).' '.escapeshellarg($protected));
        $outcome = $this->validation()->validate($protected);
        $this->assertSame(['password protected'], $outcome['details']['risks']);
        $this->assertSame(FormatValidation::STATUS_FAILED, $outcome['status'], 'qpdf cannot read it without the password');
    }

    public function test_a_claimed_pdfa_without_verapdf_is_recorded_as_not_verified(): void
    {
        $this->requireTool('qpdf');
        Tools::configure(['verapdf' => $this->workDir.'/no-verapdf']);

        $outcome = $this->validation()->validate($this->pdfa());

        $this->assertSame(FormatValidation::STATUS_OK, $outcome['status']);
        $this->assertSame(['verified' => false, 'reason' => 'veraPDF not installed', 'claimed' => '2b'], $outcome['details']['pdfa']);
    }

    /**
     * Claimed PDF/A and not compliant, but whole and readable: a warning
     * (anton#694). The verdict stays in details.pdfa.
     */
    public function test_a_pdfa_verapdf_rejects_is_valid_with_a_warning(): void
    {
        $this->requireTool('qpdf');
        $this->fakeVeraPdf('FAIL');

        $outcome = $this->validation()->validate($this->pdfa());

        $this->assertSame(FormatValidation::STATUS_OK, $outcome['status']);
        $this->assertSame('valid', $outcome['details']['result']);
        $this->assertSame(['verified' => true, 'compliant' => false, 'tool' => 'verapdf', 'version' => '1.26.2', 'claimed' => '2b'], $outcome['details']['pdfa']);
        $this->assertContains('not compliant with PDF/A-2b (veraPDF)', $outcome['details']['warnings']);
        $this->assertArrayNotHasKey('errors', $outcome['details']);
    }

    public function test_a_pdfa_verapdf_accepts_stays_valid(): void
    {
        $this->requireTool('qpdf');
        $this->fakeVeraPdf('PASS');

        $outcome = $this->validation()->validate($this->pdfa());

        $this->assertSame(FormatValidation::STATUS_OK, $outcome['status']);
        $this->assertTrue($outcome['details']['pdfa']['compliant']);
    }

    public function test_video_is_decoded_in_the_deep_check(): void
    {
        $this->requireTool('ffmpeg');
        $video = $this->workDir.'/clip.mp4';
        exec('ffmpeg -v error -f lavfi -i testsrc=duration=3:size=160x120:rate=25 -pix_fmt yuv420p -movflags +faststart '.escapeshellarg($video));
        $half = $this->cut($video, 'half.mp4', intdiv((int) filesize($video), 2));

        $this->assertSame(FormatValidation::STATUS_OK, $this->validation()->validate($video, FormatValidation::DEEP)['status']);

        $outcome = $this->validation()->validate($half, FormatValidation::DEEP);
        $this->assertSame(FormatValidation::STATUS_FAILED, $outcome['status'], 'ffmpeg exits with 0 on decoding errors; its messages decide');
        $this->assertSame('ffmpeg', $outcome['details']['tool']);
    }

    public function test_a_missing_tool_is_not_validated_never_valid(): void
    {
        Tools::configure(['tiffinfo' => $this->workDir.'/no-tiffinfo']);

        $outcome = $this->validation()->validate($this->fixture('lzw.tif', 'scan.tif'));

        $this->assertSame(FormatValidation::STATUS_INFO, $outcome['status']);
        $this->assertSame(['group' => 'tiff', 'depth' => 'quick', 'tool' => 'tiffinfo', 'result' => 'not validated', 'reason' => 'not installed'], $outcome['details']);
    }

    public function test_formats_without_a_validator_get_no_outcome(): void
    {
        $this->assertNull($this->validation()->validate($this->fixture('letter.rtf', 'letter.rtf')));
    }

    public function test_an_extension_that_does_not_fit_the_content_is_a_mismatch(): void
    {
        $png = $this->workDir.'/picture.jpg';
        imagepng(imagecreatetruecolor(4, 4), $png);

        $outcome = $this->validation()->consistency($png, 'jpg', 'fmt/11', 'image/png');

        $this->assertSame(FormatValidation::STATUS_INFO, $outcome['status']);
        $this->assertSame('mismatch', $outcome['details']['result']);
        $this->assertSame([
            'the extension .jpg does not fit the content (image/png)',
            'the extension .jpg does not fit fmt/11 (image/png)',
        ], $outcome['details']['findings']);
    }

    public function test_what_fits_or_cannot_be_judged_is_no_mismatch(): void
    {
        $this->assertNull($this->validation()->consistency($this->fixture('correct.pdf', 'letter.pdf'), 'pdf', 'fmt/276', 'application/pdf'));

        $csv = $this->workDir.'/table.csv';
        file_put_contents($csv, "a,b\n1,2\n");
        $this->assertNull($this->validation()->consistency($csv, 'csv'), 'text/plain for .csv is no contradiction');

        $this->assertNull($this->validation()->consistency($csv, ''), 'no extension, nothing to compare');
    }

    /**
     * PRONOM calls DNG `image/dng`, the extension map `image/x-adobe-dng`
     * (anton#790); a real mismatch stays one.
     */
    public function test_pronoms_name_for_dng_fits_the_extension_and_a_real_mismatch_stays(): void
    {
        $dng = $this->fixture('linear.dng', 'photo.dng');

        $this->assertNull($this->validation()->consistency($dng, 'dng', 'fmt/730', 'image/dng'));
        $this->assertSame(
            ['the extension .dng does not fit fmt/43 (image/jpeg)'],
            $this->validation()->consistency($dng, 'dng', 'fmt/43', 'image/jpeg')['details']['findings'],
        );
    }

    private function validation(): FormatValidation
    {
        return new FormatValidation;
    }

    /**
     * A baseline JPEG like a camera writes, made with GD: the fixtures hold no
     * JPEG large enough to cut inside its image data.
     */
    private function photo(string $name): string
    {
        $image = imagecreatetruecolor(640, 480);
        for ($y = 0; $y < 480; $y++) {
            for ($x = 0; $x < 640; $x++) {
                imagesetpixel($image, $x, $y, (($x * 3) % 256) << 16 | (($y * 5) % 256) << 8 | (($x ^ $y) % 256));
            }
        }
        $path = $this->workDir.'/'.$name;
        imagejpeg($image, $path, 90);

        return $path;
    }

    /** A sound PDF with a PDF/A-2b claim in the bytes, as XMP would carry it. */
    private function pdfa(): string
    {
        $path = $this->fixture('correct.pdf', 'archival.pdf');
        file_put_contents($path, "%<x:xmpmeta><pdfaid:part>2</pdfaid:part><pdfaid:conformance>B</pdfaid:conformance></x:xmpmeta>\n", FILE_APPEND);

        return $path;
    }

    /**
     * A one-page PDF that names Helvetica without embedding it, rebuilt by qpdf
     * so its cross-reference table is sound.
     */
    private function pdfWithoutEmbeddedFont(string $content = 'BT /F1 24 Tf 20 100 Td (Hello) Tj ET'): string
    {
        $raw = $this->workDir.'/raw.pdf';
        file_put_contents($raw, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n"
            ."3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]/Resources<</Font<</F1 4 0 R>>>>/Contents 5 0 R>>endobj\n"
            ."4 0 obj<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>endobj\n"
            .'5 0 obj<</Length '.strlen($content).">>stream\n{$content}\nendstream endobj\n"
            ."trailer<</Size 6/Root 1 0 R>>\n%%EOF\n");
        $pdf = $this->workDir.'/nofont-'.md5($content).'.pdf';
        exec('qpdf '.escapeshellarg($raw).' '.escapeshellarg($pdf).' 2>/dev/null');
        $this->assertFileExists($pdf);

        return $pdf;
    }

    /**
     * A one-page PDF that opens with a launch action and carries a link to
     * another file and two links to the web, packed into object streams by
     * qpdf, where a plain byte search would not see them.
     */
    private function pdfWithActions(): string
    {
        $raw = $this->workDir.'/raw-actions.pdf';
        file_put_contents($raw, "%PDF-1.5\n1 0 obj<</Type/Catalog/Pages 2 0 R/OpenAction 7 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n"
            ."3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]/Annots[4 0 R 5 0 R 6 0 R]>>endobj\n"
            ."4 0 obj<</Type/Annot/Subtype/Link/Rect[0 0 50 50]/A<</S/URI/URI(https://example.org/)>>>>endobj\n"
            ."5 0 obj<</Type/Annot/Subtype/Link/Rect[0 60 50 110]/A<</S/URI/URI(https://example.org/b)>>>>endobj\n"
            ."6 0 obj<</Type/Annot/Subtype/Link/Rect[60 0 110 50]/A<</S/GoToR/F(other.pdf)/D[0/Fit]>>>>endobj\n"
            ."7 0 obj<</S/Launch/F(calc.exe)>>endobj\n"
            ."trailer<</Size 8/Root 1 0 R>>\n%%EOF\n");
        $pdf = $this->workDir.'/actions.pdf';
        exec('qpdf --object-streams=generate '.escapeshellarg($raw).' '.escapeshellarg($pdf).' 2>/dev/null');
        $this->assertFileExists($pdf);

        return $pdf;
    }

    private function fakeVeraPdf(string $verdict): void
    {
        $script = $this->workDir.'/verapdf';
        file_put_contents($script, "#!/bin/sh\nif [ \"\$1\" = \"--version\" ]; then echo 'veraPDF 1.26.2'; exit 0; fi\necho \"{$verdict} \$5 2b\"\n");
        chmod($script, 0755);
        Tools::configure(['verapdf' => $script]);
    }
}
