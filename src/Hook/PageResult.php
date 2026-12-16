<?php

declare(strict_types=1);

namespace ForkGen\Hook;

/**
 * Page handed to the "page_rendered" hook (docs/spec.md, section 36.5).
 *
 * Only "html" may be changed: the hook receives the HTML the fork returned and the generator
 * writes what the field holds afterwards. "url" is the URL of the page in the model
 * ("/blog/hello/", "/404.html"), "file" is the file relative to output_dir with "/" as the
 * separator ("blog/hello/index.html"), "lang" is the language code of the version, null on
 * the default language (section 27.4).
 */
final class PageResult
{
    public function __construct(
        public readonly string $url,
        public readonly string $file,
        public readonly ?string $lang,
        public string $html,
    ) {}
}
