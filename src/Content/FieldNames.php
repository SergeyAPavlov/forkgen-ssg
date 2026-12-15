<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * Field name rules shared by the content tree, fenced divs and the field resolver
 * (docs/spec.md, section 6.1).
 */
final class FieldNames
{
    /**
     * Names that built-in values own; files and fenced divs with these names are errors.
     */
    public const RESERVED = ['site', 'dir', 'env', 'now', 'item', 'page', 'block'];

    public static function isValid(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_-]*$/', $name) === 1;
    }

    public static function isReserved(string $name): bool
    {
        return in_array($name, self::RESERVED, true);
    }
}
