<?php

declare(strict_types=1);

// Demo fixture of docs/spec.md, section 15; tests copy it into a temporary directory.
return [
    'content_dir' => __DIR__ . '/content',
    'templates_dir' => __DIR__ . '/templates',
    'output_dir' => __DIR__ . '/build',
    'assets_dir' => __DIR__ . '/static',
    // Language of the site (docs/spec.md, sections 27.2 and 27.7); the fixture keeps one
    // language, so the page count of section 15 stays as it is.
    'languages' => ['ru'],
    // Canonical links (page.url) and sitemap.xml need an absolute "base_url" in the vars
    // of routes.yaml; the sitemap itself is switched on here (docs/spec.md, section 24.3).
    'sitemap' => true,
];
