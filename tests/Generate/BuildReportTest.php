<?php

declare(strict_types=1);

namespace ForkGen\Tests\Generate;

use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\BuildReport;
use ForkGen\Log\LogLevel;
use ForkGen\Render\BlockRenderException;
use PHPUnit\Framework\TestCase;

/**
 * Report format of docs/spec.md, sections 12.2 and 31.2: the summary line, the "written:",
 * "skipped:" and "notices:" blocks, the source of a failed page, and the levels that put
 * each part behind its threshold.
 */
final class BuildReportTest extends TestCase
{
    public function testMessagesCarryTheLevelsOfTheParts(): void
    {
        $report = new BuildReport(
            pageCount: 2,
            written: ['/'],
            failures: ['/blog/' => new ForkGenException('boom')],
            seconds: 0.001,
            forkCount: 2,
            sources: ['/' => 'content'],
            skipped: ['/drafts/' => BuildReport::SKIP_NO_ROUTE],
            notices: ['route "/shop/**" matched nothing'],
        );

        self::assertSame(
            [
                ['level' => LogLevel::Short, 'message' => 'Built 1 of 2 page(s) in 0.001 s (forks: 2).'],
                ['level' => LogLevel::Error, 'message' => 'failed /blog/: boom'],
                ['level' => LogLevel::Report, 'message' => 'written:' . PHP_EOL . '  / (content)'],
                ['level' => LogLevel::Info, 'message' => 'skipped:' . PHP_EOL . '  /drafts/ (no route)'],
                ['level' => LogLevel::Notice, 'message' => 'notices:' . PHP_EOL . '  route "/shop/**" matched nothing'],
            ],
            $report->messages(),
        );
    }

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
            notices: ['route "/shop/**" matched nothing'],
        );

        self::assertTrue($report->hasFailures());
        self::assertSame(implode(PHP_EOL, [
            'Built 1 of 3 page(s) in 0.005 s (forks: 3).',
            'failed /blog/hello/ block #2 "body" (content/blog/hello/body.md): '
                . 'Undefined field "body" in "content/blog/hello" (known: title).',
            'failed /blog/bye/ block #1 "posts" wrapper (templates/post-list.html): '
                . 'Template "post-list" was not found.',
            'failed /blog/ block #3 "posts" item "/blog/bye" (content/blog/bye/body.md): boom',
            'written:',
            '  /',
            'skipped:',
            '  /drafts/ (no route)',
            'notices:',
            '  route "/shop/**" matched nothing',
        ]), $report->summary(LogLevel::Debug));
    }

    public function testTheDefaultThresholdShowsTheSummaryTheFailuresAndTheWrittenPages(): void
    {
        $report = new BuildReport(
            pageCount: 2,
            written: ['/'],
            failures: ['/blog/' => new ForkGenException('boom')],
            seconds: 0.001,
            forkCount: 2,
            sources: ['/' => 'content'],
            skipped: ['/drafts/' => BuildReport::SKIP_NO_ROUTE],
            notices: ['route "/shop/**" matched nothing'],
        );

        self::assertSame(implode(PHP_EOL, [
            'Built 1 of 2 page(s) in 0.001 s (forks: 2).',
            'failed /blog/: boom',
            'written:',
            '  / (content)',
            'notices:',
            '  route "/shop/**" matched nothing',
        ]), $report->summary());
    }

    public function testAShortThresholdDropsTheBlocksButKeepsTheSummaryAndTheErrors(): void
    {
        $report = new BuildReport(
            pageCount: 2,
            written: ['/'],
            failures: ['/blog/' => new ForkGenException('boom')],
            seconds: 0.001,
            forkCount: 2,
        );

        self::assertSame(
            'Built 1 of 2 page(s) in 0.001 s (forks: 2).' . PHP_EOL . 'failed /blog/: boom',
            $report->summary(LogLevel::Short),
        );
    }

    public function testAShortThresholdOfACleanBuildIsOneLine(): void
    {
        $report = new BuildReport(2, ['/', '/about/'], [], 0.002, 2);

        self::assertSame('Built 2 of 2 page(s) in 0.002 s (forks: 2).', $report->summary(LogLevel::Short));
    }

    public function testTheInfoThresholdAddsTheSkippedBlockAndTheNoticeThresholdKeepsTheBlocksWhole(): void
    {
        $report = new BuildReport(
            pageCount: 3,
            written: ['/'],
            failures: ['/blog/' => new ForkGenException('boom')],
            seconds: 0.001,
            forkCount: 3,
            skipped: ['/' => BuildReport::SKIP_UNCHANGED, '/about/' => BuildReport::SKIP_USES_NOW],
            notices: ['route "/shop/**" matched nothing', 'language "en" has no pages'],
        );

        self::assertSame(implode(PHP_EOL, [
            'Built 1 of 3 page(s) in 0.001 s (forks: 3).',
            'failed /blog/: boom',
            'written:',
            '  /',
            'skipped:',
            '  / (unchanged)',
            '  /about/ (uses now)',
            'notices:',
            '  route "/shop/**" matched nothing',
            '  language "en" has no pages',
        ]), $report->summary(LogLevel::Info));

        self::assertSame(implode(PHP_EOL, [
            'failed /blog/: boom',
            'notices:',
            '  route "/shop/**" matched nothing',
            '  language "en" has no pages',
        ]), $report->summary(LogLevel::Notice));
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
            'Built 0 of 1 page(s) in 0.001 s (forks: 1).' . PHP_EOL . 'failed /blog/: boom',
            $report->summary(LogLevel::Debug),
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

        self::assertStringContainsString('failed /blog/ (content/blog): boom', $report->summary());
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
                . 'failed / block #1 "hero" include "page → partials/site-head → partials/nav"'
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
            sources: ['/blog/hello/' => 'content/blog/hello'],
            skipped: [
                '/' => BuildReport::SKIP_UNCHANGED,
                '/about/' => BuildReport::SKIP_USES_NOW,
                '/notes/' => BuildReport::SKIP_NO_ROUTE,
            ],
            reused: 1,
        );

        self::assertSame(implode(PHP_EOL, [
            'Built 1 of 3 page(s) in 0.010 s (forks: 1, reused: 1).',
            'written:',
            '  /blog/hello/ (content/blog/hello)',
            'skipped:',
            '  / (unchanged)',
            '  /about/ (uses now)',
            '  /notes/ (no route)',
        ]), $report->summary(LogLevel::Info));

        // The default threshold of section 31.2 hides the skipped pages: a rebuild that wrote
        // nothing but the summary line ends with it, and the "reused: N" of the summary
        // reports the cache hit.
        self::assertSame(
            'Built 1 of 3 page(s) in 0.010 s (forks: 1, reused: 1).' . PHP_EOL
                . 'written:' . PHP_EOL . '  /blog/hello/ (content/blog/hello)',
            $report->summary(),
        );
    }

    public function testSummaryWithoutIncrementalHasNoReusedCount(): void
    {
        $report = new BuildReport(1, ['/'], [], 0.001, 1);

        self::assertNull($report->reused);
        self::assertSame(
            'Built 1 of 1 page(s) in 0.001 s (forks: 1).' . PHP_EOL . 'written:' . PHP_EOL . '  /',
            $report->summary(),
        );
    }

    public function testSummaryWithoutFailuresHasNoErrorRecords(): void
    {
        $report = new BuildReport(2, ['/', '/about/'], [], 0.002, 2);

        self::assertFalse($report->hasFailures());
        self::assertSame([
            ['level' => LogLevel::Short, 'message' => 'Built 2 of 2 page(s) in 0.002 s (forks: 2).'],
            ['level' => LogLevel::Report, 'message' => 'written:' . PHP_EOL . '  /' . PHP_EOL . '  /about/'],
        ], $report->messages());
    }

    public function testABuildWithoutWrittenPagesHasOnlyTheSummary(): void
    {
        $report = new BuildReport(1, [], [], 0.001, 0, reused: 1);

        self::assertSame(
            'Built 0 of 1 page(s) in 0.001 s (forks: 0, reused: 1).',
            $report->summary(LogLevel::Debug),
        );
    }
}
