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
     *
     * Path separators become "-" (blog/hello → blog-hello), any other character that
     * cannot appear in a fork id is replaced by "-". Letters and digits of every script
     * survive, so a non-ASCII page id stays readable (контакты → контакты).
     *
     * Different pages may still produce the same key (blog/hello and blog-hello);
     * ContentLoader rejects such a site instead of letting one fork overwrite another.
     */
    public function forkKey(): string
    {
        $key = preg_replace('/[^\p{L}\p{N}_.-]+/u', '-', str_replace('/', '-', $this->id));

        if ($key === null) {
            return 'page';
        }

        $key = trim($key, '-');

        return $key === '' ? 'page' : $key;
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
