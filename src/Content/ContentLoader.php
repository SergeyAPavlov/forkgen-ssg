<?php

declare(strict_types=1);

namespace ForkGen\Content;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Discovers pages in the pages directory and reads them.
 *
 * Every page is a PHP file returning an array:
 *   ['title' => 'About', 'path' => '/about/', 'template' => 'page', 'data' => [...]]
 * "path" may be omitted: it is derived from the file location (pages/blog/hello.php → /blog/hello/).
 *
 * @deprecated removed together with LegacyPage, Renderer and site/pages in 0.2.
 */
final class ContentLoader
{
    public function __construct(private readonly SiteConfig $config)
    {
    }

    /**
     * @return list<LegacyPage> pages ordered by their URL path
     *
     * @throws ForkGenException when two pages claim the same path or the same fork key
     */
    public function load(): array
    {
        $pages = [];

        /** @var array<string, LegacyPage> $forkKeys fork key => page that already owns it */
        $forkKeys = [];

        foreach ($this->files() as $file) {
            $page = $this->page($file);

            if (isset($pages[$page->path])) {
                throw new ForkGenException(sprintf(
                    'Duplicate page path "%s" in "%s" and "%s".',
                    $page->path,
                    $pages[$page->path]->source,
                    $page->source
                ));
            }

            $forkKey = $page->forkKey();

            if (isset($forkKeys[$forkKey])) {
                throw new ForkGenException(sprintf(
                    'Pages "%s" and "%s" share the fork key "%s", so one build result would overwrite the other; rename one of the page files.',
                    $forkKeys[$forkKey]->source,
                    $page->source,
                    $forkKey
                ));
            }

            $forkKeys[$forkKey] = $page;
            $pages[$page->path] = $page;
        }

        $ordered = array_values($pages);
        usort($ordered, static fn (LegacyPage $left, LegacyPage $right): int => strcmp($left->path, $right->path));

        return $ordered;
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        $directory = $this->config->contentDir;

        if (!is_dir($directory)) {
            throw new ForkGenException(sprintf('Content directory "%s" was not found.', $directory));
        }

        $files = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)) as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    private function page(string $file): LegacyPage
    {
        /** @var mixed $data */
        $data = require $file;

        if (!is_array($data)) {
            throw new ForkGenException(sprintf('Page "%s" must return an array.', $file));
        }

        $title = $data['title'] ?? null;

        if (!is_string($title) || trim($title) === '') {
            throw new ForkGenException(sprintf('Page "%s" requires a non-empty string "title".', $file));
        }

        $template = $data['template'] ?? 'page';

        if (!is_string($template) || trim($template) === '') {
            throw new ForkGenException(sprintf('Page "%s" has an invalid "template" value.', $file));
        }

        $pageData = $data['data'] ?? [];

        if (!is_array($pageData)) {
            throw new ForkGenException(sprintf('Page "%s" has a non-array "data" value.', $file));
        }

        $id = $this->id($file);
        $path = $data['path'] ?? null;

        return new LegacyPage(
            id: $id,
            path: $this->normalizePath(is_string($path) ? $path : $this->pathFromId($id)),
            title: trim($title),
            template: trim($template),
            data: $pageData,
            source: $file,
        );
    }

    private function id(string $file): string
    {
        $relative = substr($file, strlen($this->config->contentDir) + 1, -4);

        return str_replace('\\', '/', $relative);
    }

    private function pathFromId(string $id): string
    {
        if ($id === 'index') {
            return '/';
        }

        if (str_ends_with($id, '/index')) {
            return '/' . substr($id, 0, -strlen('/index')) . '/';
        }

        return '/' . $id . '/';
    }

    private function normalizePath(string $path): string
    {
        $path = trim($path);

        if ($path === '' || $path === '/') {
            return '/';
        }

        return '/' . trim($path, '/') . '/';
    }
}
