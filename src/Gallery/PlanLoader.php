<?php

declare(strict_types=1);

namespace ForkGen\Gallery;

use ForkGen\Exceptions\ForkGenException;
use ForkGen\Schema\Route;
use ForkGen\Support\Path;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads and validates a gallery plan (docs/spec.md, section 34): unknown keys and wrong
 * types are errors of the plan, named before anything is scanned or written.
 */
final class PlanLoader
{
    private const KEYS = ['album', 'alt', 'fields', 'image', 'layout', 'order', 'parse', 'skip', 'source', 'target', 'thumbs'];

    private const LAYOUTS = ['album', 'frames', 'fields'];

    private const ORDERS = ['name', 'mtime', 'exif'];

    private const IMAGE_FORMATS = ['jpg', 'keep'];

    private const VALUE_FORMATS = ['raw', 'date'];

    /**
     * @throws ForkGenException when the plan cannot be read, parsed or validated
     */
    public static function load(string $file): Plan
    {
        $path = Path::normalize(Path::isAbsolute($file) ? $file : (string) getcwd() . DIRECTORY_SEPARATOR . $file);

        if (!is_file($path)) {
            throw new ForkGenException(sprintf('Plan file "%s" does not exist.', $file));
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new ForkGenException(sprintf('Cannot read plan "%s".', $file));
        }

        try {
            $data = Yaml::parse($contents);
        } catch (ParseException $error) {
            throw new ForkGenException(sprintf('Cannot parse "%s": %s', $file, $error->getMessage()));
        }

        if (!is_array($data) || array_is_list($data)) {
            throw new ForkGenException(sprintf('Plan "%s" must be a map of settings.', $file));
        }

        self::unknownKeys($data, self::KEYS, null, $file);

        foreach (['source', 'target', 'layout'] as $required) {
            if (!array_key_exists($required, $data)) {
                throw new ForkGenException(sprintf('Plan "%s" requires "%s".', $file, $required));
            }
        }

        $directory = dirname($path);

        $sourceLabels = self::sources($data, $file);
        $sources = [];

        foreach ($sourceLabels as $label) {
            $source = self::absolute($directory, $label);

            if (!is_dir($source)) {
                throw new ForkGenException(sprintf('Source directory "%s" does not exist.', $label));
            }

            $sources[] = $source;
        }

        $targetLabel = self::string($data['target'] ?? null, 'target', $file);
        $target = self::absolute($directory, $targetLabel);

        if (is_file($target)) {
            throw new ForkGenException(sprintf('Target "%s" is a file, not a directory.', $targetLabel));
        }

        $name = basename($target);

        if (!Route::isDirectoryName($name)) {
            throw new ForkGenException(sprintf(
                'Target directory name "%s" is not valid: use lowercase Latin letters, digits, "-" and "_", starting with a letter or "_".',
                $name,
            ));
        }

        foreach ($sources as $index => $source) {
            if (Path::isInside($source, $target)) {
                throw new ForkGenException(sprintf(
                    'Target directory "%s" is inside source "%s".',
                    $targetLabel,
                    $sourceLabels[$index],
                ));
            }
        }

        $layout = self::oneOf($data['layout'] ?? null, 'layout', self::LAYOUTS, $file);
        $order = isset($data['order']) ? self::oneOf($data['order'], 'order', self::ORDERS, $file) : 'name';
        $skip = isset($data['skip']) ? self::regex(self::string($data['skip'], 'skip', $file), 'skip', $file) : null;
        $parse = isset($data['parse']) ? self::regex(self::string($data['parse'], 'parse', $file), 'parse', $file) : null;
        $groups = $parse === null ? null : self::groups($parse);

        if ($parse !== null && $groups === []) {
            throw new ForkGenException(sprintf('The "parse" regex in plan "%s" has no named groups.', $file));
        }

        $image = self::image($data, $groups, $file);
        $thumbs = self::thumbs($data, $groups, $file);
        $fields = self::fields($data, $parse, $groups, $file);
        $alt = self::alt($data, $groups, $file);
        $album = self::album($data, $layout, $fields, $target, $file);

        return new Plan(
            file: $path,
            label: $file,
            sources: $sources,
            sourceLabels: $sourceLabels,
            target: $target,
            targetLabel: $targetLabel,
            layout: $layout,
            order: $order,
            skip: $skip,
            parse: $parse,
            imageName: $image['name'],
            maxWidth: $image['max_width'],
            maxHeight: $image['max_height'],
            quality: $image['quality'],
            imageFormat: $image['format'],
            background: $image['background'],
            thumbs: $thumbs,
            fields: $fields,
            alt: $alt,
            albumCover: $album['cover'],
            coverMaxWidth: $album['max_width'],
            coverMaxHeight: $album['max_height'],
            coverQuality: $album['quality'],
            albumTitle: $album['title'],
            albumDate: $album['date'],
        );
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<string>
     */
    private static function sources(array $data, string $file): array
    {
        $source = $data['source'] ?? null;

        if (is_string($source)) {
            return [self::string($source, 'source', $file)];
        }

        if (is_array($source) && array_is_list($source) && $source !== []) {
            return array_map(
                static fn(mixed $entry): string => self::string($entry, 'source', $file),
                $source,
            );
        }

        throw new ForkGenException(sprintf(
            'Key "source" in plan "%s" must be a non-empty string or a list of strings.',
            $file,
        ));
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>|null       $groups
     *
     * @return array{name: string, max_width: int|null, max_height: int|null, quality: int, format: string, background: string}
     */
    private static function image(array $data, ?array $groups, string $file): array
    {
        $image = self::map($data['image'] ?? [], 'image', $file);
        self::unknownKeys($image, ['name', 'resize', 'format', 'background'], 'image', $file);

        $name = isset($image['name']) ? self::string($image['name'], 'image.name', $file) : 'cover';
        self::template($name, 'image.name', $groups, $file);

        $format = isset($image['format'])
            ? self::oneOf($image['format'], 'image.format', self::IMAGE_FORMATS, $file)
            : 'jpg';

        $background = isset($image['background'])
            ? self::color(self::string($image['background'], 'image.background', $file), $file)
            : '#ffffff';

        $maxWidth = null;
        $maxHeight = null;
        $quality = 82;

        if (isset($image['resize'])) {
            $resize = self::map($image['resize'], 'image.resize', $file);
            self::unknownKeys($resize, ['max_width', 'max_height', 'quality'], 'image.resize', $file);

            if (!isset($resize['max_width']) && !isset($resize['max_height'])) {
                throw new ForkGenException(sprintf(
                    'Key "image.resize" in plan "%s" requires "max_width" or "max_height".',
                    $file,
                ));
            }

            $maxWidth = isset($resize['max_width']) ? self::positiveInt($resize['max_width'], 'image.resize.max_width', $file) : null;
            $maxHeight = isset($resize['max_height']) ? self::positiveInt($resize['max_height'], 'image.resize.max_height', $file) : null;
            $quality = isset($resize['quality']) ? self::quality($resize['quality'], 'image.resize.quality', $file) : 82;
        }

        return [
            'name' => $name,
            'max_width' => $maxWidth,
            'max_height' => $maxHeight,
            'quality' => $quality,
            'format' => $format,
            'background' => $background,
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>|null       $groups
     *
     * @return list<array{name: string, size: int, quality: int}>
     */
    private static function thumbs(array $data, ?array $groups, string $file): array
    {
        if (!isset($data['thumbs'])) {
            return [];
        }

        $thumbs = self::list($data['thumbs'], 'thumbs', $file);
        $result = [];
        $names = [];

        foreach ($thumbs as $index => $thumb) {
            $key = sprintf('thumbs[%d]', $index + 1);
            $thumb = self::map($thumb, $key, $file);
            self::unknownKeys($thumb, ['name', 'size', 'quality'], $key, $file);

            $name = self::string($thumb['name'] ?? null, $key . '.name', $file);
            self::template($name, $key . '.name', $groups, $file);

            if (isset($names[$name])) {
                throw new ForkGenException(sprintf('Thumb name "%s" is used twice in plan "%s".', $name, $file));
            }

            $names[$name] = true;
            $result[] = [
                'name' => $name,
                'size' => self::positiveInt($thumb['size'] ?? null, $key . '.size', $file),
                'quality' => isset($thumb['quality']) ? self::quality($thumb['quality'], $key . '.quality', $file) : 80,
            ];
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>|null       $groups
     *
     * @return list<array{name: string, from: string, format: string}>
     */
    private static function fields(array $data, ?string $parse, ?array $groups, string $file): array
    {
        if (!isset($data['fields'])) {
            return [];
        }

        $fields = self::list($data['fields'], 'fields', $file);
        $result = [];
        $names = [];

        foreach ($fields as $index => $field) {
            $key = sprintf('fields[%d]', $index + 1);
            $field = self::map($field, $key, $file);
            self::unknownKeys($field, ['name', 'from', 'format'], $key, $file);

            $name = self::string($field['name'] ?? null, $key . '.name', $file);
            self::template($name, $key . '.name', $groups, $file);

            if (isset($names[$name])) {
                throw new ForkGenException(sprintf('Field name "%s" is used twice in plan "%s".', $name, $file));
            }

            $names[$name] = true;
            $from = self::string($field['from'] ?? null, $key . '.from', $file);
            $format = isset($field['format'])
                ? self::oneOf($field['format'], $key . '.format', self::VALUE_FORMATS, $file)
                : 'raw';

            if (str_starts_with($from, 'exif.')) {
                if (strlen($from) <= 5) {
                    throw new ForkGenException(sprintf('Key "%s.from" in plan "%s" has an empty EXIF tag.', $key, $file));
                }
            } elseif (str_starts_with($from, 'name.')) {
                $group = substr($from, 5);

                if ($group === '') {
                    throw new ForkGenException(sprintf('Key "%s.from" in plan "%s" has an empty group name.', $key, $file));
                }

                if ($parse === null || $groups === null) {
                    throw new ForkGenException(sprintf(
                        'Field "%s" of plan "%s" uses "%s", but the plan has no "parse" regex.',
                        $name,
                        $file,
                        $from,
                    ));
                }

                if (!in_array($group, $groups, true)) {
                    throw new ForkGenException(sprintf(
                        'The "parse" regex of plan "%s" has no group "%s" (field "%s").',
                        $file,
                        $group,
                        $name,
                    ));
                }
            } elseif ($from !== 'sidecar') {
                self::template($from, $key . '.from', $groups, $file);
            }

            $result[] = ['name' => $name, 'from' => $from, 'format' => $format];
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>|null       $groups
     */
    private static function alt(array $data, ?array $groups, string $file): ?string
    {
        if (!isset($data['alt'])) {
            return null;
        }

        $alt = self::string($data['alt'], 'alt', $file);

        if ($alt !== 'sidecar') {
            self::template($alt, 'alt', $groups, $file);
        }

        return $alt;
    }

    /**
     * @param array<array-key, mixed>                                 $data
     * @param list<array{name: string, from: string, format: string}> $fields
     *
     * @return array{cover: int|null, max_width: int|null, max_height: int|null, quality: int, title: string|null, date: string|null}
     */
    private static function album(array $data, string $layout, array $fields, string $target, string $file): array
    {
        $album = self::map($data['album'] ?? [], 'album', $file);

        if (isset($data['album']) && $layout !== 'album') {
            throw new ForkGenException(sprintf('Key "album" is allowed only with "layout: album" in plan "%s".', $file));
        }

        self::unknownKeys($album, ['cover', 'cover_resize', 'title', 'date'], 'album', $file);

        $cover = 1;

        if (isset($album['cover'])) {
            if ($album['cover'] === 'first') {
                $cover = 1;
            } elseif (is_int($album['cover']) && $album['cover'] > 0) {
                $cover = $album['cover'];
            } else {
                throw new ForkGenException(sprintf(
                    'Key "album.cover" in plan "%s" must be "first" or a positive integer.',
                    $file,
                ));
            }
        }

        $maxWidth = null;
        $maxHeight = null;
        $quality = 82;

        if (isset($album['cover_resize'])) {
            $resize = self::map($album['cover_resize'], 'album.cover_resize', $file);
            self::unknownKeys($resize, ['max_width', 'max_height', 'quality'], 'album.cover_resize', $file);

            if (!isset($resize['max_width']) && !isset($resize['max_height'])) {
                throw new ForkGenException(sprintf(
                    'Key "album.cover_resize" in plan "%s" requires "max_width" or "max_height".',
                    $file,
                ));
            }

            $maxWidth = isset($resize['max_width']) ? self::positiveInt($resize['max_width'], 'album.cover_resize.max_width', $file) : null;
            $maxHeight = isset($resize['max_height']) ? self::positiveInt($resize['max_height'], 'album.cover_resize.max_height', $file) : null;
            $quality = isset($resize['quality']) ? self::quality($resize['quality'], 'album.cover_resize.quality', $file) : 82;
        }

        $title = isset($album['title']) ? self::string($album['title'], 'album.title', $file) : null;
        $date = null;

        if (isset($album['date'])) {
            $date = self::oneOf($album['date'], 'album.date', ['min', 'max'], $file);
            $hasDate = false;

            foreach ($fields as $field) {
                if ($field['name'] === 'date') {
                    $hasDate = true;
                }
            }

            if (!$hasDate) {
                throw new ForkGenException(sprintf(
                    'Key "album.date" in plan "%s" requires a field named "date" in "fields".',
                    $file,
                ));
            }
        }

        return [
            'cover' => $layout === 'album' ? $cover : null,
            'max_width' => $maxWidth,
            'max_height' => $maxHeight,
            'quality' => $quality,
            'title' => $title ?? ($layout === 'album' ? basename($target) : null),
            'date' => $date,
        ];
    }

    /**
     * @param array<array-key, mixed> $map
     * @param list<string>            $allowed
     */
    private static function unknownKeys(array $map, array $allowed, ?string $where, string $file): void
    {
        $sorted = $allowed;
        sort($sorted, SORT_STRING);

        foreach (array_keys($map) as $key) {
            $key = (string) $key;

            if (in_array($key, $allowed, true)) {
                continue;
            }

            throw new ForkGenException($where === null
                ? sprintf('Unknown key "%s" in plan "%s" (known: %s).', $key, $file, implode(', ', $sorted))
                : sprintf('Unknown key "%s" in "%s" of plan "%s" (known: %s).', $key, $where, $file, implode(', ', $sorted)));
        }
    }

    private static function string(mixed $value, string $key, string $file): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new ForkGenException(sprintf('Key "%s" in plan "%s" must be a non-empty string.', $key, $file));
        }

        return trim($value);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function map(mixed $value, string $key, string $file): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new ForkGenException(sprintf('Key "%s" in plan "%s" must be a map.', $key, $file));
        }

        return $value;
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value, string $key, string $file): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new ForkGenException(sprintf('Key "%s" in plan "%s" must be a list.', $key, $file));
        }

        return $value;
    }

    /**
     * @param list<string> $values
     */
    private static function oneOf(mixed $value, string $key, array $values, string $file): string
    {
        if (!is_string($value) || !in_array($value, $values, true)) {
            throw new ForkGenException(sprintf(
                'Key "%s" in plan "%s" must be one of: %s.',
                $key,
                $file,
                implode(', ', $values),
            ));
        }

        return $value;
    }

    private static function positiveInt(mixed $value, string $key, string $file): int
    {
        if (!is_int($value) || $value < 1) {
            throw new ForkGenException(sprintf('Key "%s" in plan "%s" must be a positive integer.', $key, $file));
        }

        return $value;
    }

    private static function quality(mixed $value, string $key, string $file): int
    {
        if (!is_int($value) || $value < 1 || $value > 100) {
            throw new ForkGenException(sprintf(
                'Key "%s" in plan "%s" must be an integer from 1 to 100.',
                $key,
                $file,
            ));
        }

        return $value;
    }

    private static function color(string $value, string $file): string
    {
        if (preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $value) !== 1) {
            throw new ForkGenException(sprintf(
                'Key "image.background" in plan "%s" must be a colour like "#ffffff".',
                $file,
            ));
        }

        return strtolower($value);
    }

    /**
     * Validates the placeholders of a name template: "{n}", "{n:02}" and "{slug}"; a "slug"
     * placeholder needs the "parse" regex with a group of that name.
     *
     * @param list<string>|null $groups
     */
    private static function template(string $value, string $key, ?array $groups, string $file): void
    {
        $offset = 0;

        while (($start = strpos($value, '{', $offset)) !== false) {
            $end = strpos($value, '}', $start);

            if ($end === false) {
                throw new ForkGenException(sprintf(
                    'Unclosed "{" in "%s" of plan "%s".',
                    $key,
                    $file,
                ));
            }

            $placeholder = substr($value, $start + 1, $end - $start - 1);

            if ($placeholder === 'slug') {
                if ($groups === null || !in_array('slug', $groups, true)) {
                    throw new ForkGenException(sprintf(
                        'Placeholder "{slug}" in "%s" of plan "%s" requires the "parse" regex with a "slug" group.',
                        $key,
                        $file,
                    ));
                }
            } elseif (preg_match('/^n(?::\d+)?$/', $placeholder) !== 1) {
                throw new ForkGenException(sprintf(
                    'Unknown placeholder "{%s}" in "%s" of plan "%s".',
                    $placeholder,
                    $key,
                    $file,
                ));
            }

            $offset = $end + 1;
        }
    }

    private static function regex(string $pattern, string $key, string $file): string
    {
        $compiled = '~' . $pattern . '~u';

        if (@preg_match($compiled, '') === false) {
            throw new ForkGenException(sprintf(
                'Invalid "%s" regex in plan "%s": %s.',
                $key,
                $file,
                preg_last_error_msg(),
            ));
        }

        return $compiled;
    }

    /**
     * @return list<string>
     */
    private static function groups(string $regex): array
    {
        preg_match_all('/\(\?P?<([a-zA-Z_][a-zA-Z0-9_]*)>/', $regex, $matches);

        return array_values(array_unique($matches[1]));
    }

    private static function absolute(string $directory, string $value): string
    {
        return Path::normalize(Path::isAbsolute($value) ? $value : $directory . DIRECTORY_SEPARATOR . $value);
    }
}
