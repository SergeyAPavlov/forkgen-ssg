<?php

declare(strict_types=1);

namespace ForkGen\Config;

use ForkGen\Exceptions\ForkGenException;

/**
 * Site configuration loaded from a PHP file that returns an array.
 *
 * Relative paths in the array are resolved against the directory of the config file,
 * so a site directory can be moved without changes.
 */
final class SiteConfig
{
    public function __construct(
        public readonly string $title,
        public readonly string $baseUrl,
        public readonly string $pagesDir,
        public readonly string $templatesDir,
        public readonly string $outputDir,
        public readonly string $layout = 'layout',
    ) {
    }

    public static function fromFile(string $file): self
    {
        if (!is_file($file)) {
            throw new ForkGenException(sprintf('Site config file "%s" was not found.', $file));
        }

        /** @var mixed $data */
        $data = require $file;

        if (!is_array($data)) {
            throw new ForkGenException(sprintf('Site config "%s" must return an array.', $file));
        }

        $baseDir = dirname((string) realpath($file));

        return new self(
            title: self::requiredString($data, 'title', $file),
            baseUrl: self::optionalString($data, 'base_url', ''),
            pagesDir: self::resolve($baseDir, self::requiredString($data, 'pages_dir', $file)),
            templatesDir: self::resolve($baseDir, self::requiredString($data, 'templates_dir', $file)),
            outputDir: self::resolve($baseDir, self::requiredString($data, 'output_dir', $file)),
            layout: self::optionalString($data, 'layout', 'layout'),
        );
    }

    /**
     * Absolute path of a page template: "page" becomes "<templates>/page.php".
     */
    public function templateFile(string $template): string
    {
        return $this->templatesDir . DIRECTORY_SEPARATOR . $template . '.php';
    }

    public function layoutFile(): string
    {
        return $this->templateFile($this->layout);
    }

    /**
     * @param array<mixed> $data
     */
    private static function requiredString(array $data, string $key, string $file): string
    {
        $value = $data[$key] ?? null;

        if (!is_string($value) || trim($value) === '') {
            throw new ForkGenException(sprintf(
                'Site config "%s" requires a non-empty string "%s".',
                $file,
                $key
            ));
        }

        return trim($value);
    }

    /**
     * @param array<mixed> $data
     */
    private static function optionalString(array $data, string $key, string $default): string
    {
        $value = $data[$key] ?? $default;

        return is_string($value) ? trim($value) : $default;
    }

    private static function resolve(string $baseDir, string $path): string
    {
        $isAbsolute = str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;

        return $isAbsolute
            ? $path
            : $baseDir . DIRECTORY_SEPARATOR . $path;
    }
}
