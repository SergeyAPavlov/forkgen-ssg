<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * The 0.1 page model, kept only until the 0.2 generator replaces ContentLoader.
 *
 * @deprecated removed together with ContentLoader, Renderer and site/pages in 0.2.
 */
final class LegacyPage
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

    public function forkKey(): string
    {
        $key = preg_replace('/[^\p{L}\p{N}_.-]+/u', '-', str_replace('/', '-', $this->id));

        if ($key === null) {
            return 'page';
        }

        $key = trim($key, '-');

        return $key === '' ? 'page' : $key;
    }

    public function outputFile(string $outputDir): string
    {
        $relative = trim($this->path, '/');
        $directory = $relative === ''
            ? $outputDir
            : $outputDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);

        return $directory . DIRECTORY_SEPARATOR . 'index.html';
    }
}
