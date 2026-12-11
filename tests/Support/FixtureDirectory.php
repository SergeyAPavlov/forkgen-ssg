<?php

declare(strict_types=1);

namespace ForkGen\Tests\Support;

use RuntimeException;

/**
 * Copies a fixture site from "tests/Fixtures/<name>" into the temporary directory.
 *
 * Fixtures may be layered: copying "failing" over an already copied "demo" site adds
 * the deliberately broken cases without duplicating the whole demo tree.
 */
trait FixtureDirectory
{
    use TempDirectory;

    /**
     * Copies the fixture into $target (creating it when needed) and returns the path.
     */
    protected function copyFixture(string $name, string $target): string
    {
        $source = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR . $name;

        if (!is_dir($source)) {
            throw new RuntimeException(sprintf('Fixture "%s" was not found in "%s".', $name, $source));
        }

        self::copyTree($source, $target);

        return $target;
    }

    protected function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private static function copyTree(string $source, string $destination): void
    {
        if (!is_dir($destination) && !mkdir($destination, 0777, true) && !is_dir($destination)) {
            throw new RuntimeException(sprintf('Cannot create directory "%s".', $destination));
        }

        $entries = scandir($source);

        if ($entries === false) {
            throw new RuntimeException(sprintf('Cannot read directory "%s".', $source));
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $from = $source . DIRECTORY_SEPARATOR . $entry;
            $to = $destination . DIRECTORY_SEPARATOR . $entry;

            if (is_dir($from)) {
                self::copyTree($from, $to);

                continue;
            }

            if (!copy($from, $to)) {
                throw new RuntimeException(sprintf('Cannot copy "%s" to "%s".', $from, $to));
            }
        }
    }
}
