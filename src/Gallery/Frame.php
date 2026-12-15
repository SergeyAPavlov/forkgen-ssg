<?php

declare(strict_types=1);

namespace ForkGen\Gallery;

/**
 * One picture of a plan after ordering and parsing its name (docs/spec.md, section 34):
 * the number in the plan, the source file and the named groups of the "parse" regex.
 */
final class Frame
{
    /**
     * @param array<string, string> $groups named groups of the "parse" regex, empty without it
     */
    public function __construct(
        public readonly int $number,
        public readonly string $file,
        public readonly string $name,
        public readonly array $groups,
    ) {}

    /**
     * Value of the "slug" group of the "parse" regex, "" without it.
     */
    public function slug(): string
    {
        return $this->groups['slug'] ?? '';
    }

    /**
     * Frame number for a name template: "{n}" is the plain number, "{n:02}" pads it with
     * zeros to the given width.
     */
    public function number(int $width = 0): string
    {
        return $width > 0 ? sprintf('%0' . $width . 'd', $this->number) : (string) $this->number;
    }
}
