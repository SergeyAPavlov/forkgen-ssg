<?php

declare(strict_types=1);

namespace ForkGen\Gallery;

/**
 * Image files of the gallery loader (docs/spec.md, section 34): which source files are
 * pictures and which extension an output file gets.
 *
 * The set of formats is the set of image fields of section 33 (jpg, jpeg, png, gif, webp),
 * so every picture the loader writes is a field of the record template.
 */
final class ImageFile
{
    public const EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /**
     * Whether a file name ends with an image extension (case-insensitive: source files are
     * not content names and follow the camera, not section 3.1).
     */
    public static function isImage(string $name): bool
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }

    /**
     * Extension of an output file: "jpg" for "format: jpg", the source extension lowercased
     * for "format: keep" (a ".jpeg" source stays ".jpeg").
     */
    public static function extension(string $source, string $format): string
    {
        if ($format === 'jpg') {
            return 'jpg';
        }

        return strtolower(pathinfo($source, PATHINFO_EXTENSION));
    }

    /**
     * Fits a picture into the box $maxWidth x $maxHeight without upscaling (section 34):
     * a null bound is ignored, a picture that fits keeps its size, the aspect ratio is kept
     * by rounding the long side.
     *
     * @return array{int, int}
     */
    public static function fit(int $width, int $height, ?int $maxWidth, ?int $maxHeight): array
    {
        $scale = 1.0;

        if ($maxWidth !== null && $maxWidth > 0) {
            $scale = min($scale, $maxWidth / $width);
        }

        if ($maxHeight !== null && $maxHeight > 0) {
            $scale = min($scale, $maxHeight / $height);
        }

        if ($scale >= 1.0) {
            return [$width, $height];
        }

        return [max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale))];
    }

    /**
     * "#rgb" or "#rrggbb" as three 0-255 channels; the plan validates the form.
     *
     * @return array{int<0, 255>, int<0, 255>, int<0, 255>}
     */
    public static function rgb(string $background): array
    {
        $hex = ltrim($background, '#');

        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        return [
            min(255, max(0, (int) hexdec(substr($hex, 0, 2)))),
            min(255, max(0, (int) hexdec(substr($hex, 2, 2)))),
            min(255, max(0, (int) hexdec(substr($hex, 4, 2)))),
        ];
    }
}
