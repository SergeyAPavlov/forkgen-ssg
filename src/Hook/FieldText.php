<?php

declare(strict_types=1);

namespace ForkGen\Hook;

/**
 * Field text handed to the "field_text" hook (docs/spec.md, section 36.4).
 *
 * The text is the content of the file after the normalization of section 3.2 (line endings
 * and a UTF-8 BOM), so a hook sees the same text on every platform and every reader — the
 * renderer, the fence validation, the "|links" filter, the collection index and the data
 * files of section 37 — sees the result of the hook.
 *
 * "name" is the name a template uses: the field name ("title"), or "data.<path>" for a data
 * file (section 37). "file" is the path diagnostics show: "content/blog/hello/title.md" or
 * "data/faq.md". "lang" is the language code of a translation file ("title.en.md"), null for
 * a base file and for data. "format" is "md", "html" or "txt".
 */
final class FieldText
{
    public function __construct(
        public readonly string $name,
        public readonly string $file,
        public readonly string $format,
        public readonly ?string $lang,
        public readonly string $text,
    ) {}
}
