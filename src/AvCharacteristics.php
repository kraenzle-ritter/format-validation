<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * The essential characteristics of audio and video after NARA (anton#717, NDSA
 * Cn-1.1), measured by ffprobe and kept in the object's
 * `metadata/characteristics.json`, as those of a PDF are.
 *
 * The facts are flat, as every characterisation's are: container, duration
 * and overall bit rate; the number of video, audio, subtitle and data
 * streams; of the first video stream codec, size, pixel and display aspect
 * ratio, frame rate, field order, pixel format (bit depth and chroma
 * subsampling), colour space, primaries and transfer and bit rate; of the
 * first audio stream codec, channels and their layout, sample rate, bit
 * depth and bit rate. `streams` says every stream in a line, for a file with
 * more than one of a kind.
 */
final class AvCharacteristics
{
    public const Command = 'av_characteristics';

    /** ffprobe's sample formats → bits per sample, where it does not say. */
    private const SampleBits = ['u8' => 8, 'u8p' => 8, 's16' => 16, 's16p' => 16, 's32' => 32, 's32p' => 32, 's64' => 64, 's64p' => 64, 'flt' => 32, 'fltp' => 32, 'dbl' => 64, 'dblp' => 64];

    /** ffprobe's version, once per instance; false: not asked yet. */
    private string|false|null $version = false;

    /**
     * @return array{command: string, tool: string, version: string|null, facts: array<string, scalar|null>}|null null when ffprobe is missing or cannot read the file
     */
    public function measure(string $path, int $timeout): ?array
    {
        $ffprobe = self::binary();
        if ($ffprobe === null) {
            return null;
        }

        $process = new Process([$ffprobe, '-v', 'error', '-show_format', '-show_streams', '-of', 'json', $path]);
        $process->setTimeout(max(1, $timeout));

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return null;
        }

        $data = json_decode($process->getOutput(), true);
        if (! $process->isSuccessful() || ! is_array($data)) {
            return null;
        }

        return [
            'command' => self::Command,
            'tool' => 'ffprobe',
            'version' => $this->version($ffprobe),
            'facts' => array_filter(self::facts($data), fn (mixed $value): bool => $value !== null && $value !== ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  ffprobe's JSON
     * @return array<string, scalar|null>
     */
    public static function facts(array $data): array
    {
        $format = is_array($data['format'] ?? null) ? $data['format'] : [];
        $streams = array_values(array_filter((array) ($data['streams'] ?? []), 'is_array'));
        $of = fn (string $type): array => array_values(array_filter($streams, fn (array $stream): bool => ($stream['codec_type'] ?? null) === $type));

        // A cover picture in an audio file is a video stream to ffprobe; it is no film.
        $video = array_values(array_filter($of('video'), fn (array $stream): bool => ! (int) ($stream['disposition']['attached_pic'] ?? 0)));
        $audio = $of('audio');

        $facts = [
            'container' => self::string($format['format_long_name'] ?? $format['format_name'] ?? null),
            'duration' => isset($format['duration']) && is_numeric($format['duration']) ? round((float) $format['duration'], 3) : null,
            'bit_rate' => self::bitRate($format),
            'video_streams' => count($video),
            'audio_streams' => count($audio),
            'subtitle_streams' => count($of('subtitle')),
            'data_streams' => count($of('data')),
        ];

        if (($first = $video[0] ?? null) !== null) {
            $facts += [
                'video_codec' => self::string($first['codec_name'] ?? null),
                'width' => isset($first['width']) ? (int) $first['width'] : null,
                'height' => isset($first['height']) ? (int) $first['height'] : null,
                'sample_aspect_ratio' => self::ratio($first['sample_aspect_ratio'] ?? null),
                'display_aspect_ratio' => self::ratio($first['display_aspect_ratio'] ?? null),
                'frame_rate' => self::rate($first['avg_frame_rate'] ?? null) ?? self::rate($first['r_frame_rate'] ?? null),
                'field_order' => self::string($first['field_order'] ?? null),
                'pixel_format' => self::string($first['pix_fmt'] ?? null),
                'video_bits' => isset($first['bits_per_raw_sample']) && is_numeric($first['bits_per_raw_sample']) ? (int) $first['bits_per_raw_sample'] : null,
                'color_space' => self::string($first['color_space'] ?? null),
                'color_primaries' => self::string($first['color_primaries'] ?? null),
                'color_transfer' => self::string($first['color_transfer'] ?? null),
                'video_bit_rate' => self::bitRate($first),
            ];
        }

        if (($first = $audio[0] ?? null) !== null) {
            $bits = isset($first['bits_per_raw_sample']) && is_numeric($first['bits_per_raw_sample']) && (int) $first['bits_per_raw_sample'] > 0
                ? (int) $first['bits_per_raw_sample']
                : (isset($first['bits_per_sample']) && (int) $first['bits_per_sample'] > 0 ? (int) $first['bits_per_sample'] : (self::SampleBits[(string) ($first['sample_fmt'] ?? '')] ?? null));
            $facts += [
                'audio_codec' => self::string($first['codec_name'] ?? null),
                'channels' => isset($first['channels']) ? (int) $first['channels'] : null,
                'channel_layout' => self::string($first['channel_layout'] ?? null),
                'sample_rate' => isset($first['sample_rate']) && is_numeric($first['sample_rate']) ? (int) $first['sample_rate'] : null,
                'audio_bits' => $bits,
                'audio_bit_rate' => self::bitRate($first),
            ];
        }

        if (count($streams) > 1) {
            $facts['streams'] = implode('; ', array_map(self::describe(...), $streams));
        }

        return $facts;
    }

    /**
     * One stream in a few words: «0 video ffv1 160×120», «1 audio flac 2 ch 48000 Hz».
     *
     * @param  array<string, mixed>  $stream
     */
    private static function describe(array $stream): string
    {
        $type = (string) ($stream['codec_type'] ?? '?');
        $words = [(string) ($stream['index'] ?? '?'), $type, (string) ($stream['codec_name'] ?? '?')];
        if ($type === 'video' && isset($stream['width'], $stream['height'])) {
            $words[] = $stream['width'].'×'.$stream['height'];
        }
        if ($type === 'audio') {
            $words[] = ($stream['channels'] ?? '?').' ch';
            $words[] = ($stream['sample_rate'] ?? '?').' Hz';
        }
        $language = $stream['tags']['language'] ?? null;
        if (is_string($language) && $language !== '' && $language !== 'und') {
            $words[] = $language;
        }

        return implode(' ', $words);
    }

    /**
     * Bits per second of the file or a stream, where ffprobe knows them (not
     * for every stream of a Matroska file, for instance).
     *
     * @param  array<string, mixed>  $of
     */
    private static function bitRate(array $of): ?int
    {
        return isset($of['bit_rate']) && is_numeric($of['bit_rate']) && (int) $of['bit_rate'] > 0 ? (int) $of['bit_rate'] : null;
    }

    private static function rate(mixed $rate): ?float
    {
        if (! is_string($rate) || ! preg_match('#^(\d+)/(\d+)$#', $rate, $match) || (int) $match[2] === 0 || (int) $match[1] === 0) {
            return null;
        }

        return round((int) $match[1] / (int) $match[2], 3);
    }

    private static function ratio(mixed $ratio): ?string
    {
        return is_string($ratio) && preg_match('#^\d+:\d+$#', $ratio) === 1 && $ratio !== '0:1' ? $ratio : null;
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && $value !== 'unknown' ? $value : null;
    }

    private function version(string $ffprobe): ?string
    {
        if ($this->version !== false) {
            return $this->version;
        }
        $process = new Process([$ffprobe, '-version']);
        $process->setTimeout(30);
        $process->run();

        return $this->version = preg_match('/ffprobe version (\S+)/', $process->getOutput(), $match) === 1 ? $match[1] : null;
    }

    private static function binary(): ?string
    {
        return Tools::find('ffprobe');
    }
}
