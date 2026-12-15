<?php

declare(strict_types=1);

namespace ForkGen\Gallery;

use ForkGen\Exceptions\ForkGenException;

/**
 * Imagick driver of the gallery loader (docs/spec.md, section 34): auto-orient, strip
 * metadata, resize to fit the box without upscaling, flatten a JPEG result onto the
 * background colour. Used only when the "imagick" extension is loaded (DriverFactory).
 */
final class ImagickDriver implements ImageDriver
{
    public function name(): string
    {
        return DriverFactory::IMAGICK;
    }

    public function dimensions(string $file): array
    {
        $this->assertAvailable();

        try {
            $image = new \Imagick($file);
            $image->autoOrient();
            $width = $image->getImageWidth();
            $height = $image->getImageHeight();
            $image->clear();
        } catch (\Throwable $error) {
            throw new ForkGenException(sprintf('Image "%s" is not a readable image file.', $file));
        }

        if ($width <= 0 || $height <= 0) {
            throw new ForkGenException(sprintf('Image "%s" is not a readable image file.', $file));
        }

        return [$width, $height];
    }

    public function render(
        string $file,
        ?int $maxWidth,
        ?int $maxHeight,
        string $format,
        int $quality,
        string $background,
    ): array {
        $this->assertAvailable();

        $extension = ImageFile::extension($file, $format);

        if ($format === 'keep' && $extension === 'gif') {
            $bytes = file_get_contents($file);

            if ($bytes === false) {
                throw new ForkGenException(sprintf('Cannot read image "%s".', $file));
            }

            [$width, $height] = $this->dimensions($file);

            return ['bytes' => $bytes, 'width' => $width, 'height' => $height];
        }

        $bytes = '';

        try {
            $image = new \Imagick($file);
            $image->autoOrient();
            $image->stripImage();

            $width = $image->getImageWidth();
            $height = $image->getImageHeight();
            [$newWidth, $newHeight] = ImageFile::fit($width, $height, $maxWidth, $maxHeight);

            if ($newWidth !== $width || $newHeight !== $height) {
                $image->resizeImage($newWidth, $newHeight, \Imagick::FILTER_LANCZOS, 1);
            }

            if ($format === 'jpg') {
                $image->setImageBackgroundColor($background);
                $image = $image->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
                $image->setImageFormat('jpeg');
                $image->setImageCompressionQuality($quality);
            } elseif ($extension === 'png') {
                $image->setImageFormat('png');
                $image->setOption('png:compression-level', '6');
            } elseif ($extension === 'webp') {
                $image->setImageFormat('webp');
                $image->setImageCompressionQuality($quality);
            } else {
                throw new ForkGenException(sprintf('Image "%s" has an unsupported format.', $file));
            }

            $bytes = $image->getImageBlob();
            $image->clear();
        } catch (ForkGenException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new ForkGenException(sprintf('Cannot process image "%s": %s', $file, $error->getMessage()));
        }

        if ($bytes === '') {
            throw new ForkGenException(sprintf('Cannot encode image "%s".', $file));
        }

        return ['bytes' => $bytes, 'width' => $newWidth, 'height' => $newHeight];
    }

    private function assertAvailable(): void
    {
        if (!class_exists(\Imagick::class)) {
            throw new ForkGenException('Image driver "imagick" requires the "imagick" extension.');
        }
    }
}
