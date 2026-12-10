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
 */
final class ContentDirectory
{
    /**
     * @param array<string, FieldFile> $fields field name => file
     * @param list<string>             $assets absolute paths of files to copy as is
     */
    public function __construct(
        public readonly string $relative,
        public readonly string $source,
        public readonly bool $service,
        public readonly array $fields,
        public readonly array $assets,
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
     */
    public function mtime(): string
    {
        $timestamp = filemtime($this->source);

        return gmdate('Y-m-d\TH:i:s\Z', $timestamp === false ? 0 : $timestamp);
    }

    public function field(string $name): ?FieldFile
    {
        return $this->fields[$name] ?? null;
    }
}
