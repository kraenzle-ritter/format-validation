<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation\Tests;

use KraenzleRitter\FormatValidation\AvFormats;
use KraenzleRitter\FormatValidation\CameraRaw;
use KraenzleRitter\FormatValidation\FormatValidation;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Images ImageMagick decodes, camera raw (anton#711) and audio and video
 * finfo names wrongly (anton#718), ported from Anton's ImageFormatsTest and
 * AudioVideoFormatsTest: the group a file is validated in, and the type its
 * extension names where the content leaves it open.
 */
final class ImageAndAvFormatsTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> fixture, validation group */
    public static function images(): array
    {
        return [
            'JPEG 2000' => ['photo.jp2', 'image'],
            'BMP' => ['photo.bmp', 'image'],
            'HEIC' => ['photo.heic', 'image'],
            'DNG' => ['linear.dng', 'raw'],
        ];
    }

    #[DataProvider('images')]
    public function test_the_image_is_validated_by_imagemagick(string $fixture, string $group): void
    {
        $this->requireTool('magick');

        $outcome = (new FormatValidation)->validate($this->fixture($fixture, $fixture));

        $this->assertSame(FormatValidation::STATUS_OK, $outcome['status']);
        $this->assertSame([$group, 'imagemagick', 'valid'], [$outcome['details']['group'], $outcome['details']['tool'], $outcome['details']['result']]);
        $this->assertNull((new FormatValidation)->consistency($this->fixture($fixture, $fixture), pathinfo($fixture, PATHINFO_EXTENSION)), 'the extension fits what the file is');
    }

    /** @return array<string, array{0: string}> */
    public static function truncatable(): array
    {
        return ['JPEG 2000' => ['photo.jp2'], 'HEIC' => ['photo.heic'], 'DNG' => ['linear.dng']];
    }

    #[DataProvider('truncatable')]
    public function test_a_file_cut_short_is_invalid(string $fixture): void
    {
        $this->requireTool('magick');
        $path = $this->truncated($fixture, 'broken-'.$fixture, intdiv((int) filesize(self::fixturePath($fixture)), 2));

        $outcome = (new FormatValidation)->validate($path);

        $this->assertSame(FormatValidation::STATUS_FAILED, $outcome['status']);
        $this->assertSame('imagemagick', $outcome['details']['tool']);
    }

    public function test_a_camera_raw_is_never_judged_by_libtiff(): void
    {
        $this->requireTool('magick');

        $outcome = (new FormatValidation)->validate($this->fixture('linear.dng', 'photo.nef'), FormatValidation::DEEP);

        $this->assertSame(['raw', 'imagemagick'], [$outcome['details']['group'], $outcome['details']['tool']]);
    }

    public function test_the_extension_can_be_given_where_the_path_does_not_carry_it(): void
    {
        $this->requireTool('magick');
        $nameless = $this->fixture('linear.dng', 'fetched-copy');

        $this->assertSame('tiff', (new FormatValidation)->validate($nameless)['details']['group'] ?? null);
        $this->assertSame('raw', (new FormatValidation)->validate($nameless, FormatValidation::QUICK, null, 'dng')['details']['group']);
    }

    /** @return array<string, array{0: string|null, 1: string, 2: string|null}> */
    public static function refinements(): array
    {
        return [
            'DNG finfo calls TIFF' => ['image/tiff', 'DNG', 'image/x-adobe-dng'],
            'CR3 finfo does not know' => ['application/octet-stream', 'cr3', 'image/x-canon-cr3'],
            'X3F under finfo\'s own name' => ['image/x-x3f', 'x3f', 'image/x-sigma-x3f'],
            'CR2 finfo names' => ['image/x-canon-cr2', 'cr2', 'image/x-canon-cr2'],
            'a TIFF is a TIFF' => ['image/tiff', 'tif', 'image/tiff'],
            'a PDF named .nef stays a PDF' => ['application/pdf', 'nef', 'application/pdf'],
            'no content, no extension' => [null, '', null],
        ];
    }

    #[DataProvider('refinements')]
    public function test_the_extension_names_a_camera_raw_where_the_content_does_not(?string $content, string $extension, ?string $expected): void
    {
        $this->assertSame($expected, CameraRaw::refine($content, $extension));
    }

    public function test_the_extension_decides_an_av_format_only_where_the_content_leaves_it_open(): void
    {
        $this->assertSame('audio/x-matroska', AvFormats::refine('video/x-matroska', 'mka'));
        $this->assertSame('video/x-matroska', AvFormats::refine('video/x-matroska', 'mkv'));
        $this->assertSame('video/mp2t', AvFormats::refine('application/octet-stream', 'ts'));
        $this->assertSame('video/mp2t', AvFormats::refine('video/MP2T', 'ts'), 'the libmagic of PHP 8.5 (anton#759)');
        $this->assertSame('text/plain', AvFormats::refine('text/plain', 'ts'), 'a TypeScript file stays text');
        $this->assertSame('video', AvFormats::collection('application/mxf'));
        $this->assertFalse(AvFormats::keepsExtension('image/jpeg', 'jpeg'), 'images are not touched');
    }

    /** @return array<string, array{0: string, 1: list<string>}> file, ffmpeg options */
    public static function avFormats(): array
    {
        return [
            'FLAC' => ['a.flac', []],
            'MKA' => ['a.mka', ['-c:a', 'flac']],
            'WAV 24 bit' => ['a.wav', ['-c:a', 'pcm_s24le']],
            'MKV FFV1' => ['v.mkv', ['-c:v', 'ffv1', '-c:a', 'flac']],
            'MXF' => ['v.mxf', ['-c:v', 'mpeg2video', '-c:a', 'pcm_s16le', '-ar', '48000']],
            'MPEG-TS' => ['v.ts', ['-c:v', 'mpeg2video', '-c:a', 'mp2']],
        ];
    }

    /**
     * @param  list<string>  $options
     */
    #[DataProvider('avFormats')]
    public function test_audio_and_video_are_validated_with_ffprobe_and_measured(string $file, array $options): void
    {
        $this->requireTool('ffmpeg');
        $video = str_starts_with($file, 'v.');
        $inputs = $video
            ? ['-f', 'lavfi', '-i', 'testsrc=size=160x120:rate=25:duration=1', '-f', 'lavfi', '-i', 'sine=duration=1']
            : ['-f', 'lavfi', '-i', 'sine=duration=1'];
        $path = $this->workDir.'/'.$file;
        exec(implode(' ', array_map('escapeshellarg', ['ffmpeg', '-v', 'error', ...$inputs, ...$options, $path])).' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));

        $outcome = (new FormatValidation)->validate($path);

        $this->assertSame([FormatValidation::STATUS_OK, 'av', 'ffprobe'], [$outcome['status'], $outcome['details']['group'], $outcome['details']['tool']]);
        $this->assertSame('av_characteristics', $outcome['details']['characteristics']['command']);
    }
}
