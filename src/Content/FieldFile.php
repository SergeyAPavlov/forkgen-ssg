<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * A content file that becomes a field: "title.md" is the field "title" in markdown format,
 * "title.en.md" is the field "title" of the language version "en" (section 27.3).
 */
final class FieldFile
{
    public const FORMAT_MARKDOWN = 'md';

    public const FORMAT_HTML = 'html';

    public const FORMAT_TEXT = 'txt';

    /**
     * @param string|null $lang language code of a translation, null for a base file of the
     *                          default language
     */
    public function __construct(
        public readonly string $name,
        public readonly string $file,
        public readonly string $format,
        public readonly ?string $lang = null,
    ) {
    }

    public function isMarkdown(): bool
    {
        return $this->format === self::FORMAT_MARKDOWN;
    }
}
