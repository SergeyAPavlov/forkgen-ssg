<?php

declare(strict_types=1);

namespace ForkGen\Generate;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\ContentLoader;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Render\Renderer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SergeyAPavlov\PhpForkJoin\ForkJoin;
use SergeyAPavlov\PhpForkJoin\Repository\InMemoryResultRepository;
use SergeyAPavlov\PhpForkJoin\Repository\ResultRepository;
use SplFileInfo;
use Throwable;

/**
 * Builds the site: every page is rendered in its own fork, then successful results
 * are written to the output directory.
 *
 * Fork-join gives per-page isolation: a template error fails only its own fork,
 * the other pages are still written and the error is reported in BuildReport::failures().
 */
final class SiteGenerator
{
    private readonly ContentLoader $loader;

    private readonly Renderer $renderer;

    private readonly ForkJoin $forkJoin;

    public function __construct(
        private readonly SiteConfig $config,
        ?ContentLoader $loader = null,
        ?Renderer $renderer = null,
        ?ResultRepository $repository = null,
    ) {
        $this->loader = $loader ?? new ContentLoader($config);
        $this->renderer = $renderer ?? new Renderer($config);
        $this->forkJoin = new ForkJoin($repository ?? new InMemoryResultRepository());
    }

    public function build(bool $clean = false): BuildReport
    {
        $startedAt = hrtime(true);

        if ($clean) {
            $this->clean();
        }

        $pages = $this->loader->load();

        if ($pages === []) {
            throw new ForkGenException(sprintf('No pages found in "%s".', $this->config->contentDir));
        }

        $this->prepareDirectory($this->config->outputDir);

        $tasks = [];

        foreach ($pages as $page) {
            $tasks[$page->forkKey()] = fn (): string => $this->renderer->render($page, $pages);
        }

        $results = $this->forkJoin->all($tasks);

        $written = [];

        /** @var array<string, string> $sources page path => source file */
        $sources = [];

        /** @var array<string, Throwable> $failures page path => render error */
        $failures = [];

        foreach ($pages as $page) {
            $sources[$page->path] = $page->source;
            $result = $results->get($page->forkKey());

            if (!$result->isSuccess()) {
                $failures[$page->path] = $result->error ?? new ForkGenException(sprintf(
                    'Page "%s" failed without an error.',
                    $page->source
                ));

                continue;
            }

            $file = $page->outputFile($this->config->outputDir);
            $this->prepareDirectory(dirname($file));

            if (file_put_contents($file, (string) $result->value, LOCK_EX) === false) {
                throw new ForkGenException(sprintf('Cannot write "%s".', $file));
            }

            $written[] = $page->path;
        }

        return new BuildReport(
            pageCount: count($pages),
            written: $written,
            failures: $failures,
            seconds: (hrtime(true) - $startedAt) / 1_000_000_000,
            forkCount: $this->forkJoin->repository()->count(),
            sources: $sources,
        );
    }

    /**
     * Removes the output directory before the build.
     */
    private function clean(): void
    {
        $target = $this->config->outputDir;

        if (!is_dir($target)) {
            return;
        }

        $real = realpath($target) ?: $target;
        $workingDirectory = realpath((string) getcwd()) ?: (string) getcwd();

        if ($real === $workingDirectory || dirname($real) === $real) {
            throw new ForkGenException(sprintf('Refusing to clean "%s": it is the working directory or a filesystem root.', $target));
        }

        $sources = [$this->config->contentDir, $this->config->templatesDir];

        if ($this->config->assetsDir !== null) {
            $sources[] = $this->config->assetsDir;
        }

        foreach ($sources as $source) {
            $sourceReal = realpath($source) ?: $source;

            if (self::isInside($real, $sourceReal)) {
                throw new ForkGenException(sprintf(
                    'Refusing to clean "%s": it contains the site sources "%s".',
                    $target,
                    $source
                ));
            }

            if (self::isInside($sourceReal, $real)) {
                throw new ForkGenException(sprintf(
                    'Refusing to clean "%s": it is inside the site sources "%s".',
                    $target,
                    $source
                ));
            }
        }

        $this->removeDirectory($real);
    }

    private static function isInside(string $parentPath, string $path): bool
    {
        $parentPath = self::comparablePath($parentPath);
        $path = self::comparablePath($path);

        if ($path === $parentPath) {
            return true;
        }

        return str_starts_with($path, rtrim($parentPath, '/') . '/');
    }

    private static function comparablePath(string $path): string
    {
        $real = realpath($path);

        $path = str_replace('\\', '/', $real !== false ? $real : $path);
        $path = rtrim($path, '/');

        if ($path === '') {
            return '/';
        }

        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    }

    private function removeDirectory(string $directory): void
    {
        /** @var SplFileInfo $entry */
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        ) as $entry) {
            if ($entry->isDir()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }

        rmdir($directory);
    }

    private function prepareDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new ForkGenException(sprintf('Cannot create directory "%s".', $directory));
        }
    }
}
