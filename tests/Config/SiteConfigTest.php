<?php

declare(strict_types=1);

namespace ForkGen\Tests\Config;

use ForkGen\Config\SiteConfig;
use ForkGen\Config\UrlStyle;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

final class SiteConfigTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testResolvesRelativePathsAgainstConfigDirectory(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
            ];
            PHP);

        $config = SiteConfig::fromFile($file);
        $base = dirname((string) realpath($file));

        self::assertSame($base . DIRECTORY_SEPARATOR . 'content', $config->contentDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'templates', $config->templatesDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'build', $config->outputDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'routes.yaml', $config->routesFile);
        self::assertNull($config->assetsDir);
        self::assertSame([], $config->env);
        self::assertSame(
            $base . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'post-item.html',
            $config->templateFile('post-item'),
        );
        self::assertSame(
            $base . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'partials'
                . DIRECTORY_SEPARATOR . 'list.html',
            $config->templateFile('partials/list'),
        );
    }

    public function testKeepsAbsolutePathsAndReadsOptionalKeys(): void
    {
        $content = $this->directory('absolute/content');
        $templates = $this->directory('absolute/templates');
        $assets = $this->directory('absolute/assets');
        $routes = $this->write('absolute/routes.yaml', "routes: []\n");

        $file = $this->write('config.php', sprintf(
            <<<'PHP'
                <?php

                return [
                    'content_dir' => %s,
                    'templates_dir' => %s,
                    'output_dir' => %s,
                    'routes_file' => %s,
                    'assets_dir' => %s,
                    'env' => ['APP_ENV', 'CI'],
                ];
                PHP,
            var_export($content, true),
            var_export($templates, true),
            var_export($this->path('absolute/build'), true),
            var_export($routes, true),
            var_export($assets, true),
        ));

        $config = SiteConfig::fromFile($file);

        self::assertSame($content, $config->contentDir);
        self::assertSame($templates, $config->templatesDir);
        self::assertSame($this->path('absolute/build'), $config->outputDir);
        self::assertSame($routes, $config->routesFile);
        self::assertSame($assets, $config->assetsDir);
        self::assertSame(['APP_ENV', 'CI'], $config->env);
    }

    public function testMissingFileThrows(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('was not found');

        SiteConfig::fromFile($this->path('missing.php'));
    }

    public function testConfigMustBeAMap(): void
    {
        $file = $this->write('config.php', "<?php\n\nreturn 'not-an-array';\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('must be a map of settings');

        SiteConfig::fromFile($file);
    }

    public function testListConfigIsNotAMap(): void
    {
        $file = $this->write('config.php', "<?php\n\nreturn ['content', 'templates'];\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('must be a map of settings');

        SiteConfig::fromFile($file);
    }

    public function testMissingRequiredKeyThrows(): void
    {
        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('"output_dir"');

        SiteConfig::fromFile($file);
    }

    public function testUnknownKeyThrows(): void
    {
        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'title' => 'Demo',
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Unknown config key "title"');

        SiteConfig::fromFile($file);
    }

    public function testMissingContentDirectoryThrows(): void
    {
        $this->directory('templates');

        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('does not exist');

        SiteConfig::fromFile($file);
    }

    public function testMissingAssetsDirectoryThrows(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
                'assets_dir' => 'assets',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('does not exist');

        SiteConfig::fromFile($file);
    }

    public function testOutputInsideContentThrows(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'content/build');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('output_dir must not be inside content_dir');

        SiteConfig::fromFile($file);
    }

    public function testContentInsideOutputThrows(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', '.');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('content_dir must not be inside output_dir');

        SiteConfig::fromFile($file);
    }

    public function testNestedSourcesThrow(): void
    {
        $this->directory('content/templates');

        $file = $this->writeConfig('content', 'content/templates', 'build');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('content_dir and templates_dir must not be nested');

        SiteConfig::fromFile($file);
    }

    public function testEnvMustBeAListOfStrings(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
                'env' => 'APP_ENV',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('"env"');

        SiteConfig::fromFile($file);
    }

    public function testIncrementalDefaultsToOffAndCacheToVar(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build');
        $base = dirname((string) realpath($file));

        $config = SiteConfig::fromFile($file);

        self::assertFalse($config->incremental);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'var', $config->cacheDir);
        self::assertSame($config->cacheDir, $config->cacheDirectory());
    }

    public function testReadsIncrementalAndCacheDir(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
                'incremental' => true,
                'cache_dir' => 'cache',
            ];
            PHP);

        $config = SiteConfig::fromFile($file);

        self::assertTrue($config->incremental);
        self::assertSame(
            dirname((string) realpath($file)) . DIRECTORY_SEPARATOR . 'cache',
            $config->cacheDirectory(),
        );
    }

    public function testIncrementalMustBeABoolean(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
                'incremental' => 'yes',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('requires a boolean "incremental"');

        SiteConfig::fromFile($file);
    }

    /**
     * "sitemap" of docs/spec.md, section 24.3 is off by default and strictly a boolean:
     * a site that did not ask for a sitemap must not get one.
     */
    public function testSitemapDefaultsToOffAndIsRead(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build');

        self::assertFalse(SiteConfig::fromFile($file)->sitemap);

        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
                'sitemap' => true,
            ];
            PHP);

        self::assertTrue(SiteConfig::fromFile($file)->sitemap);
    }

    public function testSitemapMustBeABoolean(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
                'sitemap' => 'yes',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('requires a boolean "sitemap"');

        SiteConfig::fromFile($file);
    }

    public function testCacheInsideOutputThrows(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
                'cache_dir' => 'build/var',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('cache_dir must not be inside output_dir');

        SiteConfig::fromFile($this->path('config.php'));
    }

    public function testOutputInsideCacheThrows(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'var/build',
                'cache_dir' => 'var',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('output_dir must not be inside cache_dir');

        SiteConfig::fromFile($this->path('config.php'));
    }

    public function testCacheInsideContentThrows(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
                'cache_dir' => 'content/var',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('cache_dir must not be inside content_dir');

        SiteConfig::fromFile($this->path('config.php'));
    }

    public function testBasePathDefaultsToTheRootAndAbsoluteUrlStyle(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $config = SiteConfig::fromFile($this->writeConfig('content', 'templates', 'build'));

        self::assertSame('/', $config->basePath);
        self::assertSame(UrlStyle::Absolute, $config->urlStyle);
    }

    public function testNormalizesBasePath(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $cases = [
            'my-site' => '/my-site/',
            '/deep/my-site/' => '/deep/my-site/',
            '/' => '/',
            './x/' => '/x/',
            'v1.0~beta' => '/v1.0~beta/',
        ];

        foreach ($cases as $given => $expected) {
            $config = SiteConfig::fromFile($this->writeConfig('content', 'templates', 'build', [
                "'base_path' => " . var_export($given, true) . ',',
            ]));

            self::assertSame($expected, $config->basePath, $given);
        }
    }

    public function testBasePathMustBeANonEmptyString(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', ["'base_path' => 42,"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('requires a non-empty string "base_path"');

        SiteConfig::fromFile($file);
    }

    public function testBasePathRejectsUnsafeValues(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $cases = [
            '/a/../b/' => '".." is not allowed',
            '/a//b/' => '"//" is not allowed',
            'my-site\\sub' => 'use "/" as the separator',
            '/My-Site/' => 'only lowercase letters, digits, "-", "_", "." and "~" are allowed in "My-Site"',
        ];

        foreach ($cases as $given => $message) {
            $file = $this->writeConfig('content', 'templates', 'build', [
                "'base_path' => " . var_export($given, true) . ',',
            ]);

            try {
                SiteConfig::fromFile($file);
                self::fail(sprintf('Expected a config error for "%s".', $given));
            } catch (ForkGenException $error) {
                self::assertStringContainsString($message, $error->getMessage(), $given);
            }
        }
    }

    public function testUrlStyleIsRead(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $cases = [
            'absolute' => UrlStyle::Absolute,
            'relative' => UrlStyle::Relative,
            'file' => UrlStyle::File,
        ];

        foreach ($cases as $given => $expected) {
            $config = SiteConfig::fromFile($this->writeConfig('content', 'templates', 'build', [
                "'url_style' => '" . $given . "',",
            ]));

            self::assertSame($expected, $config->urlStyle, $given);
        }
    }

    public function testUnknownUrlStyleThrows(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', ["'url_style' => 'deep',"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Unknown "url_style" "deep" (known: absolute, relative, file).');

        SiteConfig::fromFile($file);
    }

    public function testUrlStyleMustBeAString(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', ["'url_style' => true,"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('requires a string "url_style"');

        SiteConfig::fromFile($file);
    }

    public function testBasePathRequiresAbsoluteUrlStyle(): void
    {
        $this->directory('content');
        $this->directory('templates');

        foreach (['relative', 'file'] as $style) {
            $file = $this->writeConfig('content', 'templates', 'build', [
                "'base_path' => '/my-site/',",
                "'url_style' => '" . $style . "',",
            ]);

            try {
                SiteConfig::fromFile($file);
                self::fail(sprintf('Expected a config error for "url_style: %s".', $style));
            } catch (ForkGenException $error) {
                self::assertStringContainsString(
                    '"base_path" requires "url_style: absolute"',
                    $error->getMessage(),
                    $style,
                );
            }
        }
    }

    public function testAssetsUrlNameIsTheDirectoryName(): void
    {
        $this->directory('content');
        $this->directory('templates');
        $this->directory('media');

        $without = SiteConfig::fromFile($this->writeConfig('content', 'templates', 'build'));

        self::assertNull($without->assetsUrlName());

        $with = SiteConfig::fromFile($this->writeConfig('content', 'templates', 'build', [
            "'assets_dir' => 'media',",
        ]));

        self::assertSame('media', $with->assetsUrlName());
    }

    public function testAssetsNameMustBeAUrlSegment(): void
    {
        $this->directory('content');
        $this->directory('templates');

        foreach (['Static', 'my assets', 'my:assets'] as $name) {
            // the directory itself is not created: the name is checked before that, and
            // the missing directory is reported on its own line
            $file = $this->writeConfig('content', 'templates', 'build', [
                "'assets_dir' => " . var_export($name, true) . ',',
            ]);

            try {
                SiteConfig::fromFile($file);
                self::fail(sprintf('Expected a config error for "assets_dir" "%s".', $name));
            } catch (ForkGenException $error) {
                self::assertStringContainsString(
                    sprintf('Invalid "assets_dir" name "%s"', $name),
                    $error->getMessage(),
                    $name,
                );
            }
        }
    }

    public function testLanguagesAreReadAndTheFirstOneIsTheDefault(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'languages' => ['ru', 'en', 'pt-br'],",
        ]);

        $config = SiteConfig::fromFile($file);

        self::assertSame(['ru', 'en', 'pt-br'], $config->languages);
        self::assertSame('ru', $config->defaultLanguage());
    }

    public function testLanguagesAreOptional(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $config = SiteConfig::fromFile($this->writeConfig('content', 'templates', 'build'));

        self::assertSame([], $config->languages);
        self::assertNull($config->defaultLanguage());
    }

    public function testLanguagesMustBeANonEmptyList(): void
    {
        $this->directory('content');
        $this->directory('templates');

        foreach (["'languages' => [],", "'languages' => 'en',", "'languages' => ['en' => 'en'],"] as $line) {
            $file = $this->writeConfig('content', 'templates', 'build', [$line]);

            try {
                SiteConfig::fromFile($file);
                self::fail(sprintf('Expected a config error for %s', $line));
            } catch (ForkGenException $error) {
                self::assertStringContainsString(
                    'requires a non-empty list of language codes "languages"',
                    $error->getMessage(),
                    $line,
                );
            }
        }
    }

    public function testInvalidLanguageCodesAreRejected(): void
    {
        $this->directory('content');
        $this->directory('templates');

        foreach (['EN', 'e', 'en_US', 'abcdefghi', 'en-'] as $code) {
            $file = $this->writeConfig('content', 'templates', 'build', [
                "'languages' => [" . var_export($code, true) . '],',
            ]);

            try {
                SiteConfig::fromFile($file);
                self::fail(sprintf('Expected a config error for the language code "%s".', $code));
            } catch (ForkGenException $error) {
                self::assertStringContainsString(
                    sprintf('Invalid language code "%s"', $code),
                    $error->getMessage(),
                    $code,
                );
            }
        }
    }

    public function testDuplicateLanguageIsRejected(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', ["'languages' => ['ru', 'en', 'ru'],"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Duplicate language "ru"');

        SiteConfig::fromFile($file);
    }

    public function testExtendsReplacesTheKeysOfTheParent(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.common.php', "<?php\n\nreturn " . var_export([
            'env' => ['APP_ENV'],
            'languages' => ['ru', 'en'],
            'incremental' => true,
        ], true) . ";\n");

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'extends' => 'config.common.php',",
            "'env' => ['BUILD_ID'],",
            "'languages' => ['ru'],",
        ]);

        $config = SiteConfig::fromFile($file);
        $base = dirname((string) realpath($file));

        self::assertSame(['BUILD_ID'], $config->env);
        self::assertSame(['ru'], $config->languages);
        self::assertTrue($config->incremental);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'content', $config->contentDir);
    }

    public function testExtendsChainIsResolvedThroughEveryFile(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.base.php', "<?php\n\nreturn " . var_export([
            'content_dir' => 'content',
            'templates_dir' => 'templates',
            'output_dir' => 'build',
            'sitemap' => true,
        ], true) . ";\n");

        $this->write('config.middle.php', "<?php\n\nreturn " . var_export([
            'extends' => 'config.base.php',
            'incremental' => true,
        ], true) . ";\n");

        $file = $this->write('config.php', "<?php\n\nreturn " . var_export([
            'extends' => 'config.middle.php',
            'env' => ['CI'],
        ], true) . ";\n");

        $config = SiteConfig::fromFile($file);
        $base = dirname((string) realpath($file));

        self::assertSame($base . DIRECTORY_SEPARATOR . 'content', $config->contentDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'templates', $config->templatesDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'build', $config->outputDir);
        self::assertTrue($config->sitemap);
        self::assertTrue($config->incremental);
        self::assertSame(['CI'], $config->env);
    }

    public function testCircularExtendsIsRejected(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.common.php', "<?php\n\nreturn ['extends' => 'config.php'];\n");

        $file = $this->writeConfig('content', 'templates', 'build', ["'extends' => 'config.common.php',"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Circular "extends" chain: config.php -> config.common.php -> config.php.');

        SiteConfig::fromFile($file);
    }

    public function testExtendsMustBeAFileName(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', ["'extends' => 'sub/config.common.php',"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Invalid "extends" "sub/config.common.php": use a file name in the config directory, not a path.',
        );

        SiteConfig::fromFile($file);
    }

    public function testExtendsMustBeAConfigFile(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', ["'extends' => 'config.common.txt',"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Invalid "extends" "config.common.txt": only ".php", ".yaml" and ".yml" files are allowed.',
        );

        SiteConfig::fromFile($file);
    }

    public function testExtendsMustBeANonEmptyString(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', ["'extends' => 42,"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('requires a non-empty string "extends"');

        SiteConfig::fromFile($file);
    }

    public function testMissingParentOfTheChainThrows(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', ["'extends' => 'config.common.php',"]);
        $missing = dirname((string) realpath($file)) . DIRECTORY_SEPARATOR . 'config.common.php';

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Site config file "%s" was not found.', $missing));

        SiteConfig::fromFile($file);
    }

    public function testUnknownKeyOfTheParentNamesTheParent(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.common.php', "<?php\n\nreturn ['pages_dir' => 'pages'];\n");

        $file = $this->writeConfig('content', 'templates', 'build', ["'extends' => 'config.common.php',"]);
        $parent = dirname((string) realpath($file)) . DIRECTORY_SEPARATOR . 'config.common.php';

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Unknown config key "pages_dir" in "%s".', $parent));

        SiteConfig::fromFile($file);
    }

    public function testDefaultsOfTheChainComeFromTheEntryFile(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.common.php', "<?php\n\nreturn ['env' => ['CI']];\n");

        $file = $this->writeConfig('content', 'templates', 'build', ["'extends' => 'config.common.php',"]);

        $config = SiteConfig::fromFile($file);
        $base = dirname((string) realpath($file));

        self::assertSame($base . DIRECTORY_SEPARATOR . 'routes.yaml', $config->routesFile);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'var', $config->cacheDirectory());
    }

    public function testYamlConfigIsLoaded(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->write('config.yaml', implode("\n", [
            'content_dir: content',
            'templates_dir: templates',
            'output_dir: build',
            'env: ["APP_ENV"]',
            'languages: ["ru", "en"]',
            'incremental: true',
        ]) . "\n");

        $config = SiteConfig::fromFile($file);
        $base = dirname((string) realpath($file));

        self::assertSame($base . DIRECTORY_SEPARATOR . 'content', $config->contentDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'templates', $config->templatesDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'build', $config->outputDir);
        self::assertSame(['APP_ENV'], $config->env);
        self::assertSame(['ru', 'en'], $config->languages);
        self::assertTrue($config->incremental);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'routes.yaml', $config->routesFile);
    }

    public function testYamlConfigMustBeAMap(): void
    {
        $file = $this->write('config.yaml', "- content_dir\n- templates_dir\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('must be a map of settings');

        SiteConfig::fromFile($file);
    }

    public function testBrokenYamlConfigNamesTheFile(): void
    {
        $file = $this->write('config.yaml', "content_dir: [\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Cannot parse "%s"', $file));

        SiteConfig::fromFile($file);
    }

    public function testUnknownConfigExtensionIsRejected(): void
    {
        $file = $this->write('config.txt', "content_dir = content\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Site config "%s" must be a .php, .yaml or .yml file.', $file));

        SiteConfig::fromFile($file);
    }

    /**
     * YAML 1.2 booleans only: "yes" is a string, so it cannot switch the cache on silently.
     */
    public function testYamlFlagMustBeABoolean(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->write('config.yaml', implode("\n", [
            'content_dir: content',
            'templates_dir: templates',
            'output_dir: build',
            'incremental: yes',
        ]) . "\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('requires a boolean "incremental"');

        SiteConfig::fromFile($file);
    }

    /**
     * A chain mixes the formats: the extension decides how each file is read (section 2).
     */
    public function testYamlEntryExtendsAPhpParent(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.common.php', "<?php\n\nreturn ['env' => ['APP_ENV'], 'incremental' => true];\n");

        $file = $this->write('config.yaml', implode("\n", [
            'extends: config.common.php',
            'content_dir: content',
            'templates_dir: templates',
            'output_dir: build',
            'env: ["CI"]',
        ]) . "\n");

        $config = SiteConfig::fromFile($file);

        self::assertSame(['CI'], $config->env);
        self::assertTrue($config->incremental);
    }

    public function testPhpEntryExtendsAYamlParent(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.common.yaml', implode("\n", [
            'content_dir: content',
            'templates_dir: templates',
            'output_dir: build',
            'sitemap: false',
            'incremental: true',
        ]) . "\n");

        $file = $this->write('config.php', "<?php\n\nreturn ['extends' => 'config.common.yaml', 'sitemap' => true];\n");

        $config = SiteConfig::fromFile($file);

        self::assertTrue($config->sitemap);
        self::assertTrue($config->incremental);
    }

    /**
     * "." and ".." of a resolved path are collapsed (section 2), so the config strings name
     * the directory itself rather than a walk to it.
     */
    public function testResolvedPathsAreNormalized(): void
    {
        $this->directory('site/content');
        $this->directory('site/templates');

        $file = $this->write('site/config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => './content/',
                'templates_dir' => '../site/templates',
                'output_dir' => 'build/../build',
            ];
            PHP);

        $config = SiteConfig::fromFile($file);
        $base = dirname((string) realpath($file));

        self::assertSame($base . DIRECTORY_SEPARATOR . 'content', $config->contentDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'templates', $config->templatesDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'build', $config->outputDir);
    }

    /**
     * "mockups_dir" of docs/spec.md, section 29.2: an optional path like the other
     * directories, resolved against the config file. Its absence keeps the key null, so a
     * site without mockups reads as before.
     */
    public function testReadsMockupsDirAndResolvesIt(): void
    {
        $this->directory('content');
        $this->directory('templates');
        $this->directory('mockups');

        $file = $this->writeConfig(
            $this->path('content'),
            $this->path('templates'),
            $this->path('build'),
            ["'mockups_dir' => 'mockups',"],
        );

        $config = SiteConfig::fromFile($file);

        self::assertSame($this->path('mockups'), $config->mockupsDir);
    }

    public function testMockupsDirIsOptionalAndItsDirectoryNeedNotExist(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig(
            $this->path('content'),
            $this->path('templates'),
            $this->path('build'),
        );

        self::assertNull(SiteConfig::fromFile($file)->mockupsDir);

        // "build" never reads the mockups, so a forgotten directory must not break it
        $file = $this->writeConfig(
            $this->path('content'),
            $this->path('templates'),
            $this->path('build'),
            ["'mockups_dir' => 'missing/mockups',"],
        );

        self::assertSame($this->path('missing/mockups'), SiteConfig::fromFile($file)->mockupsDir);
    }

    public function testMockupsDirMustBeAString(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig(
            $this->path('content'),
            $this->path('templates'),
            $this->path('build'),
            ["'mockups_dir' => 42,"],
        );

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            sprintf('Site config "%s" requires a non-empty string "mockups_dir".', $file),
        );

        SiteConfig::fromFile($file);
    }

    /**
     * The compiler writes into templates_dir, so a mockups directory equal to it would
     * compile a mockup into itself (section 29.2). The check is textual, so the directory
     * does not have to exist.
     */
    public function testMockupsDirMustNotBeTemplatesDir(): void
    {
        $templates = $this->directory('templates');

        $file = $this->writeConfig(
            $this->path('content'),
            $templates,
            $this->path('build'),
            ["'mockups_dir' => " . var_export($templates, true) . ','],
        );

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('templates_dir and mockups_dir must not be nested.');

        SiteConfig::fromFile($file);
    }

    public function testMockupsDirMustNotBeInsideOutputDir(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig(
            $this->path('content'),
            $this->path('templates'),
            $this->path('build'),
            ["'mockups_dir' => 'build/mockups',"],
        );

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('mockups_dir must not be inside output_dir.');

        SiteConfig::fromFile($file);
    }

    public function testMockupsDirMustNotBeNestedInContentDir(): void
    {
        $content = $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig(
            $content,
            $this->path('templates'),
            $this->path('build'),
            ["'mockups_dir' => 'content/mockups',"],
        );

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('content_dir and mockups_dir must not be nested.');

        SiteConfig::fromFile($file);
    }

    /**
     * @param list<string> $extra additional entries, already written as PHP lines
     */
    private function writeConfig(string $content, string $templates, string $output, array $extra = []): string
    {
        $lines = [
            "'content_dir' => " . var_export($content, true) . ',',
            "'templates_dir' => " . var_export($templates, true) . ',',
            "'output_dir' => " . var_export($output, true) . ',',
        ];

        foreach ($extra as $line) {
            $lines[] = $line;
        }

        return $this->write('config.php', "<?php\n\nreturn [\n    " . implode("\n    ", $lines) . "\n];\n");
    }

    private function directory(string $relative): string
    {
        $directory = $this->path($relative);

        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        return $directory;
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
