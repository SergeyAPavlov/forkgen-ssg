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
        $content = $this->renderTemplate($page->template . '.php', [
            'site' => $this->config,
            'page' => $page,
            'pages' => $pages,
        ]);

        return $this->renderTemplate($this->config->layout . '.php', [
            'site' => $this->config,
            'page' => $page,
            'pages' => $pages,
            'content' => $content,
        ]);
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function renderTemplate(string $template, array $variables): string
    {
        $file = $this->config->templatesDir . DIRECTORY_SEPARATOR . $template;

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
