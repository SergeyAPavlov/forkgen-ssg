<?php

declare(strict_types=1);

namespace ForkGen\Gallery;

/**
 * A validated gallery import plan (docs/spec.md, section 34): a YAML file that says which
 * pictures to take, where to put them and which fields to write.
 *
 * The loader parses the plan into this immutable value; names of files stay templates
 * ("cover", "frame-{n:02}", "photo-{n:02}") and are resolved per frame by GalleryImporter.
 * Regular expressions of "skip" and "parse" are stored compiled (with delimiters and "u").
 */
final class Plan
{
    /**
     * @param string             $file         absolute path of the plan file
     * @param string             $label        path of the plan as the user wrote it (diagnostics)
     * @param list<string>       $sources      absolute source directories
     * @param list<string>       $sourceLabels source directories as written in the plan
     * @param string             $target       absolute target directory
     * @param string             $targetLabel  target directory as written in the plan
     * @param string|null        $skip         compiled regex of file names to skip
     * @param string|null        $parse        compiled regex of a base name with named groups
     * @param list<array{name: string, size: int, quality: int}> $thumbs
     * @param list<array{name: string, from: string, format: string}> $fields
     * @param string|null        $alt          "sidecar" or a literal template of the description
     * @param int|null           $albumCover   frame number of the album cover (layout "album")
     * @param string|null        $albumTitle   "title.md" of the album; null means the target name
     * @param string|null        $albumDate    "min" or "max" of the values of the "date" field
     */
    public function __construct(
        public readonly string $file,
        public readonly string $label,
        public readonly array $sources,
        public readonly array $sourceLabels,
        public readonly string $target,
        public readonly string $targetLabel,
        public readonly string $layout,
        public readonly string $order,
        public readonly ?string $skip,
        public readonly ?string $parse,
        public readonly string $imageName,
        public readonly ?int $maxWidth,
        public readonly ?int $maxHeight,
        public readonly int $quality,
        public readonly string $imageFormat,
        public readonly string $background,
        public readonly array $thumbs,
        public readonly array $fields,
        public readonly ?string $alt,
        public readonly ?int $albumCover,
        public readonly ?int $coverMaxWidth,
        public readonly ?int $coverMaxHeight,
        public readonly int $coverQuality,
        public readonly ?string $albumTitle,
        public readonly ?string $albumDate,
    ) {}
}
