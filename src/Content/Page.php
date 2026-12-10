<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * A single content page: where it renders, which template it uses and what data it passes.
 */
final class Page
{
    /**
     * @param array<string, mixed> $data variables exposed to the page template
     */
    public function __construct(
        public readonly string $id,
        public readonly string $path,
        public readonly string $title,
        public readonly string $template,
        public readonly array $data,
        public readonly string $source,
    ) {
    }

    /**
     * Fork key of the page: fork ids must not contain "/" or whitespace.
     */
    public function forkKey(): string
    {
        $key = preg_replace('/[^A-Za-z0-9_.-]+/', '-', str_replace('/', '-', $this->id));

        return $key === null || $key === '' ? 'page' : $key;
    }

    /**
     * Directory-style output: "/" becomes index.html, "/about/" becomes about/index.html.
     */
    public function outputFile(string $outputDir): string
    {
        $relative = trim($this->path, '/');
        $directory = $relative === ''
            ? $outputDir
            : $outputDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);

        return $directory . DIRECTORY_SEPARATOR . 'index.html';
    }
}
