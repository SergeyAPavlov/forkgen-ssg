<?php

declare(strict_types=1);

namespace ForkGen\Tests\Log;

use ForkGen\Log\LogLevel;
use ForkGen\Log\Logger;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Output of the logging model of docs/spec.md, sections 31.2 and 31.3: the threshold filters
 * the stream, the record is never cut in the middle, and every log file gets its lines with
 * their own "YYYY-MM-DD HH:MM:SS [level] " prefix (variant A of section 31.4).
 */
final class LoggerTest extends TestCase
{
    use TempDirectory;

    /** @var resource */
    private $stream;

    protected function setUp(): void
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);

        $this->stream = $stream;
    }

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testTheThresholdFiltersTheRecordsAndMarksTheErrors(): void
    {
        $logger = new Logger($this->stream, LogLevel::Report);

        $logger->debug('d');
        $logger->info('i');
        $logger->report('r');
        $logger->short('s');
        $logger->notice('n');
        $logger->warning('w');
        $logger->error('e');
        $logger->fail('f');

        self::assertSame(
            implode(PHP_EOL, [
                'r',
                's',
                'n',
                'forkgen: w',
                'forkgen: e',
                'forkgen: f',
            ]) . PHP_EOL,
            $this->contents(),
        );
    }

    public function testTheThresholdOfFailPrintsOnlyTheCrash(): void
    {
        $logger = new Logger($this->stream, LogLevel::Fail);

        $logger->error('e');
        $logger->fail('f');

        self::assertSame('forkgen: f' . PHP_EOL, $this->contents());
    }

    public function testARecordOfSeveralLinesIsNeverCutAndKeepsItsLines(): void
    {
        $logger = new Logger($this->stream, LogLevel::Info);

        $logger->info(implode(PHP_EOL, ['skipped:', '  /drafts/ (no route)']));
        $logger->error(implode(PHP_EOL, ['first', 'second']));

        self::assertSame(
            implode(PHP_EOL, ['skipped:', '  /drafts/ (no route)', 'forkgen: first', 'second']) . PHP_EOL,
            $this->contents(),
        );
    }

    public function testTheClockMarksEveryRecordThatIsNotAnError(): void
    {
        $logger = new Logger($this->stream, LogLevel::Debug, [], true);

        $logger->report('serving /tmp/build at http://127.0.0.1:8000/ (Ctrl+C to stop)');
        $logger->error('The PHP built-in server stopped.');

        $lines = $this->lines();

        self::assertCount(2, $lines);
        self::assertMatchesRegularExpression('#^\[\d{2}:\d{2}:\d{2}\] serving /tmp/build at #', $lines[0]);
        self::assertSame('forkgen: The PHP built-in server stopped.', $lines[1]);
    }

    public function testRecordsWritesTheRecordsOfAReportInOrder(): void
    {
        $logger = new Logger($this->stream, LogLevel::Debug);

        $logger->records([
            ['level' => LogLevel::Short, 'message' => 'Built 0 of 0 page(s).'],
            ['level' => LogLevel::Report, 'message' => 'written:' . PHP_EOL . '  /'],
            ['level' => LogLevel::Error, 'message' => 'failed /: boom'],
        ]);

        self::assertSame(
            implode(PHP_EOL, ['Built 0 of 0 page(s).', 'written:', '  /', 'forkgen: failed /: boom']) . PHP_EOL,
            $this->contents(),
        );
    }

    public function testALogFileGetsItsLevelsAndEveryLineCarriesThePrefix(): void
    {
        $file = $this->path('var/log/build.log');
        $logger = new Logger($this->stream, LogLevel::Report, [
            $file => [LogLevel::Debug, LogLevel::Error],
        ]);

        $logger->debug('page /: unchanged, reused');
        $logger->info('not in the file');
        $logger->error(implode(PHP_EOL, ['write failed', '  second line']));

        $lines = $this->fileLines($file);

        self::assertCount(3, $lines);
        self::assertMatchesRegularExpression(
            '#^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} \[debug\] page /: unchanged, reused$#',
            $lines[0],
        );
        self::assertMatchesRegularExpression(
            '#^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} \[error\] write failed$#',
            $lines[1],
        );
        self::assertMatchesRegularExpression(
            '#^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} \[error\]   second line$#',
            $lines[2],
        );
        self::assertStringNotContainsString('not in the file', implode(PHP_EOL, $lines));
    }

    public function testALogFileIsAppendedBetweenTheRuns(): void
    {
        $file = $this->path('var/log/build.log');

        (new Logger($this->stream, LogLevel::Report, [$file => [LogLevel::Short]]))->short('first run');
        (new Logger($this->stream, LogLevel::Report, [$file => [LogLevel::Short]]))->short('second run');

        $lines = $this->fileLines($file);

        self::assertCount(2, $lines);
        self::assertStringEndsWith('[short] first run', $lines[0]);
        self::assertStringEndsWith('[short] second run', $lines[1]);
    }

    public function testAMissingDirectoryOfALogFileIsCreated(): void
    {
        $file = $this->path('logs/deep/build.log');

        (new Logger($this->stream, LogLevel::Report, [$file => [LogLevel::Short]]))->short('hello');

        self::assertFileExists($file);
        self::assertStringEndsWith('[short] hello', $this->fileLines($file)[0]);
    }

    public function testAnUnopenableLogFileIsAWarningAndTheStreamKeepsWorking(): void
    {
        // A directory in place of the file cannot be opened for appending.
        $directory = $this->path('var/log');
        mkdir($directory, 0777, true);

        $logger = new Logger($this->stream, LogLevel::Report, [$directory => [LogLevel::Short]]);

        self::assertSame(
            sprintf('forkgen: Cannot open log file "%s".', $directory) . PHP_EOL,
            $this->contents(),
        );

        $logger->short('Built 1 of 1 page(s).');

        self::assertStringContainsString('Built 1 of 1 page(s).', $this->contents());
    }

    public function testAFailedDirectoryIsReportedAsAWarning(): void
    {
        // A file in place of the directory of the log file: mkdir cannot create the path.
        $blocker = $this->write('var', 'not a directory');
        $file = $blocker . DIRECTORY_SEPARATOR . 'build.log';

        new Logger($this->stream, LogLevel::Report, [$file => [LogLevel::Short]]);

        self::assertStringContainsString(
            sprintf('forkgen: Cannot create the directory of log file "%s".', $file),
            $this->contents(),
        );
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private function contents(): string
    {
        rewind($this->stream);

        return (string) stream_get_contents($this->stream);
    }

    /**
     * @return list<string>
     */
    private function lines(): array
    {
        $contents = rtrim($this->contents(), PHP_EOL);

        return $contents === '' ? [] : explode(PHP_EOL, $contents);
    }

    /**
     * @return list<string>
     */
    private function fileLines(string $file): array
    {
        $lines = file($file, FILE_IGNORE_NEW_LINES);

        self::assertIsArray($lines, 'The log file must exist: ' . $file);

        return $lines;
    }
}
