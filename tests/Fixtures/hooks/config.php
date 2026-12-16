<?php

declare(strict_types=1);

// Hooks and data fixture of docs/spec.md, sections 36, 37 and 38; tests copy it into a temporary directory.
return [
    'content_dir' => __DIR__ . '/content',
    'templates_dir' => __DIR__ . '/templates',
    'output_dir' => __DIR__ . '/build',
    'incremental' => true,
    'assets_dir' => __DIR__ . '/static',
    'data_dir' => __DIR__ . '/data',
    'hooks' => [
        'field_text' => __DIR__ . '/hooks/field-text.php',
        'page_rendered' => __DIR__ . '/hooks/page-rendered.php',
        'asset' => __DIR__ . '/hooks/asset.php',
        'after_build' => __DIR__ . '/hooks/after-build.php',
    ],
];
