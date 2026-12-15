<?php

declare(strict_types=1);

namespace ForkGen\Gallery;

use ForkGen\Exceptions\ForkGenException;

/**
 * EXIF tags of the gallery loader (docs/spec.md, section 34): reading a file into a flat
 * tag map, looking a tag up in every section, the EXIF orientation and the date form.
 *
 * The extension "exif" is optional for the build but needed here: without it a plan that
 * asks for EXIF values (a field "exif.Tag" or "order: exif") and the "exif" command fail
 * with a message, while a plan without them still imports pictures (the orientation is
 * assumed to be 1 then).
 */
final class Exif
{
    public static function available(): bool
    {
        return function_exists('exif_read_data');
    }

    /**
     * All scalar tags of a picture, merged across the sections of exif_read_data(); nested
     * arrays (COMPUTED, thumbnails) are skipped, values are strings or numbers as PHP
     * returns them.
     *
     * @throws ForkGenException when the extension is missing or the file has no readable EXIF
     *
     * @return array<string, string>
     */
    public static function read(string $file): array
    {
        if (!self::available()) {
            throw new ForkGenException('Reading EXIF tags requires the "exif" extension.');
        }

        $data = @exif_read_data($file);

        if (!is_array($data)) {
            throw new ForkGenException(sprintf('Cannot read EXIF tags of "%s".', $file));
        }

        return self::flatten($data);
    }

    /**
     * Flattens the sections of exif_read_data() into one tag map; a tag repeated in two
     * sections keeps the first value (IFD0 comes before EXIF).
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<string, string>
     */
    public static function flatten(array $data): array
    {
        $tags = [];

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                foreach (self::flatten($value) as $tag => $tagValue) {
                    $tags[$tag] ??= $tagValue;
                }

                continue;
            }

            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }

            $tags[$key] ??= is_bool($value) ? ($value ? '1' : '') : (string) $value;
        }

        return $tags;
    }

    /**
     * EXIF orientation of a picture, 1 when there is none or the extension is missing.
     */
    public static function orientation(string $file): int
    {
        if (!self::available()) {
            return 1;
        }

        $data = @exif_read_data($file);

        if (!is_array($data)) {
            return 1;
        }

        $value = self::flatten($data)['Orientation'] ?? '1';
        $orientation = (int) $value;

        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    /**
     * Field value "format: date": the EXIF form "YYYY:MM:DD HH:MM:SS" (or "YYYY-MM-DD" with
     * any tail) becomes "YYYY-MM-DD", the form the sort key "date" compares (section 9.3).
     * Anything else is an error rather than a silent empty value.
     *
     * @throws ForkGenException when the value is not a date
     */
    public static function date(string $value): string
    {
        if (preg_match('/^\s*(\d{4})[:\-](\d{2})[:\-](\d{2})(?:[ T].*)?$/', $value, $matches) !== 1
            || !checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])
        ) {
            throw new ForkGenException(sprintf(
                'Value "%s" is not a date (expected "YYYY:MM:DD HH:MM:SS" or "YYYY-MM-DD").',
                $value,
            ));
        }

        return sprintf('%s-%s-%s', $matches[1], $matches[2], $matches[3]);
    }
}
