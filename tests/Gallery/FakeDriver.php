<?php

declare(strict_types=1);

namespace ForkGen\Tests\Gallery;

use ForkGen\Exceptions\ForkGenException;
use ForkGen\Gallery\ImageDriver;
use ForkGen\Gallery\ImageFile;

/**
 * Image driver of the gallery loader tests: a "picture" is a text file whose first line is
 * "WxH" (the pixel size), and render() returns the source text plus the render parameters,
 * so the tests see the box, the quality and the background the importer asked for.
 */
final class FakeDriver implements ImageDriver
{
    public int $renders = 0;

    public function name(): string
    {
        return 'fake';
    }

    public function dimensions(string $file): array
    {
        [$width, $height] = self::size($file);

        if ($width < 1 || $height < 1) {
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
        [$width, $height] = $this->dimensions($file);
        [$newWidth, $newHeight] = ImageFile::fit($width, $height, $maxWidth, $maxHeight);
        $this->renders++;

        return [
            'bytes' => sprintf(
                '%s|%s|%dx%d|%d|%s',
                trim((string) file_get_contents($file)),
                ImageFile::extension($file, $format),
                $newWidth,
                $newHeight,
                $quality,
                $background,
            ),
            'width' => $newWidth,
            'height' => $newHeight,
        ];
    }

    /**
     * @return array{int, int}
     */
    private static function size(string $file): array
    {
        $contents = is_file($file) ? (string) file_get_contents($file) : '';

        if (preg_match('/^(\d+)x(\d+)/', trim($contents), $matches) !== 1) {
            return [0, 0];
        }

        return [(int) $matches[1], (int) $matches[2]];
    }
}
