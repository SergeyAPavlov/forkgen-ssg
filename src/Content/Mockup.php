<?php

declare(strict_types=1);

namespace ForkGen\Content;

use ForkGen\Exceptions\ForkGenException;

/**
 * One mockup file with the regions marked by HTML comments (docs/spec.md, section 29.3).
 *
 * A mockup is a design reference, not a page template: only the bytes between a "#region"
 * line and its "#endregion" line become a template, the rest of the file is dropped
 * (section 29.9). The body is copied as written — no re-indent, no escaping, no placeholder
 * substitution — because placeholders are written straight into the mockup (section 29.4).
 *
 * The parser never stops at the first defect: every markup error is collected with its line
 * number in the mockup file, so a broken mockup reports the whole list at once (section
 * 29.3). Nothing is written while the list is not empty (section 29.6).
 */
final class Mockup
{
    /** A marker line: the indentation and the spaces inside the comment are optional. */
    private const REGION = '/^[ \t]*<!--[ \t]*#region(?:[ \t]+(.*?))?[ \t]*-->[ \t]*$/';

    private const END_REGION = '/^[ \t]*<!--[ \t]*#endregion(?:[ \t]+(.*?))?[ \t]*-->[ \t]*$/';

    /**
     * Name of a mockup and of a region: the rule of section 3.1 without the service "_" as
     * the first character and without the "." of file names (section 29.3).
     */
    private const NAME = '/^\p{Ll}[\p{Ll}\p{Nd}_-]*$/u';

    /**
     * @param string                $file     absolute path of the mockup
     * @param string                $name     name of the mockup: the file name without ".html"
     * @param array<string, string> $regions  region name => body in order of appearance
     * @param list<string>          $errors   markup errors, each with its line number
     * @param list<string>          $warnings empty regions and a mockup without regions
     */
    private function __construct(
        public readonly string $file,
        public readonly string $name,
        public readonly array $regions,
        public readonly array $errors,
        public readonly array $warnings,
    ) {
    }

    /**
     * @throws ForkGenException when the file cannot be read
     */
    public static function fromFile(string $file): self
    {
        $source = file_get_contents($file);

        if ($source === false) {
            throw new ForkGenException(sprintf('Cannot read mockup "%s".', $file));
        }

        return self::parse($file, $source);
    }

    public static function parse(string $file, string $source): self
    {
        $name = pathinfo($file, PATHINFO_FILENAME);

        /** @var list<string> $errors */
        $errors = [];

        if (preg_match(self::NAME, $name) !== 1) {
            $errors[] = sprintf(
                'Invalid mockup name "%s" in "%s": only lowercase letters, digits, "-" and "_" are allowed.',
                $name,
                $file
            );
        }

        /** @var array<string, string> $regions */
        $regions = [];

        /** @var list<array{name: string, line: int, emit: bool}> $stack open regions, outermost first */
        $stack = [];

        /** Body of the innermost open region; a nested region shares it (section 29.3). */
        $body = '';

        // Line numbers are counted on the original file: the parser only folds "\r\n", which
        // cannot move a line, so "(line 12)" matches the editor (section 29.6).
        foreach (explode("\n", str_replace("\r\n", "\n", $source)) as $index => $line) {
            $number = $index + 1;

            if (!str_contains($line, '#region') && !str_contains($line, '#endregion')) {
                if ($stack !== []) {
                    $body .= $line . "\n";
                }

                continue;
            }

            if (preg_match(self::REGION, $line, $matches) === 1) {
                $region = trim($matches[1] ?? '');
                $outer = $stack === [];

                if ($region === '') {
                    $errors[] = sprintf('"#region" requires a name in "%s" (line %d).', $file, $number);
                    continue;
                }

                if (preg_match(self::NAME, $region) !== 1) {
                    $errors[] = sprintf(
                        'Invalid region name "%s" in "%s" (line %d): only lowercase letters, digits, "-" and "_" are allowed, starting with a letter.',
                        $region,
                        $file,
                        $number
                    );

                    // The closing marker still pairs with this one, so the invalid name is
                    // reported once instead of turning its "#endregion" into a second error.
                    $stack[] = ['name' => $region, 'line' => $number, 'emit' => false];

                    if ($outer) {
                        $body = '';
                    }

                    continue;
                }

                if (!$outer) {
                    $errors[] = sprintf(
                        'Nested region "%s" in "%s" (line %d): a region cannot contain a region, compose templates with an include.',
                        $region,
                        $file,
                        $number
                    );
                    $stack[] = ['name' => $region, 'line' => $number, 'emit' => false];
                    continue;
                }

                if (isset($regions[$region])) {
                    $errors[] = sprintf('Duplicate region "%s" in "%s" (line %d).', $region, $file, $number);
                    $stack[] = ['name' => $region, 'line' => $number, 'emit' => false];
                    $body = '';
                    continue;
                }

                $stack[] = ['name' => $region, 'line' => $number, 'emit' => true];
                $body = '';
                continue;
            }

            if (preg_match(self::END_REGION, $line, $matches) === 1) {
                $region = trim($matches[1] ?? '');

                if ($stack === []) {
                    $errors[] = sprintf('"#endregion" without "#region" in "%s" (line %d).', $file, $number);
                    continue;
                }

                /** @var array{name: string, line: int, emit: bool} $frame */
                $frame = array_pop($stack);

                if ($region === '') {
                    $errors[] = sprintf('"#endregion" requires a name in "%s" (line %d).', $file, $number);
                } elseif ($region !== $frame['name']) {
                    $errors[] = sprintf(
                        'Mismatched "#endregion %s" in "%s" (line %d): it closes "#region %s".',
                        $region,
                        $file,
                        $number,
                        $frame['name']
                    );
                }

                if ($frame['emit']) {
                    $regions[$frame['name']] = $body;
                }

                continue;
            }

            $errors[] = sprintf(
                'Malformed region marker "%s" in "%s" (line %d).',
                rtrim($line),
                $file,
                $number
            );
        }

        foreach ($stack as $frame) {
            $errors[] = sprintf('Unclosed region "%s" in "%s" (line %d).', $frame['name'], $file, $frame['line']);
        }

        /** @var list<string> $warnings */
        $warnings = [];

        if ($regions === [] && $errors === []) {
            $warnings[] = sprintf('mockup "%s" has no regions', $name);
        }

        foreach ($regions as $region => $contents) {
            if ($contents === '') {
                $warnings[] = sprintf('region "%s" of "%s" is empty', $region, $name);
            }
        }

        return new self($file, $name, $regions, $errors, $warnings);
    }
}
