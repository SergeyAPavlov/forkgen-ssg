<?php

/**
 * Page body template.
 *
 * @var ForkGen\Content\Page $page
 * @var ForkGen\Config\SiteConfig $site
 * @var list<ForkGen\Content\Page> $pages
 */

$data = $page->data;
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<article class="page">
    <h1><?= $escape($page->title) ?></h1>

    <?php if (isset($data['intro'])): ?>
        <p class="lead"><?= $escape((string) $data['intro']) ?></p>
    <?php endif; ?>

    <?php if (isset($data['highlights']) && is_array($data['highlights'])): ?>
        <ul>
            <?php foreach ($data['highlights'] as $highlight): ?>
                <li><?= $escape((string) $highlight) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if (isset($data['paragraphs']) && is_array($data['paragraphs'])): ?>
        <?php foreach ($data['paragraphs'] as $paragraph): ?>
            <p><?= $escape((string) $paragraph) ?></p>
        <?php endforeach; ?>
    <?php endif; ?>
</article>
