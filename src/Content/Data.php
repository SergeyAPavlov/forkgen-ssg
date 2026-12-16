<?php

declare(strict_types=1);

namespace ForkGen\Content;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Hook\FieldText;
use ForkGen\Hook\Hooks;
use ForkGen\Log\Logger;

/**
 * Data files outside the content tree: the "data_dir" of docs/spec.md, section 37.
 *
 * A file "faq.md" in the data directory is the value "data.faq", a file "nav/items.html"
 * is "data.nav.items": the name is the path without its extension, the segments joined with
 * dots. Only ".md", ".html" and ".txt" are data files: the formats of section 6.3 with the
 * same rendering rules. Names are validated by FieldNames::isValid() per segment; hidden
 * (".") and service ("_") directories and files are skipped, as in the content tree; two
 * files with one name (".md" and ".html") are an error, not a choice.
 *
 * The directory is read once per build, during validation: a name error, a bad extension, a
 * collision or a hook failure stops the build before any page is forked. The text of a file
 * is normalized and passed through the "field_text" hook (section 36.4) here, so the
 * renderer, the fingerprint and the hook all see the same text.
 */
final class Data
{
    /** Formats of a data file, the same three as a text field (section 6.3). */
    private const FORMATS = ['md', 'html', 'txt'];

    /**
     * @param array<string, array{name: string, file: string, display: string, format: string, text: string}> $entries
     *                                                                                                              name (dotted) => value, sorted by name
     */
    private function __construct(private readonly array $entries) {}

    /**
     * Data of a site without "data_dir": every "data.*" value is an error of the resolver.
     */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * Reads the data directory of the config (docs/spec.md, section 37.3).
     *
     * @throws ForkGenException when a file of the directory is not a valid data value
     */
    public static function load(SiteConfig $config, ?Hooks $hooks = null, ?Logger $logger = null): self
    {
        if ($config->dataDir === null) {
            return self::none();
        }

        /** @var list<string> $errors */
        $errors = [];
        /** @var array<string, array{name: string, file: string, display: string, format: string, text: string}> $entries */
        $entries = [];

        self::walk($config->dataDir, '', self::base($config->dataDir), $hooks, $entries, $errors);

        if ($errors !== []) {
            throw new ForkGenException(implode(PHP_EOL, $errors));
        }

        ksort($entries, SORT_STRING);

        $logger?->debug(sprintf(
            'data: %d file(s) from "%s"',
            count($entries),
            $config->dataDir,
        ));

        return new self($entries);
    }

    public function has(string $name): bool
    {
        return isset($this->entries[$name]);
    }

    /**
     * Value of a name ("faq", "nav.items"), null when the data directory has no such file.
     *
     * @return array{name: string, file: string, display: string, format: string, text: string}|null
     */
    public function entry(string $name): ?array
    {
        return $this->entries[$name] ?? null;
    }

    /**
     * Every data file, sorted by name: the fingerprint of section 37.6 hashes all of them.
     *
     * @return array<string, array{name: string, file: string, display: string, format: string, text: string}>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * @param array<string, array{name: string, file: string, display: string, format: string, text: string}> $entries
     * @param list<string>                                                                                      $errors
     */
    private static function walk(
        string $directory,
        string $relative,
        string $base,
        ?Hooks $hooks,
        array &$entries,
        array &$errors,
    ): void {
        $items = scandir($directory);

        if ($items === false) {
            $errors[] = sprintf('Cannot read directory "%s".', $directory);

            return;
        }

        sort($items, SORT_STRING);

        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || str_starts_with($item, '.') || str_starts_with($item, '_')) {
                continue;
            }

            $absolute = $directory . DIRECTORY_SEPARATOR . $item;
            $path = $relative === '' ? $item : $relative . '/' . $item;
            $display = $base . '/' . $path;

            if (is_dir($absolute)) {
                self::walk($absolute, $path, $base, $hooks, $entries, $errors);

                continue;
            }

            $extension = pathinfo($item, PATHINFO_EXTENSION);

            if (!in_array($extension, self::FORMATS, true)) {
                $errors[] = sprintf(
                    'Invalid data file "%s": only ".md", ".html" and ".txt" files are allowed.',
                    $display,
                );

                continue;
            }

            $stem = substr($path, 0, strlen($path) - strlen($extension) - 1);
            $segments = explode('/', $stem);

            foreach ($segments as $segment) {
                if (!FieldNames::isValid($segment)) {
                    $errors[] = sprintf(
                        'Invalid data name "%s": the segment "%s" must start with a lowercase letter and contain only lowercase letters, digits, "_" and "-".',
                        $display,
                        $segment,
                    );

                    continue 2;
                }
            }

            $name = implode('.', $segments);

            if (isset($entries[$name])) {
                $errors[] = sprintf(
                    'Duplicate data value "data.%s": "%s" and "%s".',
                    $name,
                    $entries[$name]['display'],
                    $display,
                );

                continue;
            }

            $contents = file_get_contents($absolute);

            if ($contents === false) {
                $errors[] = sprintf('Cannot read data file "%s".', $display);

                continue;
            }

            $text = Markdown::normalize($contents);

            if ($hooks !== null) {
                try {
                    $text = $hooks->fieldText(new FieldText('data.' . $name, $display, $extension, null, $text));
                } catch (ForkGenException $error) {
                    $errors[] = $error->getMessage();

                    continue;
                }
            }

            $entries[$name] = [
                'name' => $name,
                'file' => $absolute,
                'display' => $display,
                'format' => $extension,
                'text' => $text,
            ];
        }
    }

    /**
     * Name of the data directory as diagnostics show it: "data" for "site/data".
     */
    private static function base(string $directory): string
    {
        return basename(rtrim(str_replace('\\', '/', $directory), '/'));
    }
}
