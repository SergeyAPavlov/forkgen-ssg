<?php

declare(strict_types=1);

namespace ForkGen\Tests\Config;

use ForkGen\Config\SiteConfig;
use ForkGen\Config\UrlStyle;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Hook\Hooks;
use ForkGen\Log\LogLevel;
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
     * "log" of docs/spec.md, section 31.3: the threshold "level" is optional and defaults to
     * "report"; "files" maps a path to an explicit list of the levels the file receives.
     */
    public function testLogDefaultsToReportWithoutFiles(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $config = SiteConfig::fromFile($this->writeConfig('content', 'templates', 'build'));

        self::assertSame(LogLevel::Report, $config->logLevel);
        self::assertSame([], $config->logFiles);
    }

    public function testReadsLogLevelAndResolvesLogFiles(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'log' => [",
            "    'level' => 'info',",
            "    'files' => [",
            "        'var/log/build.log' => ['short', 'error'],",
            "        'logs/all.log' => ['debug'],",
            '    ],',
            '],',
        ]);

        $config = SiteConfig::fromFile($file);
        $base = dirname((string) realpath($file));

        self::assertSame(LogLevel::Info, $config->logLevel);
        self::assertSame(
            [
                $base . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'build.log' => [
                    LogLevel::Short,
                    LogLevel::Error,
                ],
                $base . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'all.log' => [LogLevel::Debug],
            ],
            $config->logFiles,
        );
    }

    public function testLogFileInsideOutputDirIsRejected(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'log' => ['files' => ['build/run.log' => ['short']]],",
        ]);
        $base = dirname((string) realpath($file));

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf(
            'Log file "%s" must not be inside output_dir.',
            $base . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'run.log',
        ));

        SiteConfig::fromFile($file);
    }

    public function testUnknownLogLevelIsRejected(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'log' => ['level' => 'verbos'],",
        ]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Unknown "log.level" "verbos" (known: debug, info, report, short, notice, warning, error, fail).',
        );

        SiteConfig::fromFile($file);
    }

    public function testUnknownLogFileLevelIsRejected(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'log' => ['files' => ['logs/run.log' => ['short', 'verbos']]],",
        ]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Unknown log level "verbos" for "logs/run.log" (known: debug, info, report, short, notice, warning, error, fail).',
        );

        SiteConfig::fromFile($file);
    }

    public function testUnknownLogKeyIsRejected(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'log' => ['levels' => 'info'],",
        ]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Unknown config key "log.levels" in "%s".', $file));

        SiteConfig::fromFile($file);
    }

    public function testLogMustBeAMap(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', ["'log' => 'debug',"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Site config "%s" requires a map "log".', $file));

        SiteConfig::fromFile($file);
    }

    public function testLogLevelMustBeAString(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'log' => ['level' => true],",
        ]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Site config "%s" requires a string "log.level".', $file));

        SiteConfig::fromFile($file);
    }

    public function testLogFileLevelsMustBeANonEmptyList(): void
    {
        $this->directory('content');
        $this->directory('templates');

        foreach (['[]', "'short'", "['short' => true]"] as $levels) {
            $file = $this->writeConfig('content', 'templates', 'build', [
                "'log' => ['files' => ['logs/run.log' => " . $levels . ']],',
            ]);

            try {
                SiteConfig::fromFile($file);
                self::fail('The levels of a log file must be a non-empty list: ' . $levels);
            } catch (ForkGenException $error) {
                self::assertSame(
                    sprintf(
                        'Site config "%s" requires a non-empty list of levels for "log.files" entry "logs/run.log".',
                        $file,
                    ),
                    $error->getMessage(),
                );
            }
        }
    }

    public function testLogFilesMustBeAMap(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'log' => ['files' => ['short']],",
        ]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            sprintf('Site config "%s" requires a map "log.files" with a list of levels per file.', $file),
        );

        SiteConfig::fromFile($file);
    }

    public function testTheLogBlockOfAChildReplacesTheOneOfTheParent(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.common.php', "<?php\n\nreturn " . var_export([
            'log' => ['level' => 'info', 'files' => ['var/parent.log' => ['short']]],
        ], true) . ";\n");

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'extends' => 'config.common.php',",
            "'log' => ['level' => 'debug'],",
        ]);

        $config = SiteConfig::fromFile($file);

        self::assertSame(LogLevel::Debug, $config->logLevel);
        self::assertSame([], $config->logFiles);
    }

    public function testYamlLogIsRead(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->write('config.yaml', implode("\n", [
            'content_dir: content',
            'templates_dir: templates',
            'output_dir: build',
            'log:',
            '  level: notice',
            '  files:',
            '    logs/run.log: [short, error]',
        ]) . "\n");

        $config = SiteConfig::fromFile($file);
        $base = dirname((string) realpath($file));

        self::assertSame(LogLevel::Notice, $config->logLevel);
        self::assertSame(
            [$base . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'run.log' => [LogLevel::Short, LogLevel::Error]],
            $config->logFiles,
        );
    }

    public function testReadsHooksAndResolvesPathsAgainstTheConfigDirectory(): void
    {
        $this->directory('content');
        $this->directory('templates');
        $this->write('hooks/field-text.php', "<?php\n\nreturn static fn(): string => '';\n");

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'hooks' => ['field_text' => 'hooks/field-text.php'],",
        ]);
        $base = dirname((string) realpath($file));

        $config = SiteConfig::fromFile($file);

        self::assertSame(
            [Hooks::FIELD_TEXT => $base . DIRECTORY_SEPARATOR . 'hooks' . DIRECTORY_SEPARATOR . 'field-text.php'],
            $config->hooks,
        );
        self::assertSame([], SiteConfig::fromFile($this->writeConfig('content', 'templates', 'build2'))->hooks);
    }

    public function testTheHooksMapOfAChildReplacesTheOneOfTheParent(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.common.php', "<?php\n\nreturn " . var_export([
            'hooks' => ['field_text' => 'hooks/field-text.php'],
        ], true) . ";\n");

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'extends' => 'config.common.php',",
            "'hooks' => ['page_rendered' => 'hooks/page-rendered.php'],",
        ]);
        $base = dirname((string) realpath($file));

        $config = SiteConfig::fromFile($file);

        self::assertSame(
            [Hooks::PAGE_RENDERED => $base . DIRECTORY_SEPARATOR . 'hooks' . DIRECTORY_SEPARATOR . 'page-rendered.php'],
            $config->hooks,
        );
    }

    public function testUnknownHookIsRejected(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'hooks' => ['on_build' => 'hooks/on-build.php'],",
        ]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf(
            'Unknown hook "on_build" in "%s" (known: field_text, page_rendered, asset, after_build).',
            $file,
        ));

        SiteConfig::fromFile($file);
    }

    public function testHookPathMustBeANonEmptyString(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'hooks' => ['field_text' => ''],",
        ]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Site config "%s" requires a non-empty string path for hook "field_text".', $file));

        SiteConfig::fromFile($file);
    }

    public function testHookFileMustBeAPhpFile(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'hooks' => ['field_text' => 'hooks/field-text.js'],",
        ]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid hook "field_text" "hooks/field-text.js": only ".php" files are allowed.');

        SiteConfig::fromFile($file);
    }

    public function testHooksMustBeAMap(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', ["'hooks' => 'hooks/field-text.php',"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Site config "%s" requires a map "hooks".', $file));

        SiteConfig::fromFile($file);
    }

    public function testHookFileInsideOutputDirIsRejected(): void
    {
        $this->directory('content');
        $this->directory('templates');
        $this->directory('build/hooks');

        $file = $this->writeConfig('content', 'templates', 'build', [
            "'hooks' => ['field_text' => 'build/hooks/field-text.php'],",
        ]);
        $base = dirname((string) realpath($file));

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf(
            'Hook file "%s" must not be inside output_dir.',
            $base . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'hooks' . DIRECTORY_SEPARATOR . 'field-text.php',
        ));

        SiteConfig::fromFile($file);
    }

    public function testReadsDataDirAndResolvesIt(): void
    {
        $this->directory('content');
        $this->directory('templates');
        $this->directory('data');

        $file = $this->writeConfig('content', 'templates', 'build', ["'data_dir' => 'data',"]);
        $base = dirname((string) realpath($file));

        $config = SiteConfig::fromFile($file);

        self::assertSame($base . DIRECTORY_SEPARATOR . 'data', $config->dataDir);
        self::assertNull(SiteConfig::fromFile($this->writeConfig('content', 'templates', 'build2'))->dataDir);
    }

    public function testMissingDataDirIsRejected(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', ["'data_dir' => 'data',"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Directory "%s" does not exist.', $this->path('data')));

        SiteConfig::fromFile($file);
    }

    public function testDataDirFollowsTheLocationInvariants(): void
    {
        $this->directory('content');
        $this->directory('templates');
        $this->directory('data/build');

        $file = $this->writeConfig('content', 'templates', 'data/build', ["'data_dir' => 'data',"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('output_dir must not be inside data_dir.');

        SiteConfig::fromFile($file);
    }

    public function testDataDirInsideContentIsRejected(): void
    {
        $this->directory('content/data');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', ["'data_dir' => 'content/data',"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('content_dir and data_dir must not be nested.');

        SiteConfig::fromFile($file);
    }

    public function testDataDirMustBeAString(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build', ["'data_dir' => 5,"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Site config "%s" requires a non-empty string "data_dir".', $file));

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
