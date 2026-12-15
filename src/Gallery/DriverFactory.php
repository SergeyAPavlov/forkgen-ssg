<?php

declare(strict_types=1);

namespace ForkGen\Gallery;

use ForkGen\Exceptions\ForkGenException;

/**
 * Choice of the image driver by "--driver" (docs/spec.md, section 34): "auto" takes Imagick
 * when the extension is loaded and GD otherwise; no available extension is an error before
 * anything is written.
 */
final class DriverFactory
{
    public const AUTO = 'auto';

    public const GD = 'gd';

    public const IMAGICK = 'imagick';

    /** @var list<string> */
    public const KNOWN = [self::AUTO, self::GD, self::IMAGICK];

    /**
     * @throws ForkGenException when the name is unknown or the extension of the driver is missing
     */
    public static function create(string $choice): ImageDriver
    {
        return match ($choice) {
            self::GD => self::gd(),
            self::IMAGICK => self::imagick(),
            self::AUTO => match (true) {
                extension_loaded('imagick') => new ImagickDriver(),
                extension_loaded('gd') => new GdDriver(),
                default => throw new ForkGenException(
                    'No image driver is available: install the "imagick" or "gd" extension.',
                ),
            },
            default => throw new ForkGenException(sprintf(
                'Unknown image driver "%s" (known: %s).',
                $choice,
                implode(', ', self::KNOWN),
            )),
        };
    }

    private static function gd(): ImageDriver
    {
        if (!extension_loaded('gd')) {
            throw new ForkGenException('Image driver "gd" requires the "gd" extension.');
        }

        return new GdDriver();
    }

    private static function imagick(): ImageDriver
    {
        if (!extension_loaded('imagick')) {
            throw new ForkGenException('Image driver "imagick" requires the "imagick" extension.');
        }

        return new ImagickDriver();
    }
}
