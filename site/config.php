<?php

declare(strict_types=1);

return [
    // Demo site of docs/spec.md, section 15; "composer demo" builds it into build/.
    // The incremental build keeps its cache in site/var/ (default: "var" next to this
    // file), so a second run without changes reuses every page.
    'content_dir' => __DIR__ . '/content',
    'templates_dir' => __DIR__ . '/templates',
    'output_dir' => dirname(__DIR__) . '/build',
    'assets_dir' => __DIR__ . '/static',
    'incremental' => true,
    // Canonical links (page.url) and sitemap.xml need the absolute "base_url" of the vars
    // in routes.yaml; the sitemap itself is switched on here (docs/spec.md, section 24.3).
    'sitemap' => true,
];
