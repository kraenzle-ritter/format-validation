<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation;

/**
 * Camera raw files (anton#711): DNG and the raw formats of the camera makers.
 *
 * Most of them are TIFF inside, so finfo calls a NEF, an ARW or a DNG
 * `image/tiff`, and a CR3 or an RW2 `application/octet-stream`. Read as
 * TIFF they fail libtiff's check and give, at best, the small preview of
 * the first directory. The extension tells them apart: where the content
 * says TIFF, nothing, or another name for the same raw format, the type is
 * the one the extension names.
 */
final class CameraRaw
{
    /** Extension → MIME type, as Symfony's MIME map names them where it does. */
    public const Types = [
        'dng' => 'image/x-adobe-dng',
        'cr2' => 'image/x-canon-cr2',
        'cr3' => 'image/x-canon-cr3',
        'crw' => 'image/x-canon-crw',
        'nef' => 'image/x-nikon-nef',
        'nrw' => 'image/x-nikon-nrw',
        'arw' => 'image/x-sony-arw',
        'srf' => 'image/x-sony-srf',
        'sr2' => 'image/x-sony-sr2',
        'orf' => 'image/x-olympus-orf',
        'raf' => 'image/x-fuji-raf',
        'rw2' => 'image/x-panasonic-rw2',
        'pef' => 'image/x-pentax-pef',
        'srw' => 'image/x-samsung-srw',
        'x3f' => 'image/x-sigma-x3f',
        'iiq' => 'image/x-phaseone-iiq',
        '3fr' => 'image/x-hasselblad-3fr',
    ];

    /** What finfo says about a raw file it does not name as such. */
    private const Unnamed = ['image/tiff', 'application/octet-stream'];

    /**
     * Other names for raw formats, where they differ from {@see Types}:
     * finfo's, and PRONOM's `image/dng` for DNG (fmt/730 and the others,
     * as Siegfried reports it).
     */
    private const Aliases = ['image/x-x3f', 'image/x-panasonic-raw2', 'image/dng'];

    /**
     * @return list<string>
     */
    public static function mimeTypes(): array
    {
        return array_values(array_unique([...array_values(self::Types), ...self::Aliases]));
    }

    public static function isRaw(?string $mime): bool
    {
        return $mime !== null && in_array($mime, self::mimeTypes(), true);
    }

    public static function isRawExtension(?string $extension): bool
    {
        return $extension !== null && isset(self::Types[strtolower(ltrim($extension, '.'))]);
    }

    /**
     * The MIME type of a file, corrected for camera raw: the type its
     * extension names when the content says TIFF, nothing, or raw.
     * Anything else the content says stands.
     */
    public static function refine(?string $mime, ?string $extension): ?string
    {
        $extension = strtolower(ltrim((string) $extension, '.'));
        if (! isset(self::Types[$extension])) {
            return $mime;
        }

        return $mime === null || in_array($mime, self::Unnamed, true) || self::isRaw($mime)
            ? self::Types[$extension]
            : $mime;
    }
}
