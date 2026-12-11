<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * What a template can see: the directory whose fields are resolved, the directory of
 * the page (page.dir.*), the position inside a repeater (item.*) and, on a paginated
 * route, the pagination page itself (page.number, page.total, ...; section 19.1).
 */
final class FieldScope
{
    public function __construct(
        public readonly ContentDirectory $directory,
        public readonly ContentDirectory $pageDirectory,
        public readonly ?int $itemIndex = null,
        public readonly ?int $itemCount = null,
        public readonly ?Pagination $pagination = null,
    ) {
    }

    public function inRepeater(): bool
    {
        return $this->itemIndex !== null && $this->itemCount !== null;
    }
}
