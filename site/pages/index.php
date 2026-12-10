<?php

declare(strict_types=1);

return [
    'title' => 'ForkGen',
    'data' => [
        'intro' => 'A tiny static site generator that renders every page in its own fork.',
        'highlights' => [
            'Pages are plain PHP files: a title, a template and arbitrary data.',
            'A broken template fails only its own fork, the rest of the site is still written.',
            'Output is directory-style HTML: "/about/" becomes "about/index.html".',
        ],
    ],
];
