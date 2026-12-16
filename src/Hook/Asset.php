<?php

declare(strict_types=1);

namespace ForkGen\Hook;

/**
 * Asset handed to the "asset" hook (docs/spec.md, section 38).
 *
 * The hook replaces the copy of sections 10.2 and 10.3: the generator checks the collisions
 * with the pages, creates the directory of "to" and calls the hook, and what is written is
 * the hook's business — the file itself, other bytes or nothing at all (a source file the
 * site does not publish). A build without the hook copies "from" to "to" as before.
 *
 * "from" is the absolute path of the source file, "to" is the absolute path of the output
 * file, "file" is that output file relative to output_dir with "/" as the separator
 * ("static/css/site.css", "blog/hello/cover.png"), "kind" tells an asset of the content tree
 * (CONTENT) from a file of assets_dir (ASSETS), and "lang" is the language code of a language
 * copy of the content tree ("de/blog/hello/cover.png"), null for the base copy and for every
 * file of assets_dir.
 */
final class Asset
{
    /** Asset of the content tree (section 10.2): a file next to a page, image fields included. */
    public const CONTENT = 'content';

    /** File of the assets directory (section 10.3). */
    public const ASSETS = 'assets';

    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly string $file,
        public readonly string $kind = self::CONTENT,
        public readonly ?string $lang = null,
    ) {}
}
