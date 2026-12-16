<?php

declare(strict_types=1);

namespace ForkGen\Tests\Hook;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\SiteGenerator;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * The "page_rendered" hook of docs/spec.md, section 36.5: the hook gets the HTML the fork
 * returned, writes back what the generator writes to the file, sees the URL, the file and
 * the language of the page, and its failure is a failure of that page only.
 */
final class PageRenderedHookTest extends TestCase
{
    use TempDirectory;

    /** Default hook: appends "<!-- url | file | lang -->" before </body>. */
    private const MARKER_HOOK = <<<'PHP'
        <?php

        declare(strict_types=1);

        use ForkGen\Hook\PageResult;
        use ForkGen\Log\Logger;

        return static function (PageResult $page, Logger $logger): void {
            $page->html = str_replace('</body>', '<!-- ' . $page->url . ' | ' . $page->file . ' | ' . ($page->lang ?? '-') . ' --></body>', $page->html);
        };
        PHP;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testPageRenderedChangesTheHtmlBeforeItIsWritten(): void
    {
        $this->writeSite();

        $report = $this->generator()->build();

        self::assertFalse($report->hasFailures());
        self::assertSame(['/', '/about/'], $report->written);
        self::assertStringContainsString('<!-- / | index.html | - --></body>', $this->read('build/index.html'));
        self::assertStringContainsString(
            '<!-- /about/ | about/index.html | - --></body>',
            $this->read('build/about/index.html'),
        );
    }

    /**
     * The hook sees the language version of a page: "lang" is the code of the version and
     * "file" carries the prefix; the default language gives null (section 27.4).
     */
    public function testPageRenderedSeesTheLanguageOfAVersion(): void
    {
        $this->writeSite(
            ["'languages' => ['ru', 'en'],"],
            ['content/title.en.md' => "# Home EN\n"],
        );

        $this->generator()->build();

        self::assertStringContainsString('<!-- / | index.html | - --></body>', $this->read('build/index.html'));
        self::assertStringContainsString('<!-- /en/ | en/index.html | en --></body>', $this->read('build/en/index.html'));
    }

    public function testPageRenderedFailureFailsOnlyThatPage(): void
    {
        $this->writeSite([], ['content/broken/title.md' => "# Broken\n", 'content/broken/body.md' => "Broken\n"]);
        $this->write('site/hooks/page-rendered.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use ForkGen\Hook\PageResult;
            use ForkGen\Log\Logger;

            return static function (PageResult $page, Logger $logger): void {
                if ($page->url === '/broken/') {
                    throw new RuntimeException('boom');
                }
            };
            PHP);

        $report = $this->generator()->build();

        self::assertTrue($report->hasFailures());
        self::assertSame(['/', '/about/'], $report->written);
        self::assertArrayHasKey('/broken/', $report->failures);
        self::assertInstanceOf(ForkGenException::class, $report->failures['/broken/']);
        self::assertSame(
            'Hook "page_rendered" failed for "/broken/": boom',
            $report->failures['/broken/']->getMessage(),
        );
        self::assertFileExists($this->path('build/index.html'));
        self::assertFileExists($this->path('build/about/index.html'));
        self::assertFileDoesNotExist($this->path('build/broken/index.html'));
    }

    /**
     * A page taken from the cache is not rendered again, so the hook is not called for it;
     * editing a page calls the hook for that page only (section 19.3).
     */
    public function testPageRenderedIsNotCalledForReusedPages(): void
    {
        $log = <<<'PHP'
            <?php

            declare(strict_types=1);

            use ForkGen\Hook\PageResult;
            use ForkGen\Log\Logger;

            return static function (PageResult $page, Logger $logger): void {
                file_put_contents(__DIR__ . '/runs.log', $page->url . "\n", FILE_APPEND);
            };
            PHP;
        $this->writeSite([], [], true, $log);

        $first = $this->generator()->build();

        self::assertSame(['/', '/about/'], $first->written);
        self::assertSame(['/', '/about/'], $this->runs());

        $second = $this->generator()->build();

        self::assertSame([], $second->written);
        self::assertSame(2, $second->reused);
        self::assertSame(['/', '/about/'], $this->runs());

        $this->write('site/content/about/title.md', "# About again\n");

        $third = $this->generator()->build();

        self::assertSame(['/about/'], $third->written);
        self::assertSame(['/', '/about/', '/about/'], $this->runs());
    }

    /**
     * The hash of the hook file is material of every page (section 36.7): editing the hook
     * rebuilds the site with the new HTML, no "--clean" needed.
     */
    public function testEditingThePageRenderedHookRebuildsEveryPage(): void
    {
        $this->writeSite([], [], true);
        $this->generator()->build();

        self::assertSame([], $this->generator()->build()->written);

        $this->write('site/hooks/page-rendered.php', str_replace('<!-- ', '<!-- v2 ', self::MARKER_HOOK));

        $report = $this->generator()->build();

        self::assertFalse($report->hasFailures());
        self::assertSame(['/', '/about/'], $report->written);
        self::assertStringContainsString('<!-- v2 / | index.html | - --></body>', $this->read('build/index.html'));
    }

    /**
     * Site of the page_rendered tests: two pages (/, /about/), a template with a title and a
     * body, the "page_rendered" hook of $hook.
     *
     * @param list<string>          $config extra config lines
     * @param array<string, string> $files  files relative to the site directory
     */
    private function writeSite(
        array $config = [],
        array $files = [],
        bool $incremental = false,
        string $hook = self::MARKER_HOOK,
    ): void {
        $this->write('site/templates/page.html', "<html><body><h1>{{ title|text }}</h1>{{ body }}</body></html>\n");
        $this->write('site/routes.yaml', <<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);
        $this->writePage('', 'Home');
        $this->writePage('about', 'About');
        $this->write('site/hooks/page-rendered.php', $hook);

        foreach ($files as $relative => $contents) {
            $this->write('site/' . $relative, $contents);
        }

        $lines = [
            "'content_dir' => __DIR__ . '/content',",
            "'templates_dir' => __DIR__ . '/templates',",
            "'output_dir' => __DIR__ . '/../build',",
            "'incremental' => " . ($incremental ? 'true' : 'false') . ',',
            "'hooks' => ['page_rendered' => __DIR__ . '/hooks/page-rendered.php'],",
        ];

        foreach ($config as $line) {
            $lines[] = $line;
        }

        $this->write('site/config.php', "<?php\n\nreturn [\n    " . implode("\n    ", $lines) . "\n];\n");
    }

    private function writePage(string $directory, string $title): void
    {
        $prefix = $directory === '' ? '' : $directory . '/';

        $this->write('site/content/' . $prefix . 'title.md', '# ' . $title . "\n");
        $this->write('site/content/' . $prefix . 'body.md', "Body of {$title}\n");
    }

    private function generator(): SiteGenerator
    {
        return new SiteGenerator(SiteConfig::fromFile($this->path('site/config.php')));
    }

    /**
     * URLs the page_rendered hook was called for, in call order.
     *
     * @return list<string>
     */
    private function runs(): array
    {
        $file = $this->path('site/hooks/runs.log');

        if (!is_file($file)) {
            return [];
        }

        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return $lines === false ? [] : array_values($lines);
    }

    private function read(string $relative): string
    {
        return (string) file_get_contents($this->path($relative));
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
