<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * A content file that becomes a field: "title.md" is the field "title" in markdown format.
 */
final class FieldFile
{
    public const FORMAT_MARKDOWN = 'md';

    public const FORMAT_HTML = 'html';

    public const FORMAT_TEXT = 'txt';

    public function __construct(
        public readonly string $name,
        public readonly string $file,
        public readonly string $format,
    ) {
    }

    public function isMarkdown(): bool
    {
        return $this->format === self::FORMAT_MARKDOWN;
    }
}
