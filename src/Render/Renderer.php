<?php

declare(strict_types=1);

namespace ForkGen\Render;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\Page;
use ForkGen\Exceptions\ForkGenException;
use Throwable;

/**
 * Renders a page template inside the site layout.
 *
 * Templates are plain PHP files; they get $site, $page, $pages and (in the layout) $content.
 */
final class Renderer
{
    public function __construct(private readonly SiteConfig $config)
    {
    }

    /**
     * @param list<Page> $pages all site pages, for navigation
     */
    public function render(Page $page, array $pages): string
    {
        $content = $this->renderFile($this->config->templateFile($page->template), [
            'site' => $this->config,
            'page' => $page,
            'pages' => $pages,
        ]);

        return $this->renderFile($this->config->layoutFile(), [
            'site' => $this->config,
            'page' => $page,
            'pages' => $pages,
            'content' => $content,
        ]);
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function renderFile(string $file, array $variables): string
    {
        if (!is_file($file)) {
            throw new ForkGenException(sprintf('Template "%s" was not found.', $file));
        }

        extract($variables, EXTR_SKIP);

        ob_start();

        try {
            require $file;
        } catch (Throwable $error) {
            ob_end_clean();

            throw $error;
        }

        return (string) ob_get_clean();
    }
}
