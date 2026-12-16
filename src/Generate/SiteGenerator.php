<?php

declare(strict_types=1);

namespace ForkGen\Generate;

use DateTimeImmutable;
use DateTimeZone;
use ForkGen\Config\SiteConfig;
use ForkGen\Content\CanonicalUrl;
use ForkGen\Content\Data;
use ForkGen\Content\FieldResolver;
use ForkGen\Content\Page;
use ForkGen\Content\SiteTree;
use ForkGen\Content\SiteTreeLoader;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Hook\Asset;
use ForkGen\Hook\HookLoader;
use ForkGen\Hook\Hooks;
use ForkGen\Hook\PageResult;
use ForkGen\Log\Logger;
use ForkGen\Render\BlockRenderer;
use ForkGen\Render\PageRenderer;
use ForkGen\Render\TemplateRenderer;
use ForkGen\Schema\Route;
use ForkGen\Schema\Schema;
use ForkGen\Schema\SchemaLoader;
use ForkGen\Support\Path;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SergeyAPavlov\PhpForkJoin\ForkJoin;
use SergeyAPavlov\PhpForkJoin\Repository\InMemoryResultRepository;
use SergeyAPavlov\PhpForkJoin\Repository\ResultRepository;
use SergeyAPavlov\PhpForkJoin\Result\ForkKey;
use SplFileInfo;
use Throwable;

/**
 * Builds the site of the 0.3 model (docs/spec.md, sections 10, 13 and 19.3).
 *
 * Validation runs first and completely: a broken config, routes file, content name, fenced
 * div or template stops the build before anything is cleaned or written (section 12.1). Then
 * every page is rendered in its own fork and includes render in child forks of that page
 * (section 19.2), so a broken block fails only its own page; the rest are written, the
 * error lands in BuildReport::failures() and the CLI returns 1.
 * Assets are copied after the pages: content files keep their relative path, the assets
 * directory lands in "<output>/<basename>/" (sections 10.2 and 10.3). The same name is the
 * URL segment behind "site.assets_url" (section 22.4), so the copy and the link agree.
 *
 * The 0.3 incremental build (section 19.3) works after validation: when "incremental" is
 * on, every page gets a content key from PageFingerprint, and a page whose key and output
 * file are unchanged is not forked at all — it is reported as "unchanged" in
 * BuildReport::skipped. Pages that read the build moment ("uses now") are rebuilt every
 * time. The cache is written after the pages, so an interrupted build keeps the previous
 * one and the next build simply renders more.
 *
 * The 0.7 div cache (section 25.2) is the same file and shortens validation itself: it is
 * loaded before the content tree, so unchanged markdown is not parsed for div names.
 * --clean deletes the file, so a cleaning build validates everything and then starts the
 * section from scratch, which is exactly what "full validation" means.
 *
 * The SEO release (section 24) adds two output files that are not content directories: a
 * page may name its file with "page_file" ("404.html", "feed.xml"), and "sitemap: true"
 * writes "sitemap.xml" after the pages, before the assets, so an asset cannot overwrite it.
 *
 * The 1.4 logging (section 31.2) gives the generator an optional logger that receives
 * "debug" records only: the cache decision and the fork key of every page, every written
 * file and every copied asset, and the include chains of the renderer. The fingerprint
 * hashes stay out of the log, so a debug run of a large site stays readable; the records
 * never change what is built.
 *
 * The 1.5 site blocks (section 32) are handed to PageRenderer (render once per page) and
 * to PageFingerprint (their directories and templates are material of every page, because
 * "block.<name>" can appear in any template).
 *
 * The 2.0 hooks (section 36) are loaded at the start of the build, before the schema, the
 * data directory and "--clean": a broken hook stops the build before anything is deleted or
 * written. The "field_text" hook travels with the loader, the index and the resolver into
 * every text read; the "page_rendered" hook changes the HTML of a page after its fork
 * returned and before it is written, so its failure is a failure of that page; the
 * "after_build" hook runs once after the assets are copied, only when no page failed.
 *
 * The data directory of section 37 is read after the schema, before the content tree: a
 * broken data file joins the validation errors and stops the build before the first fork,
 * and the data values reach the resolver as built-in values of section 8.
 *
 * The "asset" hook of section 38 replaces the copy of every asset of the content tree and of
 * the assets directory: the collision with the pages is checked and the directory is created
 * here, the bytes of the output file are the hook's — the file itself, other bytes, several
 * files or nothing at all. Without the hook the asset is copied, exactly as in sections 10.2
 * and 10.3. The hook has no fingerprint line: the HTML of a page never depends on the bytes
 * of an asset.
 */
final class SiteGenerator
{
    /**
     * ISO-8601 with seconds and either "Z" or an offset: "2026-01-01T00:00:00Z".
     */
    private const NOW_PATTERN = '/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})(Z|[+-]\d{2}:\d{2})$/';

    private readonly ForkJoin $forkJoin;

    public function __construct(
        private readonly SiteConfig $config,
        ?ResultRepository $repository = null,
        private readonly ?Logger $logger = null,
    ) {
        $this->forkJoin = new ForkJoin($repository ?? new InMemoryResultRepository());
    }

    /**
     * Parses the "--now" option and converts it to the ISO-8601 UTC form of section 8,
     * so the HTML does not depend on the time zone of the machine.
     *
     * @throws ForkGenException when the value is not a valid ISO-8601 date and time
     */
    public static function normalizeNow(string $value): string
    {
        if (preg_match(self::NOW_PATTERN, $value, $matches) === 1) {
            $offset = $matches[3] === 'Z' ? '+00:00' : $matches[3];

            $date = DateTimeImmutable::createFromFormat(
                '!Y-m-d\TH:i:sP',
                $matches[1] . 'T' . $matches[2] . $offset,
                new DateTimeZone('UTC'),
            );

            $errors = DateTimeImmutable::getLastErrors();

            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
            }
        }

        throw new ForkGenException(sprintf(
            'Invalid --now value "%s", expected ISO-8601 like "2026-01-01T00:00:00Z".',
            $value,
        ));
    }

    /**
     * @param string|null $now         build moment; null uses the current time, "--now"
     *                                 passes an already normalized value for reproducible
     *                                 builds
     * @param bool|null   $incremental overrides "incremental" of the config; the dev
     *                                 server of section 23 forces it on
     *
     * @throws ForkGenException when the site is invalid or no page is left to build
     */
    public function build(bool $clean = false, ?string $now = null, ?bool $incremental = null): BuildReport
    {
        $startedAt = hrtime(true);
        $now = $now === null ? gmdate('Y-m-d\TH:i:s\Z') : self::normalizeNow($now);
        $incremental = $incremental ?? $this->config->incremental;

        // The div cache of section 25.2 is read before validation, because validation is the
        // phase it speeds up. --clean deletes the file further down, so a cleaning build
        // starts from an empty cache instead of reading entries it is about to drop.
        $cache = $incremental && !$clean ? BuildCache::load($this->config->cacheDirectory(), $this->logger) : null;

        // Hooks are required before anything else is read (section 36.3): a missing or broken
        // hook is a validation error, so the build stops before "--clean" and the first fork.
        $hooks = HookLoader::load($this->config, $this->logger);
        $schema = (new SchemaLoader($this->config, $this->logger))->load();
        $data = Data::load($this->config, $hooks, $this->logger);
        $tree = (new SiteTreeLoader($this->config, $cache, $this->logger, $hooks))->load($schema);

        // The origin of the sitemap is part of validation: a build without "base_url" must
        // stop before anything is cleaned, written or cached (sections 12.1 and 24.3).
        $sitemapBase = $this->config->sitemap
            ? CanonicalUrl::base($schema->vars, 'Config "sitemap"')
            : null;

        if ($clean) {
            $this->clean();
        }

        // The index of the collections is built by the tree loader before the first page, so
        // the "|links" filter reads the same values the "/tags/" pages list (section 30.6).
        $resolver = new FieldResolver(
            $this->config,
            $schema,
            $now,
            collections: $tree->collections,
            hooks: $hooks,
            data: $data,
        );
        $renderer = new PageRenderer(new BlockRenderer(
            $this->config,
            $tree,
            $resolver,
            new TemplateRenderer($this->config, $resolver, $this->forkJoin, $this->logger),
        ), $schema);

        $this->prepareDirectory($this->config->outputDir);

        // A cleaning build has no cache yet: the file was removed, so this is an empty one. It
        // collects the page keys of the build that started over; the div section of a cleaning
        // build stays empty and fills on the next one, because validation ran before it.
        $cache ??= $incremental ? BuildCache::load($this->config->cacheDirectory(), $this->logger) : null;
        $fingerprints = new PageFingerprint($this->config, $tree, $schema->blocks, $schema, $hooks, $data);

        /** @var array<string, string> $skipped path => reason */
        $skipped = [];

        foreach ($tree->skipped as $path) {
            $skipped[$path] = BuildReport::SKIP_NO_ROUTE;
        }

        $tasks = [];

        /** @var array<string, true> $reused pages served from the cache */
        $reused = [];

        /** @var array<string, string> $keys page path => content key to keep */
        $keys = [];

        /** @var array<string, string> $pageKeys page path => content key of this build */
        $pageKeys = [];

        /** @var array<string, string> $outputs comparable output file => page path */
        $outputs = [];

        foreach ($tree->pages as $page) {
            $route = self::routeOf($schema, $page);

            if ($route === null) {
                throw new ForkGenException(sprintf(
                    'Page "%s" has no route; the content tree and the schema disagree.',
                    $page->url(),
                ));
            }

            $comparable = Path::comparable($page->outputFile($this->config->outputDir));

            if (isset($outputs[$comparable])) {
                throw new ForkGenException(sprintf(
                    'Output collision: "%s" is written by the pages of "%s" and "%s".',
                    $this->displayOutputFile($page->outputFile($this->config->outputDir)),
                    $outputs[$comparable],
                    $page->path,
                ));
            }

            $outputs[$comparable] = $page->path;

            $fingerprint = $fingerprints->of($page, $route);

            if ($cache !== null) {
                if ($fingerprint['cacheable'] && $cache->isFresh(
                    $page->url(),
                    $fingerprint['key'],
                    $page->outputFile($this->config->outputDir),
                )) {
                    $skipped[$page->url()] = BuildReport::SKIP_UNCHANGED;
                    $reused[$page->url()] = true;
                    $keys[$page->url()] = $fingerprint['key'];
                    $this->logger?->debug(sprintf('page %s: unchanged, reused', $page->url()));

                    continue;
                }

                if (!$fingerprint['cacheable']) {
                    $skipped[$page->url()] = BuildReport::SKIP_USES_NOW;
                    $this->logger?->debug(sprintf('page %s: uses now, rebuild', $page->url()));
                } else {
                    $pageKeys[$page->url()] = $fingerprint['key'];
                    $this->logger?->debug(sprintf('page %s: cache miss, rebuild', $page->url()));
                }
            }

            $key = ForkKey::of($page->forkKey());

            $this->logger?->debug(sprintf('page %s: fork %s', $page->url(), $page->forkKey()));

            $tasks[$page->forkKey()] = static fn(): string => $renderer->render($route, $page, $key);
        }

        $results = $this->forkJoin->all($tasks);

        $written = [];

        /** @var array<string, string> $sources page path => content directory */
        $sources = [];

        /** @var array<string, Throwable> $failures page path => render error */
        $failures = [];

        /** @var array<string, true> $files normalized paths written by pages */
        $files = [];

        foreach ($tree->pages as $page) {
            $sources[$page->url()] = $this->displayDirectory($page->data);

            if (isset($reused[$page->url()])) {
                // A reused page still owns its file: an asset must not overwrite it.
                $files[Path::comparable($page->outputFile($this->config->outputDir))] = true;

                continue;
            }

            $result = $results->get($page->forkKey());

            if (!$result->isSuccess()) {
                $failures[$page->url()] = $result->error ?? new ForkGenException(sprintf(
                    'Page "%s" failed without an error.',
                    $page->url(),
                ));

                continue;
            }

            $file = $page->outputFile($this->config->outputDir);
            $output = new PageResult(
                $page->url(),
                $this->displayOutputFile($file),
                $page->lang,
                (string) $result->value,
            );

            // The "page_rendered" hook of section 36.5 runs in the build process, after the fork
            // returned and before the file is written: a failure is a failure of that page.
            try {
                $hooks->pageRendered($output);
            } catch (ForkGenException $error) {
                $failures[$page->url()] = $error;

                continue;
            }

            $this->write($file, $output->html);
            $files[Path::comparable($file)] = true;
            $written[] = $page->url();

            if (isset($pageKeys[$page->url()])) {
                $keys[$page->url()] = $pageKeys[$page->url()];
            }
        }

        if ($cache !== null) {
            $cache->keepDivs();
            $cache->keep($keys);
            $cache->save();
            $this->logger?->debug(sprintf(
                'cache: saved %d page(s) to "%s"',
                count($keys),
                $this->config->cacheDirectory() . DIRECTORY_SEPARATOR . BuildCache::FILE,
            ));
        }

        if ($sitemapBase !== null) {
            $files = $this->writeSitemap($sitemapBase, $tree, $failures, $files);
        }

        $this->copyAssets($tree, $files, $hooks);

        // "after_build" (section 36.6) runs once, after the assets and only when no page failed:
        // reused pages count as built, so a rebuild of "serve" calls it too. A failure is a
        // build error and nothing is rolled back — pages, cache and assets stay where they are.
        if ($failures === []) {
            $hooks->afterBuild($this->config);
        }

        return new BuildReport(
            pageCount: count($tree->pages),
            written: $written,
            failures: $failures,
            seconds: (hrtime(true) - $startedAt) / 1_000_000_000,
            forkCount: $this->forkJoin->repository()->count(),
            sources: $sources,
            skipped: $skipped,
            notices: $tree->warnings,
            reused: $cache === null ? null : count($reused),
        );
    }

    /**
     * Route of a page: the route that matched its directory, or the collection route of
     * the value (section 26.5). A collection route never matches a directory, so the two
     * lookups cannot disagree. A language version is matched by the route path without its
     * prefix, so "/de/blog" answers the route of "/blog" (section 27.5).
     */
    private static function routeOf(Schema $schema, Page $page): ?Route
    {
        return $page->collection === null
            ? $schema->routeFor($page->routePath())
            : $schema->collectionRoute($page->collection);
    }

    /**
     * Writes a page: the directory must stay inside the output directory, so a mistake
     * in the generator itself cannot overwrite a source (docs/spec.md, section 11.5).
     */
    private function write(string $file, string $html): void
    {
        $directory = dirname($file);
        $this->prepareDirectory($directory);

        $root = realpath($this->config->outputDir);
        $real = realpath($directory);

        if ($root === false || $real === false || !Path::isInside($root, $real)) {
            throw new ForkGenException(sprintf(
                'Refusing to write "%s": it is outside the output directory "%s".',
                $file,
                $this->config->outputDir,
            ));
        }

        if (file_put_contents($file, $html, LOCK_EX) === false) {
            throw new ForkGenException(sprintf('Cannot write "%s".', $file));
        }

        $this->logger?->debug(sprintf('write %s (%d bytes)', $this->displayOutputFile($file), strlen($html)));
    }

    /**
     * Writes "sitemap.xml" into the output root (docs/spec.md, section 24.3).
     *
     * Listed: every page of the model without "page_file". A file page is an artifact
     * ("404.html", "feed.xml"), not a page a visitor navigates to, and a page that failed
     * this build has no HTML to point at. The order is the page order of the model, so the
     * file is reproducible.
     *
     * @param string                    $base     origin of canonical URLs ("base_url" without a trailing slash)
     * @param array<string, \Throwable> $failures page path => render error
     * @param array<string, true>       $files    normalized paths written by pages
     *
     * @return array<string, true> the files map with the sitemap added
     */
    private function writeSitemap(string $base, SiteTree $tree, array $failures, array $files): array
    {
        $urls = [];

        foreach ($tree->pages as $page) {
            if ($page->pageFile !== null || isset($failures[$page->url()])) {
                continue;
            }

            $urls[] = CanonicalUrl::of($base, $this->config->basePath, $page->url());
        }

        $file = $this->config->outputDir . DIRECTORY_SEPARATOR . Sitemap::FILE;
        $comparable = Path::comparable($file);

        if (isset($files[$comparable])) {
            throw new ForkGenException(sprintf(
                'Output collision: "%s" is already written by a page.',
                Sitemap::FILE,
            ));
        }

        $this->write($file, Sitemap::render($urls));
        $files[$comparable] = true;

        return $files;
    }

    /**
     * Output file as diagnostics show it: relative to the output directory with "/" as the
     * separator ("blog/hello/index.html", "404.html").
     */
    private function displayOutputFile(string $file): string
    {
        $relative = substr($file, strlen(rtrim($this->config->outputDir, '/\\')) + 1);

        return str_replace('\\', '/', $relative);
    }

    /**
     * Copies content assets first and the assets directory second (section 10.2). Both
     * keep their relative path, so "cover.jpg" next to a page ends up next to its HTML; a
     * language version copies the assets of its directory under the language prefix
     * (section 27.8).
     *
     * Every file goes through the "asset" hook of section 38: without the hook that is the
     * plain copy, with it the hook decides what the asset becomes.
     *
     * @param array<string, true> $files normalized paths written by pages
     */
    private function copyAssets(SiteTree $tree, array $files, Hooks $hooks): void
    {
        foreach ($tree->assets() as $relative => $sources) {
            $lang = $tree->directory((string) $relative)?->lang;

            foreach ($sources as $source) {
                $name = basename($source);
                $path = $relative === '' ? $name : $relative . '/' . $name;

                $this->copyAsset(new Asset(
                    $source,
                    $this->config->outputDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path),
                    $path,
                    Asset::CONTENT,
                    $lang,
                ), $files, $hooks);
            }
        }

        if ($this->config->assetsDir === null) {
            return;
        }

        $name = (string) $this->config->assetsUrlName();

        $this->copyDirectory(
            $this->config->assetsDir,
            $this->config->outputDir . DIRECTORY_SEPARATOR . $name,
            $name,
            $files,
            $hooks,
        );
    }

    /**
     * @param array<string, true> $files normalized paths written by pages
     */
    private function copyDirectory(
        string $source,
        string $destination,
        string $display,
        array $files,
        Hooks $hooks,
    ): void {
        $entries = scandir($source);

        if ($entries === false) {
            throw new ForkGenException(sprintf('Cannot read directory "%s".', $source));
        }

        sort($entries, SORT_STRING);

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $from = $source . DIRECTORY_SEPARATOR . $entry;
            $to = $destination . DIRECTORY_SEPARATOR . $entry;
            $name = $display . '/' . $entry;

            if (is_dir($from)) {
                $this->copyDirectory($from, $to, $name, $files, $hooks);

                continue;
            }

            $this->copyAsset(new Asset($from, $to, $name, Asset::ASSETS), $files, $hooks);
        }
    }

    /**
     * One asset (section 38): the collision with the pages is checked and the directory of
     * "to" is created here, so a broken hook cannot be mistaken for a collision; what ends up
     * in the output is the hook's business — the file itself, other bytes or nothing.
     *
     * @param array<string, true> $files normalized paths written by pages
     */
    private function copyAsset(Asset $asset, array $files, Hooks $hooks): void
    {
        if (isset($files[Path::comparable($asset->to)]) || is_dir($asset->to)) {
            throw new ForkGenException(sprintf(
                'Output collision: "%s" is already written by a page.',
                $asset->file,
            ));
        }

        $this->prepareDirectory(dirname($asset->to));

        $hooks->asset($asset);

        $this->logger?->debug(sprintf('copy %s', $asset->file));
    }

    /**
     * Removes the output directory before the build (section 10.4). The cache of the
     * incremental build goes with it (section 19.3), also when the output directory is
     * already gone.
     */
    private function clean(): void
    {
        $target = $this->config->outputDir;

        $this->logger?->debug(sprintf('clean %s', $target));

        if (is_dir($target)) {
            $this->cleanOutput($target);
        }

        BuildCache::clear($this->config->cacheDirectory());
    }

    /**
     * Removes the output directory after the safety checks of section 10.4, so a
     * dangerous `output_dir` never costs the cache.
     */
    private function cleanOutput(string $target): void
    {
        $real = realpath($target) ?: $target;
        $workingDirectory = realpath((string) getcwd()) ?: (string) getcwd();

        if ($real === $workingDirectory || dirname($real) === $real) {
            throw new ForkGenException(sprintf('Refusing to clean "%s": it is the working directory or a filesystem root.', $target));
        }

        $sources = [$this->config->contentDir, $this->config->templatesDir];

        if ($this->config->assetsDir !== null) {
            $sources[] = $this->config->assetsDir;
        }

        if ($this->config->dataDir !== null) {
            $sources[] = $this->config->dataDir;
        }

        foreach ($sources as $source) {
            $sourceReal = realpath($source) ?: $source;

            if (Path::isInside($real, $sourceReal)) {
                throw new ForkGenException(sprintf(
                    'Refusing to clean "%s": it contains the site sources "%s".',
                    $target,
                    $source,
                ));
            }

            if (Path::isInside($sourceReal, $real)) {
                throw new ForkGenException(sprintf(
                    'Refusing to clean "%s": it is inside the site sources "%s".',
                    $target,
                    $source,
                ));
            }
        }

        $this->removeDirectory($real);
    }

    private function removeDirectory(string $directory): void
    {
        /** @var SplFileInfo $entry */
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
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

    /**
     * Content directory as diagnostics show it: "content/blog/hello" (section 12.2).
     */
    private function displayDirectory(string $relative): string
    {
        $base = basename($this->config->contentDir);

        return $relative === '' ? $base : $base . '/' . $relative;
    }
}
