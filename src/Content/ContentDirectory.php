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
 */
final class ContentDirectory
{
    /**
     * @param array<string, FieldFile> $fields  field name => file
     * @param list<string>             $assets  absolute paths of files to copy as is
     * @param string|null              $mtime   modification time in UTC; null means the
     *                                          timestamp of "source", a virtual directory
     *                                          carries the newest one of its records
     * @param string|null              $value   display name of the collection value
     * @param int|null                 $count   number of records of the collection value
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
    ) {
    }

    /**
     * Directory name; the content root has no name.
     */
    public function name(): string
    {
        $position = strrpos($this->relative, '/');

        return $position === false ? $this->relative : substr($this->relative, $position + 1);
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
}
