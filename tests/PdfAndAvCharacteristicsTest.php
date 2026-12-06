<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation\Tests;

use KraenzleRitter\FormatValidation\AvCharacteristics;
use KraenzleRitter\FormatValidation\FormatValidation;
use KraenzleRitter\FormatValidation\PdfCharacteristics;

/**
 * What a PDF is made of (anton#713) and the essential characteristics of
 * audio and video (anton#717), ported from Anton's PdfCharacteristicsTest and
 * AvCharacteristicsTest.
 */
final class PdfAndAvCharacteristicsTest extends TestCase
{
    public function test_a_scan_with_an_ocr_layer(): void
    {
        $this->requirePoppler();

        $measured = (new PdfCharacteristics)->measure($this->fixture('correct.pdf'), 60);

        $this->assertSame(PdfCharacteristics::Command, $measured['command']);
        $this->assertSame('poppler', $measured['tool']);
        $this->assertNotEmpty($measured['version']);
        $this->assertSame([
            'pdf_version' => '1.5',
            'pages' => 2,
            'page_size' => '148 × 85 mm',
            'page_sizes' => 1,
            'landscape_pages' => 2,
            'rotated_pages' => 0,
            'fonts' => 1,
            'fonts_without_unicode' => 0,
            'images' => 2,
            'jbig2_images' => 0,
            'embedded_files' => 0,
            'annotations' => 0,
            'form_fields' => 0,
        ], $measured['facts']);
    }

    public function test_an_embedded_file_and_a_rotated_page(): void
    {
        $this->requirePoppler();
        $xml = $this->file('data.xml', "<a/>\n");
        $pdf = $this->workDir.'/attached.pdf';
        exec('qpdf '.escapeshellarg($this->fixture('correct.pdf')).' --add-attachment '.escapeshellarg($xml).' -- --rotate=+90:1 '.escapeshellarg($pdf).' 2>&1', $output, $exit);
        $this->assertFileExists($pdf, 'qpdf exit '.$exit.': '.implode("\n", $output));

        $facts = (new PdfCharacteristics)->measure($pdf, 60)['facts'];

        $this->assertSame([1, 'xml'], [$facts['embedded_files'], $facts['embedded_types']]);
        $this->assertSame([1, 1, 2], [$facts['rotated_pages'], $facts['landscape_pages'], $facts['page_sizes']], 'the turned page reads 85 × 148');

        $outcome = (new FormatValidation)->validate($pdf);
        $this->assertContains('embedded files (1: xml)', $outcome['details']['risks']);
        $this->assertSame(PdfCharacteristics::Command, $outcome['details']['characteristics']['command'], 'the validation hands them on');
        $this->assertArrayNotHasKey('actions', $outcome['details']['characteristics']);
    }

    public function test_links_are_annotations_and_actions(): void
    {
        $this->requirePoppler();
        $raw = $this->file('raw-links.pdf', "%PDF-1.5\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n"
            ."3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 842 595]/Annots[4 0 R 5 0 R]>>endobj\n"
            ."4 0 obj<</Type/Annot/Subtype/Link/Rect[0 0 50 50]/A<</S/URI/URI(https://example.org/)>>>>endobj\n"
            ."5 0 obj<</Type/Annot/Subtype/Highlight/Rect[60 0 110 50]/QuadPoints[60 50 110 50 60 0 110 0]>>endobj\n"
            ."trailer<</Size 6/Root 1 0 R>>\n%%EOF\n");
        $pdf = $this->workDir.'/links.pdf';
        exec('qpdf --object-streams=generate '.escapeshellarg($raw).' '.escapeshellarg($pdf).' 2>/dev/null');

        $measured = (new PdfCharacteristics)->measure($pdf, 60);

        $this->assertSame(2, $measured['facts']['annotations']);
        $this->assertSame(0, $measured['facts']['form_fields']);
        $this->assertSame(['Launch' => 0, 'GoToR' => 0, 'URI' => 1], $measured['actions']);
        $this->assertSame([1, '297 × 210 mm'], [$measured['facts']['landscape_pages'], $measured['facts']['page_size']]);
    }

    public function test_a_film_is_measured_stream_by_stream(): void
    {
        $this->requireTool('ffmpeg');
        $film = $this->sample('film.mkv', ['-f', 'lavfi', '-i', 'testsrc=size=320x240:rate=25:duration=2', '-f', 'lavfi', '-i', 'sine=duration=2:sample_rate=48000', '-ac', '2', '-c:v', 'ffv1', '-pix_fmt', 'yuv422p10le', '-c:a', 'flac']);

        $measured = (new AvCharacteristics)->measure($film, 60);

        $this->assertSame(['av_characteristics', 'ffprobe'], [$measured['command'], $measured['tool']]);
        $this->assertNotEmpty($measured['version']);
        $facts = $measured['facts'];
        $this->assertSame('Matroska / WebM', $facts['container']);
        $this->assertEqualsWithDelta(2.0, $facts['duration'], 0.1);
        $this->assertSame([1, 1, 0, 0], [$facts['video_streams'], $facts['audio_streams'], $facts['subtitle_streams'], $facts['data_streams']]);
        $this->assertSame(['ffv1', 320, 240, '4:3', 25.0, 'yuv422p10le', 10], [$facts['video_codec'], $facts['width'], $facts['height'], $facts['display_aspect_ratio'], $facts['frame_rate'], $facts['pixel_format'], $facts['video_bits']]);
        $this->assertSame(['flac', 2, 'stereo', 48000], [$facts['audio_codec'], $facts['channels'], $facts['channel_layout'], $facts['sample_rate']]);
        $this->assertSame('0 video ffv1 320×240; 1 audio flac 2 ch 48000 Hz', $facts['streams']);
        $this->assertGreaterThan(0, $facts['bit_rate']);
    }

    public function test_the_bit_depth_of_sound_comes_from_the_sample_format_where_ffprobe_says_nothing_else(): void
    {
        $facts = AvCharacteristics::facts([
            'format' => ['format_name' => 'mp3', 'duration' => '3.0', 'bit_rate' => '128542'],
            'streams' => [
                ['index' => 0, 'codec_type' => 'audio', 'codec_name' => 'mp3', 'channels' => 2, 'sample_rate' => '44100', 'sample_fmt' => 'fltp', 'bits_per_sample' => 0, 'bit_rate' => '128000'],
                ['index' => 1, 'codec_type' => 'video', 'codec_name' => 'png', 'disposition' => ['attached_pic' => 1]],
            ],
        ]);

        $this->assertSame(32, $facts['audio_bits']);
        $this->assertSame([128542, 128000], [$facts['bit_rate'], $facts['audio_bit_rate']]);
        $this->assertSame(0, $facts['video_streams'], 'a cover picture is no film');
        $this->assertArrayNotHasKey('video_codec', $facts);
    }

    private function requirePoppler(): void
    {
        foreach (['qpdf', 'pdfinfo', 'pdffonts', 'pdfimages', 'pdfdetach'] as $tool) {
            $this->requireTool($tool);
        }
    }

    /**
     * @param  list<string>  $arguments
     */
    private function sample(string $name, array $arguments): string
    {
        $path = $this->workDir.'/'.$name;
        exec(implode(' ', array_map('escapeshellarg', ['ffmpeg', '-v', 'error', ...$arguments, $path])).' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));

        return $path;
    }
}
