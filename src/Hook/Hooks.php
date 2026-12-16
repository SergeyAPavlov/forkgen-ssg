<?php

declare(strict_types=1);

namespace ForkGen\Hook;

use Closure;
use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Log\Logger;
use Throwable;

/**
 * The hooks of a build (docs/spec.md, sections 36 and 38): the functions loaded from the
 * files of the "hooks" key of the config, the hashes of those files and the logger every
 * hook receives. The "asset" hook of section 38 has no hash: the HTML of a page does not
 * depend on the bytes of an asset.
 *
 * A site without hooks has an object of no-ops: "field_text" returns the text it was given,
 * "page_rendered" and "after_build" do nothing, "asset" copies the file, so the call sites
 * need no branches and the fingerprint lines of section 36.7 are "-". A build made without a
 * logger (the API of SiteGenerator) passes a silent one: a hook always receives a Logger.
 *
 * An exception of a hook becomes a ForkGenException with the name of the hook and what it
 * was called for, so a broken hook reads like every other error of section 12.3; the
 * "field_text" hook must return a string, and anything else is an error too.
 */
final class Hooks
{
    public const FIELD_TEXT = 'field_text';

    public const PAGE_RENDERED = 'page_rendered';

    public const ASSET = 'asset';

    public const AFTER_BUILD = 'after_build';

    /** Names of the "hooks" map of section 36.2, in the order diagnostics list them. */
    public const NAMES = [self::FIELD_TEXT, self::PAGE_RENDERED, self::ASSET, self::AFTER_BUILD];

    /**
     * @param (Closure(FieldText, Logger): mixed)|null  $fieldText    transforms the text of a field file
     * @param string|null                               $fieldTextHash  sha256 of the hook file, null without the hook
     * @param (Closure(PageResult, Logger): mixed)|null $pageRendered runs after a page was rendered
     * @param string|null                               $pageRenderedHash sha256 of the hook file, null without the hook
     * @param (Closure(Asset, Logger): mixed)|null      $asset        replaces the copy of an asset (section 38)
     * @param (Closure(SiteConfig, Logger): mixed)|null $afterBuild   runs after a successful build
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly ?Closure $fieldText = null,
        private readonly ?string $fieldTextHash = null,
        private readonly ?Closure $pageRendered = null,
        private readonly ?string $pageRenderedHash = null,
        private readonly ?Closure $asset = null,
        private readonly ?Closure $afterBuild = null,
    ) {}

    /**
     * Hooks of a site without hooks: every call is a no-op that keeps the content unchanged;
     * "asset" copies the file, which is what an asset becomes without processing.
     */
    public static function none(): self
    {
        return new self(Logger::silent());
    }

    /**
     * Text of a field file as the hook leaves it (docs/spec.md, section 36.4): the input text
     * when there is no hook, the hook result otherwise, which must be a string.
     */
    public function fieldText(FieldText $field): string
    {
        if ($this->fieldText === null) {
            return $field->text;
        }

        try {
            $text = ($this->fieldText)($field, $this->logger);
        } catch (Throwable $error) {
            throw new ForkGenException(sprintf(
                'Hook "field_text" failed for "%s": %s',
                $field->file,
                $error->getMessage(),
            ));
        }

        if (!is_string($text)) {
            throw new ForkGenException(sprintf(
                'Hook "field_text" must return a string for "%s", %s given.',
                $field->file,
                get_debug_type($text),
            ));
        }

        return $text;
    }

    /**
     * Calls the "page_rendered" hook on the page (docs/spec.md, section 36.5); the hook
     * changes the HTML of the result in place. A failure is an error of that page.
     */
    public function pageRendered(PageResult $page): void
    {
        if ($this->pageRendered === null) {
            return;
        }

        try {
            ($this->pageRendered)($page, $this->logger);
        } catch (Throwable $error) {
            throw new ForkGenException(sprintf(
                'Hook "page_rendered" failed for "%s": %s',
                $page->url,
                $error->getMessage(),
            ));
        }
    }

    /**
     * Copies an asset (docs/spec.md, section 38): without the hook the file goes from "from"
     * to "to" as in section 10.2, with the hook the hook decides what is written. A failure
     * is an error of the build: the pages, the cache and the assets already copied stay where
     * they are, the build returns 1.
     */
    public function asset(Asset $asset): void
    {
        if ($this->asset === null) {
            if (!copy($asset->from, $asset->to)) {
                throw new ForkGenException(sprintf(
                    'Cannot copy "%s" to "%s".',
                    $asset->from,
                    $asset->to,
                ));
            }

            return;
        }

        try {
            ($this->asset)($asset, $this->logger);
        } catch (Throwable $error) {
            throw new ForkGenException(sprintf(
                'Hook "asset" failed for "%s": %s',
                $asset->file,
                $error->getMessage(),
            ));
        }
    }

    /**
     * Calls the "after_build" hook (docs/spec.md, section 36.6). A failure is an error of the
     * build: the pages and assets stay where they are, the build returns 1.
     */
    public function afterBuild(SiteConfig $config): void
    {
        if ($this->afterBuild === null) {
            return;
        }

        try {
            ($this->afterBuild)($config, $this->logger);
        } catch (Throwable $error) {
            throw new ForkGenException(sprintf('Hook "after_build" failed: %s', $error->getMessage()));
        }
    }

    /**
     * sha256 of the "field_text" hook file, null when the site has no such hook: the
     * fingerprint line and the div cache key of section 36.7.
     */
    public function fieldTextHash(): ?string
    {
        return $this->fieldTextHash;
    }

    /**
     * sha256 of the "page_rendered" hook file, null when the site has no such hook.
     */
    public function pageRenderedHash(): ?string
    {
        return $this->pageRenderedHash;
    }
}
