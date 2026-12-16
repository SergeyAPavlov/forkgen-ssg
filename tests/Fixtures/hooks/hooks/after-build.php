<?php

declare(strict_types=1);

use ForkGen\Config\SiteConfig;
use ForkGen\Log\Logger;

// The "after_build" hook of the fixture: counts the builds in "after-build.txt" (section 36.6).
return static function (SiteConfig $config, Logger $logger): void {
    $file = $config->outputDir . DIRECTORY_SEPARATOR . 'after-build.txt';
    $runs = is_file($file) ? (int) trim((string) file_get_contents($file)) : 0;
    file_put_contents($file, (string) ($runs + 1));
};
