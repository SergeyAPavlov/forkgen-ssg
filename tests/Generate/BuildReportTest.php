<?php

declare(strict_types=1);

namespace ForkGen\Tests\Generate;

use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\BuildReport;
use ForkGen\Render\BlockRenderException;
use PHPUnit\Framework\TestCase;

/**
 * Report format of docs/spec.md, section 12.2: the block place, the source, the source
 * line for errors without a block and the "skipped"/"warnings" sections.
 */
final class BuildReportTest extends TestCase
{
    public function testSummaryFormatsBlockItemWrapperAndSections(): void
    {
        $field = new BlockRenderException(
            blockNumber: 2,
            blockName: 'body',
            source: 'content/blog/hello/body.md',
            reason: 'Undefined field "body" in "content/blog/hello" (known: title).',
        );

        $wrapper = new BlockRenderException(
            blockNumber: 1,
            blockName: 'posts',
            role: BlockRenderException::ROLE_WRAPPER,
            source: 'templates/post-list.html',
            reason: 'Template "post-list" was not found.',
        );

        $item = new BlockRenderException(
            blockNumber: 3,
            blockName: 'posts',
            itemPath: '/blog/bye',
            source: 'content/blog/bye/body.md',
            reason: 'boom',
        );

        $report = new BuildReport(
            pageCount: 3,
            written: ['/'],
            failures: ['/blog/hello/' => $field, '/blog/bye/' => $wrapper, '/blog/' => $item],
            seconds: 0.005,
            forkCount: 3,
            sources: ['/blog/hello/' => 'content/blog/hello'],
            skipped: ['/drafts/' => BuildReport::SKIP_NO_ROUTE],
            warnings: ['route "/shop/**" matched nothing'],
        );

        self::assertTrue($report->hasFailures());
        self::assertSame(implode(PHP_EOL, [
            'Built 1 of 3 page(s) in 0.005 s (forks: 3).',
            '  failed /blog/hello/ block #2 "body" (content/blog/hello/body.md): '
                . 'Undefined field "body" in "content/blog/hello" (known: title).',
            '  failed /blog/bye/ block #1 "posts" wrapper (templates/post-list.html): '
                . 'Template "post-list" was not found.',
            '  failed /blog/ block #3 "posts" item "/blog/bye" (content/blog/bye/body.md): boom',
            'skipped:',
            '  /drafts/ (no route)',
            'warnings:',
            '  route "/shop/**" matched nothing',
        ]), $report->summary());
    }

    public function testSummaryOmitsEmptySectionsAndUnknownSource(): void
    {
        $report = new BuildReport(
            pageCount: 1,
            written: [],
            failures: ['/blog/' => new ForkGenException('boom')],
            seconds: 0.001,
            forkCount: 1,
        );

        self::assertSame(
            'Built 0 of 1 page(s) in 0.001 s (forks: 1).' . PHP_EOL . '  failed /blog/: boom',
            $report->summary(),
        );
    }

    public function testSummaryFallsBackToThePageSource(): void
    {
        $report = new BuildReport(
            pageCount: 1,
            written: [],
            failures: ['/blog/' => new ForkGenException('boom')],
            seconds: 0.001,
            forkCount: 1,
            sources: ['/blog/' => 'content/blog'],
        );

        self::assertStringContainsString('  failed /blog/ (content/blog): boom', $report->summary());
    }

    public function testSummaryPrintsTheIncludeChainOfAFailedInclude(): void
    {
        $error = new BlockRenderException(
            blockNumber: 1,
            blockName: 'hero',
            source: 'templates/partials/nav.html',
            includeChain: ['page', 'partials/site-head', 'partials/nav'],
            reason: 'Undefined placeholder "menu" in "templates/partials/nav.html".',
        );

        $report = new BuildReport(1, [], ['/' => $error], 0.001, 4);

        self::assertSame(
            'Built 0 of 1 page(s) in 0.001 s (forks: 4).' . PHP_EOL
                . '  failed / block #1 "hero" include "page → partials/site-head → partials/nav"'
                . ' (templates/partials/nav.html): Undefined placeholder "menu" in "templates/partials/nav.html".',
            $report->summary(),
        );
    }

    public function testSummaryPrintsReusedCountsAndSkipReasons(): void
    {
        $report = new BuildReport(
            pageCount: 3,
            written: ['/blog/hello/'],
            failures: [],
            seconds: 0.010,
            forkCount: 1,
            skipped: [
                '/' => BuildReport::SKIP_UNCHANGED,
                '/about/' => BuildReport::SKIP_USES_NOW,
                '/notes/' => BuildReport::SKIP_NO_ROUTE,
            ],
            reused: 1,
        );

        self::assertSame(implode(PHP_EOL, [
            'Built 1 of 3 page(s) in 0.010 s (forks: 1, reused: 1).',
            'skipped:',
            '  / (unchanged)',
            '  /about/ (uses now)',
            '  /notes/ (no route)',
        ]), $report->summary());
    }

    public function testSummaryWithoutIncrementalHasNoReusedCount(): void
    {
        $report = new BuildReport(1, ['/'], [], 0.001, 1);

        self::assertNull($report->reused);
        self::assertSame('Built 1 of 1 page(s) in 0.001 s (forks: 1).', $report->summary());
    }

    public function testSummaryWithoutFailuresHasOneLine(): void
    {
        $report = new BuildReport(2, ['/', '/about/'], [], 0.002, 2);

        self::assertFalse($report->hasFailures());
        self::assertSame('Built 2 of 2 page(s) in 0.002 s (forks: 2).', $report->summary());
    }
}
