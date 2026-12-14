<?php

declare(strict_types=1);

namespace ForkGen\Content;

use ForkGen\Exceptions\ForkGenException;

/**
 * One page of a paginated collection (docs/spec.md, section 19.1).
 *
 * A collection directory yields N pages: the first one keeps the directory URL
 * ("/blog/"), the rest live under "page/N/" ("/blog/page/2/"). "relative" is the
 * directory path inside the content root ("" for the root), like ContentDirectory.
 */
final class Pagination
{
    public function __construct(
        public readonly int $number,
        public readonly int $total,
        public readonly string $relative,
    ) {
        if ($total < 1) {
            throw new ForkGenException(sprintf(
                'Invalid pagination: total must be at least 1, got %d.',
                $total,
            ));
        }

        if ($number < 1 || $number > $total) {
            throw new ForkGenException(sprintf(
                'Invalid pagination: page %d is outside 1..%d.',
                $number,
                $total,
            ));
        }
    }

    /**
     * URL path of the page with a trailing slash: "/blog/", "/blog/page/2/".
     */
    public function url(): string
    {
        return self::urlOf($this->relativePath());
    }

    /**
     * URL of the previous page; empty on the first page (section 19.1).
     */
    public function prevUrl(): string
    {
        return $this->number === 1 ? '' : self::urlOf($this->pageRelative($this->number - 1));
    }

    /**
     * URL of the next page; empty on the last page (section 19.1).
     */
    public function nextUrl(): string
    {
        return $this->number === $this->total ? '' : self::urlOf($this->pageRelative($this->number + 1));
    }

    public function isFirst(): bool
    {
        return $this->number === 1;
    }

    public function isLast(): bool
    {
        return $this->number === $this->total;
    }

    /**
     * Path of the page below the content root: "blog" for the first page,
     * "blog/page/2" for the rest; the output directory follows the same path (section 10.1).
     */
    public function relativePath(): string
    {
        return $this->pageRelative($this->number);
    }

    private function pageRelative(int $number): string
    {
        if ($number === 1) {
            return $this->relative;
        }

        $page = 'page/' . $number;

        return $this->relative === '' ? $page : $this->relative . '/' . $page;
    }

    private static function urlOf(string $relative): string
    {
        return $relative === '' ? '/' : '/' . $relative . '/';
    }
}
