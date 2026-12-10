<?php

declare(strict_types=1);

return [
    // 0.1 pages still live in site/pages; the content tree arrives in 0.2.
    'content_dir' => __DIR__ . '/pages',
    'templates_dir' => __DIR__ . '/templates',
    'output_dir' => dirname(__DIR__) . '/build',
];
