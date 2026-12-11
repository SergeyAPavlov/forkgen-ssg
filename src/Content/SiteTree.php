<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * The validated content tree: every directory, the pages matched by routes, the
 * directories no route matched ("skipped") and non-fatal warnings
 * (docs/spec.md, sections 3 and 4).
 */
final class SiteTree
{
    /**
     * @param array<string, ContentDirectory> $directories keyed by relative path, "" is the root
     * @param list<Page>                      $pages       ordered by path
     * @param list<string>                    $skipped     URL paths of unmatched directories
     * @param list<string>                    $warnings    for example "route \"/shop/**\" matched nothing"
     */
    public function __construct(
        public readonly array $directories,
        public readonly array $pages,
        public readonly array $skipped,
        public readonly array $warnings,
    ) {
    }

    public function directory(string $relative): ?ContentDirectory
    {
        return $this->directories[$relative] ?? null;
    }

    /**
     * The first page generated for a directory path; a paginated route yields several
     * pages for one path, see pagesFor() (docs/spec.md, section 19.1).
     */
    public function page(string $path): ?Page
    {
        foreach ($this->pages as $page) {
            if ($page->path === $path) {
                return $page;
            }
        }

        return null;
    }

    /**
     * Pages generated for one content directory: one page, or one page per slice of a
     * paginated route (docs/spec.md, section 19.1).
     *
     * @return list<Page>
     */
    public function pagesFor(string $relative): array
    {
        $pages = [];

        foreach ($this->pages as $page) {
            if ($page->relative === $relative) {
                $pages[] = $page;
            }
        }

        return $pages;
    }

    /**
     * Files of the content tree that are copied to the output as is (section 10.2):
     * service and hidden directories are excluded.
     *
     * @return list<string> absolute paths
     */
    public function assets(): array
    {
        $assets = [];

        foreach ($this->directories as $directory) {
            if ($directory->service) {
                continue;
            }

            foreach ($directory->assets as $asset) {
                $assets[] = $asset;
            }
        }

        sort($assets);

        return $assets;
    }
}
