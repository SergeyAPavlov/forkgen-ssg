<?php

declare(strict_types=1);

namespace ForkGen\Gallery;

use ForkGen\Exceptions\ForkGenException;

/**
 * GD driver of the gallery loader (docs/spec.md, section 34). The GD functions are called
 * only when the "gd" extension is loaded (DriverFactory checks it), so the class does not
 * make the build depend on the extension.
 *
 * The EXIF orientation is applied by turning the pixels (imagerotate / imageflip), the
 * metadata disappears because every picture is re-encoded from pixels. A GIF with
 * "format: keep" and PNG/WebP keep their transparency; a JPEG result is flattened onto the
 * background colour of the plan.
 */
final class GdDriver implements ImageDriver
{
    public function name(): string
    {
        return DriverFactory::GD;
    }

    public function dimensions(string $file): array
    {
        $info = @getimagesize($file);

        if ($info === false || $info[0] <= 0 || $info[1] <= 0) {
            throw new ForkGenException(sprintf('Image "%s" is not a readable image file.', $file));
        }

        $width = (int) $info[0];
        $height = (int) $info[1];

        return Exif::orientation($file) >= 5 ? [$height, $width] : [$width, $height];
    }

    public function render(
        string $file,
        ?int $maxWidth,
        ?int $maxHeight,
        string $format,
        int $quality,
        string $background,
    ): array {
        $extension = ImageFile::extension($file, $format);

        if ($format === 'keep' && $extension === 'gif') {
            $bytes = file_get_contents($file);

            if ($bytes === false) {
                throw new ForkGenException(sprintf('Cannot read image "%s".', $file));
            }

            [$width, $height] = $this->dimensions($file);

            return ['bytes' => $bytes, 'width' => $width, 'height' => $height];
        }

        $image = $this->load($file);
        $image = $this->orient($image, Exif::orientation($file));

        $width = imagesx($image);
        $height = imagesy($image);
        [$newWidth, $newHeight] = ImageFile::fit($width, $height, $maxWidth, $maxHeight);
        $newWidth = max(1, $newWidth);
        $newHeight = max(1, $newHeight);

        if ($newWidth !== $width || $newHeight !== $height) {
            $image = $this->resize($image, $width, $height, $newWidth, $newHeight, $format, $background);
        }

        if ($format === 'jpg') {
            $image = $this->flatten($image, $newWidth, $newHeight, $background);
        }

        if ($extension === 'webp' && !imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        $bytes = $this->encode($image, $extension, $quality, $file);

        return ['bytes' => $bytes, 'width' => $newWidth, 'height' => $newHeight];
    }

    private function load(string $file): \GdImage
    {
        $info = @getimagesize($file);

        if ($info === false) {
            throw new ForkGenException(sprintf('Image "%s" is not a readable image file.', $file));
        }

        $image = match ((int) $info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file),
            IMAGETYPE_PNG => @imagecreatefrompng($file),
            IMAGETYPE_GIF => @imagecreatefromgif($file),
            IMAGETYPE_WEBP => @imagecreatefromwebp($file),
            default => false,
        };

        if ($image === false) {
            throw new ForkGenException(sprintf('Image "%s" is not a readable image file.', $file));
        }

        return $image;
    }

    private function orient(\GdImage $image, int $orientation): \GdImage
    {
        return match ($orientation) {
            2 => $this->flip($image, IMG_FLIP_HORIZONTAL),
            3 => $this->rotate($image, 180),
            4 => $this->flip($image, IMG_FLIP_VERTICAL),
            5 => $this->rotate($this->flip($image, IMG_FLIP_HORIZONTAL), 90),
            6 => $this->rotate($image, -90),
            7 => $this->rotate($this->flip($image, IMG_FLIP_HORIZONTAL), -90),
            8 => $this->rotate($image, 90),
            default => $image,
        };
    }

    private function rotate(\GdImage $image, int $angle): \GdImage
    {
        $rotated = imagerotate($image, $angle, 0);

        return $rotated === false ? $image : $rotated;
    }

    private function flip(\GdImage $image, int $mode): \GdImage
    {
        imageflip($image, $mode);

        return $image;
    }

    /**
     * @param positive-int $newWidth
     * @param positive-int $newHeight
     */
    private function resize(
        \GdImage $image,
        int $width,
        int $height,
        int $newWidth,
        int $newHeight,
        string $format,
        string $background,
    ): \GdImage {
        $target = imagecreatetruecolor($newWidth, $newHeight);

        if ($target === false) {
            throw new ForkGenException('Cannot create a GD image canvas.');
        }

        if ($format === 'jpg') {
            imagefilledrectangle($target, 0, 0, $newWidth, $newHeight, $this->color($target, $background));
        } else {
            imagealphablending($target, false);
            imagesavealpha($target, true);
            $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
            imagefilledrectangle($target, 0, 0, $newWidth, $newHeight, (int) $transparent);
        }

        imagecopyresampled($target, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $target;
    }

    /**
     * @param positive-int $width
     * @param positive-int $height
     */
    private function flatten(\GdImage $image, int $width, int $height, string $background): \GdImage
    {
        $flat = imagecreatetruecolor($width, $height);

        if ($flat === false) {
            throw new ForkGenException('Cannot create a GD image canvas.');
        }

        imagefilledrectangle($flat, 0, 0, $width, $height, $this->color($flat, $background));
        imagealphablending($flat, true);
        imagecopy($flat, $image, 0, 0, 0, 0, $width, $height);

        return $flat;
    }

    private function color(\GdImage $image, string $background): int
    {
        [$red, $green, $blue] = ImageFile::rgb($background);
        $color = imagecolorallocate($image, $red, $green, $blue);

        return $color === false ? 0 : $color;
    }

    private function encode(\GdImage $image, string $extension, int $quality, string $file): string
    {
        ob_start();

        $encoded = match ($extension) {
            'jpg' => imagejpeg($image, null, $quality),
            'png' => imagepng($image, null, 6),
            'webp' => imagewebp($image, null, $quality),
            'gif' => imagegif($image),
            default => false,
        };

        $bytes = ob_get_clean();

        if ($encoded !== true || !is_string($bytes)) {
            throw new ForkGenException(sprintf('Cannot encode image "%s".', $file));
        }

        return $bytes;
    }
}
