<?php

declare(strict_types=1);

namespace ForkGen\Content;

use ForkGen\Config\SiteConfig;

/**
 * Builds the language mirrors of the directories (docs/spec.md, section 27.4): a mirror
 * exists where a directory has a file of that language, and every ancestor of a mirror is a
 * mirror too, so the root of a language is a page like the root of the site. A value of a
 * collection gets a version where at least one of its records is translated (section 27.5).
 */
final class LanguageMirror
{
    public function __construct(private readonly SiteConfig $config)
    {
    }

    /**
     * A mirror keeps the fields, the assets, the source and the mtime of the directory it
     * mirrors, so a version costs one struct per language and no second read of the content.
     *
     * @param array<string, ContentDirectory> $directories real directories and values, keyed by model path
     *
     * @return array<string, ContentDirectory> mirrors, keyed by their model path
     */
    public function build(array $directories, CollectionIndex $index): array
    {
        $mirrors = [];

        foreach ($this->config->languages as $language) {
            if ($language === $this->config->defaultLanguage()) {
                continue;
            }

            foreach ($directories as $path => $directory) {
                if ($directory->service || $directory->lang !== null) {
                    continue;
                }

                if ($directory->virtual) {
                    foreach ($index->recordsAt((string) $path) ?? [] as $record) {
                        if (isset($record->translations[$language])) {
                            $this->addMirror($mirrors, $directories, $language, (string) $path);
                            break;
                        }
                    }

                    continue;
                }

                if (isset($directory->translations[$language])) {
                    $this->addMirror($mirrors, $directories, $language, (string) $path);
                }
            }
        }

        return $mirrors;
    }

    /**
     * Adds a mirror and the mirrors of its ancestors, each built from the directory of the
     * same path: "/en/blog/hello" needs "/en/blog" and "/en", which may have no translation
     * of their own and fall back to their base fields (section 27.4).
     *
     * @param array<string, ContentDirectory> $mirrors
     * @param array<string, ContentDirectory> $directories
     */
    private function addMirror(array &$mirrors, array $directories, string $language, string $path): void
    {
        $segments = $path === '' ? [] : explode('/', $path);

        for ($length = count($segments); $length >= 0; $length--) {
            $base = implode('/', array_slice($segments, 0, $length));
            $mirror = $language . ($base === '' ? '' : '/' . $base);

            if (isset($mirrors[$mirror]) || !isset($directories[$base])) {
                continue;
            }

            $mirrors[$mirror] = $directories[$base]->mirror($language);
        }
    }
}
