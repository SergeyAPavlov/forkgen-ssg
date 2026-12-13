<?php

declare(strict_types=1);

namespace ForkGen\Schema;

/**
 * A collection of records by the value of one field (docs/spec.md, section 26.4).
 *
 * "source" is the pattern of the record directories (section 4.3), "field" the name of the
 * field that holds the values. "group" turns the values into date periods: "month" keys
 * them "2026-01", "year" keys them "2026"; without it a collection is a set of values and
 * the value itself is the key (tags).
 *
 * "values" declares values that must have pages even when no record carries them yet. The
 * site uses it for menu tags that are filled later; a declared value gets an empty page and
 * joins the value index with count 0 until records arrive (section 26.5).
 */
final class Collection
{
    public const GROUP_MONTH = 'month';

    public const GROUP_YEAR = 'year';

    /**
     * @param list<string> $values declared values without records
     */
    public function __construct(
        public readonly string $name,
        public readonly string $source,
        public readonly string $field,
        public readonly ?string $group = null,
        public readonly array $values = [],
    ) {
    }

    /**
     * Number of URL segments a value takes (section 26.4): one for a value or a year, two
     * for a month ("/archive/2026/01/").
     */
    public function segments(): int
    {
        return $this->group === self::GROUP_MONTH ? 2 : 1;
    }

    /**
     * URL segments of a value slug: ["php"] for a tag, ["2026", "01"] for the month
     * "2026-01".
     *
     * @return list<string>
     */
    public function pathSegments(string $slug): array
    {
        return $this->group === self::GROUP_MONTH ? explode('-', $slug) : [$slug];
    }
}
