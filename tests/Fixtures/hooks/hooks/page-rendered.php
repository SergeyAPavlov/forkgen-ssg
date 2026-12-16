<?php

declare(strict_types=1);

use ForkGen\Hook\PageResult;
use ForkGen\Log\Logger;

// The "page_rendered" hook of the fixture: marks every page with its URL (section 36.5).
return static function (PageResult $page, Logger $logger): void {
    $page->html = str_replace('</body>', '<!-- ' . $page->url . ' -->' . "\n" . '</body>', $page->html);
};
