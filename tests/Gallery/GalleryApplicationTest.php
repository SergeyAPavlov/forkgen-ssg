<?php

declare(strict_types=1);

namespace ForkGen\Tests\Gallery;

use ForkGen\Console\Application;
use ForkGen\Gallery\GalleryApplication;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * CLI of the gallery loader (docs/spec.md, section 34): commands, options, output streams
 * and exit codes 0/1/2.
 */
final class GalleryApplicationTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testVersionMatchesTheGenerator(): void
    {
        [$code, $stdout, $stderr] = $this->runGallery(['forkgen-gallery', '--version']);

        self::assertSame(0, $code);
        self::assertSame('forkgen-gallery ' . Application::VERSION . PHP_EOL, $stdout);
        self::assertSame('', $stderr);
    }

    public function testHelpListsTheCommands(): void
    {
        [$code, $stdout] = $this->runGallery(['forkgen-gallery', 'help']);

        self::assertSame(0, $code);
        self::assertStringContainsString('import <plan.yaml>', $stdout);
        self::assertStringContainsString('check <plan.yaml>', $stdout);
        self::assertStringContainsString('exif <file>', $stdout);
    }

    public function testUnknownCommandIsACliError(): void
    {
        [$code, $stdout, $stderr] = $this->runGallery(['forkgen-gallery', 'nope']);

        self::assertSame(2, $code);
        self::assertStringContainsString('forkgen-gallery: unknown command "nope".', $stderr);
        self::assertStringContainsString('Usage:', $stdout);
    }

    public function testCliErrorsExitWithTwo(): void
    {
        $missing = $this->runGallery(['forkgen-gallery', 'import']);

        self::assertSame(2, $missing[0]);
        self::assertStringContainsString('forkgen-gallery: Missing plan file.', $missing[2]);

        $unknown = $this->runGallery(['forkgen-gallery', 'import', 'plan.yaml', '--nope']);

        self::assertSame(2, $unknown[0]);
        self::assertStringContainsString('forkgen-gallery: Unknown option "--nope".', $unknown[2]);

        $driver = $this->runGallery(['forkgen-gallery', 'import', 'plan.yaml', '--driver=vips']);

        self::assertSame(2, $driver[0]);
        self::assertStringContainsString(
            'Invalid --driver value "vips", expected one of: auto, gd, imagick.',
            $driver[2],
        );

        $exif = $this->runGallery(['forkgen-gallery', 'exif']);

        self::assertSame(2, $exif[0]);
        self::assertStringContainsString('Command "exif" takes exactly one file.', $exif[2]);
    }

    public function testMissingPlanFileExitsWithOne(): void
    {
        [$code, $stdout, $stderr] = $this->runGallery(['forkgen-gallery', 'check', 'missing.yaml']);

        self::assertSame(1, $code);
        self::assertSame('', $stdout);
        self::assertSame('forkgen-gallery: Plan file "missing.yaml" does not exist.' . PHP_EOL, $stderr);
    }

    public function testMissingExifFileExitsWithOne(): void
    {
        [$code, $stdout, $stderr] = $this->runGallery(['forkgen-gallery', 'exif', 'missing.jpg']);

        self::assertSame(1, $code);
        self::assertSame('', $stdout);
        self::assertStringContainsString('File "missing.jpg" does not exist.', $stderr);
    }

    /**
     * Without an image extension the import fails after validating the plan, with the message
     * of the driver and exit code 1 — before anything is written.
     */
    public function testImportWithoutImageExtensionFailsWithOne(): void
    {
        if (extension_loaded('gd') || extension_loaded('imagick')) {
            self::markTestSkipped('An image extension is loaded.');
        }

        $this->write('import/photos/a.jpg', '10x10');
        $plan = $this->write('import/plan.yaml', "source: photos\ntarget: ../content/blog/hello\nlayout: frames\n");

        [$code, $stdout, $stderr] = $this->runGallery(['forkgen-gallery', 'import', $plan, '--driver=auto']);

        self::assertSame(1, $code);
        self::assertSame('', $stdout);
        self::assertStringContainsString(
            'No image driver is available: install the "imagick" or "gd" extension.',
            $stderr,
        );
        self::assertDirectoryDoesNotExist($this->path('content/blog/hello'));

        // A dry run of a valid plan still needs the driver: the source is validated by it.
        $dry = $this->runGallery(['forkgen-gallery', 'check', $plan]);

        self::assertSame(1, $dry[0]);
        self::assertStringContainsString('No image driver is available', $dry[2]);
    }

    /**
     * The real driver end to end: a 2x3 PNG imported with GD, the dry run prints the file and
     * writes nothing.
     */
    public function testDryRunWithTheGdDriverPrintsTheFiles(): void
    {
        if (!extension_loaded('gd') || !function_exists('exif_read_data')) {
            self::markTestSkipped('The "gd" and "exif" extensions are required for the real driver.');
        }

        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAIAAAADCAAAAACcgYFdAAAAC0lEQVR4nGNggAIAAAkAAftSuKkAAAAASUVORK5CYII=',
            true,
        );
        $source = $this->path('import/photos');
        mkdir($source, 0777, true);
        file_put_contents($source . DIRECTORY_SEPARATOR . 'a.png', (string) $png);
        $plan = $this->write(
            'import/plan.yaml',
            "source: photos\ntarget: ../content/blog/hello\nlayout: frames\nimage: { format: keep }\n",
        );

        [$code, $stdout, $stderr] = $this->runGallery(['forkgen-gallery', 'check', $plan, '--driver=gd']);

        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('Dry run: 1 frame(s), 1 file(s) would be written', $stdout);
        self::assertStringContainsString('frame-01/cover.png', $stdout);
        self::assertDirectoryDoesNotExist($this->path('content/blog/hello'));
    }

    /**
     * @param list<string> $argv
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function runGallery(array $argv): array
    {
        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');

        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $code = (new GalleryApplication())->run($argv, $stdout, $stderr);

        rewind($stdout);
        rewind($stderr);

        return [$code, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
