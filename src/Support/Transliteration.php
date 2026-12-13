<?php

declare(strict_types=1);

namespace ForkGen\Support;

/**
 * Russian Cyrillic to Latin transliteration used for URL slugs and for suggestions in
 * content-name errors (docs/spec.md, sections 3.1 and 26.3).
 *
 * Only lowercase input is mapped: callers lowercase the value first. Every other character
 * goes through the caller's ASCII filter, so a value that cannot be transliterated still
 * fails with a clear error instead of leaking a non-ASCII name into the build.
 */
final class Transliteration
{
    /** @var array<string, string> */
    private const MAP = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
        'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'j', 'к' => 'k', 'л' => 'l', 'м' => 'm',
        'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
        'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'shh',
        'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'ju', 'я' => 'ja',
        'і' => 'i', 'ї' => 'i', 'є' => 'e', 'ґ' => 'g',
    ];

    /**
     * Replaces lowercase Russian letters with their Latin counterparts; other characters
     * are kept as written for the caller to filter.
     */
    public static function toLatin(string $value): string
    {
        return strtr($value, self::MAP);
    }
}
