<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * A directory of the content tree that can be used as a page or as a block source
 * (docs/spec.md, section 3).
 *
 * "relative" is the slash-separated path inside the content root ("" for the root);
 * service directories (names starting with "_") hold shared content: they are never
 * routed and never copied to the output, but blocks may point at them explicitly.
 *
 * A virtual directory has no directory of its own in the content root: a collection
 * generates one per value with the records of that value (section 26.5). It lives in the
 * tree under its model path, keeps no fields and no assets, and answers "value" and
 * "count" to the dir.value and dir.count built-ins (section 26.6).
 *
 * A language version of a directory is a mirror (section 27.4): it has the fields, the
 * assets, the source and the mtime of the directory it mirrors, plus the language code in
 * "lang" and in "relative" ("en/blog/hello"). Its translations are kept apart, so a
 * "<field>.<lang>.<ext>" file never shadows the base field of the default language.
 *
 * "children" lists the direct subdirectories of the directory in the tree and is the count
 * of the "dir.count" built-in for an ordinary directory (section 8): the subdirectories of
 * its own language without service ("_") ones, and for a mirror only those subdirectories
 * that have a version in the language. A file never counts, and a virtual directory has no
 * subdirectories: its "dir.count" is the number of records of its value (section 26.6).
 */
final class ContentDirectory
{
    /**
     * @param array<string, FieldFile>                    $fields       field name => file; a field of an image
     *                                                                  format is listed in "assets" as well (section
     *                                                                  33)
     * @param list<string>                                $assets       absolute paths of files to copy as is
     * @param string|null                                 $mtime        modification time in UTC; null means the
     *                                                                   timestamp of "source", a virtual directory
     *                                                                   carries the newest one of its records
     * @param string|null                                 $value        display name of the collection value
     * @param int|null                                    $count        number of records of the collection value
     * @param string|null                                 $lang         language code of a mirror, null for the
     *                                                                   default language (section 27.4)
     * @param array<string, array<string, FieldFile>>      $translations language code => field name => file
     * @param list<string>                                $children     names of the direct subdirectories of this
     *                                                                   directory in the tree (section 8)
     */
    public function __construct(
        public readonly string $relative,
        public readonly string $source,
        public readonly bool $service,
        public readonly array $fields,
        public readonly array $assets,
        private readonly ?string $mtime = null,
        public readonly bool $virtual = false,
        public readonly ?string $value = null,
        public readonly ?int $count = null,
        public readonly ?string $lang = null,
        public readonly array $translations = [],
        public readonly array $children = [],
    ) {}

    /**
     * Directory name; the content root has no name. A language version answers with the name
     * of the directory it mirrors, so "en/blog" is "blog" and "en" is the root (section 27.4).
     */
    public function name(): string
    {
        $path = ltrim($this->routePath(), '/');
        $position = strrpos($path, '/');

        return $position === false ? $path : substr($path, $position + 1);
    }

    /**
     * Path relative to the content root, "/" for the root.
     */
    public function path(): string
    {
        return $this->relative === '' ? '/' : '/' . $this->relative;
    }

    /**
     * URL path with a trailing slash, "/" for the root.
     */
    public function url(): string
    {
        return $this->relative === '' ? '/' : '/' . $this->relative . '/';
    }

    /**
     * Modification time in UTC, as the dir.mtime built-in expects it (docs/spec.md, section 8).
     * A virtual directory carries the newest timestamp of its records (section 26.8).
     */
    public function mtime(): string
    {
        if ($this->mtime !== null) {
            return $this->mtime;
        }

        $timestamp = filemtime($this->source);

        return gmdate('Y-m-d\TH:i:s\Z', $timestamp === false ? 0 : $timestamp);
    }

    public function field(string $name): ?FieldFile
    {
        return $this->fields[$name] ?? null;
    }

    /**
     * Translated field of this directory: "<name>.<lang>.<ext>", null when the language
     * does not translate the field (the resolver falls back to field(), section 27.6).
     */
    public function translation(string $name, string $lang): ?FieldFile
    {
        return $this->translations[$lang][$name] ?? null;
    }

    /**
     * Path a route matches: the path of section 27.4 without the language prefix, so a
     * mirror matches the same route as the directory it mirrors ("/en/blog" is "/blog").
     */
    public function routePath(): string
    {
        if ($this->lang === null) {
            return $this->path();
        }

        $relative = ltrim(substr($this->relative, strlen($this->lang)), '/');

        return $relative === '' ? '/' : '/' . $relative;
    }

    /**
     * Language version of this directory (section 27.4): the same fields, assets, source and
     * timestamp under the prefix "<lang>/", with the language code set. Everything else stays
     * as it is, so a mirror reads the translations of the directory it mirrors and falls back
     * to its base fields (section 27.6).
     *
     * @param list<string> $children names of the direct subdirectories of the version: the
     *                               subdirectories of the base directory that have a mirror in
     *                               the language (section 8)
     */
    public function mirror(string $lang, array $children = []): self
    {
        return new self(
            relative: $lang . ($this->relative === '' ? '' : '/' . $this->relative),
            source: $this->source,
            service: $this->service,
            fields: $this->fields,
            assets: $this->assets,
            mtime: $this->mtime,
            virtual: $this->virtual,
            value: $this->value,
            count: $this->count,
            lang: $lang,
            translations: $this->translations,
            children: $children,
        );
    }
}
