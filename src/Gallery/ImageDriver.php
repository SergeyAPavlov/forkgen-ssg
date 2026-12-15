<?php

declare(strict_types=1);

namespace ForkGen\Gallery;

/**
 * Raster operations of the gallery loader (docs/spec.md, section 34): reading the size of a
 * picture and rendering it into bytes with the EXIF orientation applied.
 *
 * The loader on its own needs no image extension: the drivers "gd" and "imagick" are used
 * only when the "forkgen-gallery" command runs, so the build stays free of extensions.
 * Tests use a fake driver of their own (tests/Gallery/FakeDriver.php).
 */
interface ImageDriver
{
    /**
     * Name of the driver for the report: "gd" or "imagick".
     */
    public function name(): string;

    /**
     * Pixel size of the picture as it is seen after the EXIF orientation is applied.
     *
     * @throws \ForkGen\Exceptions\ForkGenException when the file is not a readable image
     *
     * @return array{int, int} width and height
     */
    public function dimensions(string $file): array;

    /**
     * Renders the picture: the EXIF orientation is applied, metadata is stripped, the image
     * is fitted into the box $maxWidth x $maxHeight without upscaling (null bounds are
     * ignored) and encoded as JPEG ("jpg") or in the source format ("keep": png, webp; gif
     * is copied as is, it is not resized). Transparency of a JPEG result is flattened onto
     * $background ("#rrggbb").
     *
     * @throws \ForkGen\Exceptions\ForkGenException when the file cannot be read or encoded
     *
     * @return array{bytes: string, width: int, height: int}
     */
    public function render(
        string $file,
        ?int $maxWidth,
        ?int $maxHeight,
        string $format,
        int $quality,
        string $background,
    ): array;
}
