<?php

declare(strict_types=1);

return [
    // Demo site of docs/spec.md, section 15; "composer demo" builds it into build/.
    'content_dir' => __DIR__ . '/content',
    'templates_dir' => __DIR__ . '/templates',
    'output_dir' => dirname(__DIR__) . '/build',
    'assets_dir' => __DIR__ . '/static',
];
