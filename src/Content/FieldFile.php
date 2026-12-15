<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * A content file that becomes a field: "title.md" is the field "title" in markdown format,
 * "title.en.md" is the field "title" of the language version "en" (section 27.3),
 * "cover.jpg" is the image field "cover" (section 33).
 *
 * An image field is a field and an asset at once: the file defines the field and is copied
 * to the output next to the page, so the tag of the template points at a real file.
 */
final class FieldFile
{
    public const FORMAT_MARKDOWN = 'md';

    public const FORMAT_HTML = 'html';

    public const FORMAT_TEXT = 'txt';

    /**
     * Graphic formats a directory file becomes an image field in (section 33): JPEG, PNG, GIF
     * and WebP, the formats getimagesize() reads without an extension. SVG is not a raster
     * image, AVIF is not read by every PHP build yet.
     */
    public const IMAGE_FORMATS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /**
     * @param string|null $lang language code of a translation, null for a base file of the
     *                          default language
     */
    public function __construct(
        public readonly string $name,
        public readonly string $file,
        public readonly string $format,
        public readonly ?string $lang = null,
    ) {}

    public function isMarkdown(): bool
    {
        return $this->format === self::FORMAT_MARKDOWN;
    }

    /**
     * Whether the field is an image: its file is a picture, not text (section 33).
     */
    public function isImage(): bool
    {
        return in_array($this->format, self::IMAGE_FORMATS, true);
    }
}
