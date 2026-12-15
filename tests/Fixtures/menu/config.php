<?php

declare(strict_types=1);

// Nested menu fixture of docs/spec.md, section 35; tests copy it into a temporary directory.
return [
    'content_dir' => __DIR__ . '/content',
    'templates_dir' => __DIR__ . '/templates',
    'output_dir' => __DIR__ . '/build',
    'incremental' => true,
];
