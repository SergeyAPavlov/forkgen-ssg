<?php

declare(strict_types=1);

namespace ForkGen\Hook;

use Closure;
use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Log\Logger;
use Throwable;

/**
 * Loads the hooks of the "hooks" key of the config (docs/spec.md, section 36.3).
 *
 * The map itself is validated by SiteConfig (names, strings, ".php"); here the files are
 * required and each must return an anonymous function. The sha256 of the "field_text" and
 * "page_rendered" files becomes the material line of the fingerprint (section 36.7); the
 * "asset" (section 38) and "after_build" hooks have no line. The loader runs at the start of
 * a build, before the schema, the data directory and "--clean": a broken hook stops the
 * build before anything is deleted or written.
 *
 * A hook file is self-contained: it returns a closure with everything it needs captured by
 * "use", and declares no named functions or classes — a build of "serve" requires the file
 * again on every rebuild, and a redeclaration would be a fatal error. Only the hook file is
 * hashed: a helper file it includes does not change the fingerprint, so editing a helper
 * needs "--clean" or a touch of the hook file (section 36.12).
 */
final class HookLoader
{
    /**
     * Path of the file being required: a static closure of the loader reads it, so the
     * included file sees no local variable of the loader at all.
     */
    private static string $requiring = '';

    /**
     * @throws ForkGenException when a hook file is missing, unreadable, cannot be loaded or
     *                           returns no function
     */
    public static function load(SiteConfig $config, ?Logger $logger = null): Hooks
    {
        $hashes = [];
        /** @var array<string, Closure> $closures */
        $closures = [];

        foreach ($config->hooks as $name => $file) {
            if (!is_file($file)) {
                throw new ForkGenException(sprintf('Hook file "%s" was not found.', $file));
            }

            $contents = file_get_contents($file);

            if ($contents === false) {
                throw new ForkGenException(sprintf('Cannot read hook file "%s".', $file));
            }

            $hook = self::requireFile($file);

            if (!$hook instanceof Closure) {
                throw new ForkGenException(sprintf(
                    'Hook file "%s" must return a function, %s given.',
                    $file,
                    get_debug_type($hook),
                ));
            }

            $closures[$name] = $hook;
            $hashes[$name] = hash('sha256', $contents);
        }

        $logger ??= Logger::silent();

        return new Hooks(
            $logger,
            $closures[Hooks::FIELD_TEXT] ?? null,
            $hashes[Hooks::FIELD_TEXT] ?? null,
            $closures[Hooks::PAGE_RENDERED] ?? null,
            $hashes[Hooks::PAGE_RENDERED] ?? null,
            $closures[Hooks::ASSET] ?? null,
            $closures[Hooks::AFTER_BUILD] ?? null,
        );
    }

    /**
     * Requires a hook file in a static closure of its own: the included file sees neither the
     * variables nor "$this" of the loader, so a hook cannot depend on how it was loaded. The
     * path travels in a static property rather than a captured variable, because an arrow
     * function (or "use") would hand the hook a variable of the loader.
     */
    private static function requireFile(string $file): mixed
    {
        self::$requiring = $file;

        try {
            return (static function (): mixed {
                return require self::$requiring;
            })();
        } catch (Throwable $error) {
            throw new ForkGenException(sprintf(
                'Cannot load hook file "%s": %s',
                $file,
                $error->getMessage(),
            ));
        } finally {
            self::$requiring = '';
        }
    }
}
