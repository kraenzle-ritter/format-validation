<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation;

use Symfony\Component\Mime\MimeTypes;

/**
 * Audio and video formats finfo names wrongly or not at all (anton#718).
 *
 * - Matroska audio (MKA) is `video/x-matroska` to finfo, as a film is.
 * - An MPEG transport stream (TS, M2TS) is `application/octet-stream`; the
 *   libmagic bundled with PHP 8.5 knows it, but as `video/MP2T` (anton#759).
 * - Windows Media audio (WMA) is `video/x-ms-asf`, as its video is.
 * - MXF is `application/mxf`, a video all the same.
 *
 * The extension decides where the content leaves it open. And the upload
 * keeps the extension it was given where the content allows it: an OGG
 * stays .ogg and an Opus .opus rather than both becoming .oga, an MKA does
 * not turn into .mkv.
 */
final class AvFormats
{
    /** Extension → MIME type, where finfo's answer is not the format. */
    public const Types = [
        'mka' => 'audio/x-matroska',
        'ts' => 'video/mp2t',
        'm2ts' => 'video/mp2t',
        'mts' => 'video/mp2t',
        'wma' => 'audio/x-ms-wma',
    ];

    /** What finfo says about these, by extension. */
    private const Said = [
        'mka' => ['video/x-matroska', 'application/octet-stream'],
        'ts' => ['application/octet-stream', 'video/MP2T'],
        'm2ts' => ['application/octet-stream', 'video/MP2T'],
        'mts' => ['application/octet-stream', 'video/MP2T'],
        'wma' => ['video/x-ms-asf', 'application/octet-stream'],
    ];

    /** MIME types outside audio/ and video/ that are video. */
    public const VideoOutsideVideo = ['application/mxf'];

    public static function refine(?string $mime, ?string $extension): ?string
    {
        $extension = strtolower(ltrim((string) $extension, '.'));

        return isset(self::Types[$extension]) && ($mime === null || in_array($mime, self::Said[$extension], true))
            ? self::Types[$extension]
            : $mime;
    }

    /**
     * The media collection of a MIME type: `audio` or `video`, and MXF a
     * video; null for anything else.
     */
    public static function collection(?string $mime): ?string
    {
        return match (true) {
            $mime === null => null,
            str_starts_with($mime, 'audio/') => 'audio',
            str_starts_with($mime, 'video/'), in_array($mime, self::VideoOutsideVideo, true) => 'video',
            default => null,
        };
    }

    /**
     * Whether the upload keeps the extension it was given rather than the
     * one the content suggests: where the extension names the format the
     * content leaves open, or is one of those the content's type is known
     * by.
     */
    public static function keepsExtension(?string $mime, string $extension): bool
    {
        $extension = strtolower(ltrim($extension, '.'));
        if ($extension === '' || self::collection(self::refine($mime, $extension)) === null) {
            return false;
        }

        return self::refine($mime, $extension) !== $mime
            || ($mime !== null && in_array($extension, MimeTypes::getDefault()->getExtensions($mime), true));
    }
}
