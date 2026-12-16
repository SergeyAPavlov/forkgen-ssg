<?php

declare(strict_types=1);

use ForkGen\Hook\Asset;
use ForkGen\Log\Logger;

// The "asset" hook of the fixture (docs/spec.md, section 38): a style sheet loses its
// comments and line breaks, every other asset is copied as it is.
return static function (Asset $asset, Logger $logger): void {
    if (!str_ends_with($asset->file, '.css')) {
        copy($asset->from, $asset->to);

        return;
    }

    $css = (string) file_get_contents($asset->from);
    $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
    file_put_contents($asset->to, trim((string) preg_replace('/\s*\R\s*/', ' ', $css)));
};
