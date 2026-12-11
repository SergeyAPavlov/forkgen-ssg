<?php

declare(strict_types=1);

namespace ForkGen\Render;

use ForkGen\Exceptions\ForkGenException;

/**
 * A failing include with the chain that led to it (docs/spec.md, section 19.2): the block
 * template first, then every included template down to the failure, for example
 * "page → site-head → nav".
 *
 * The child fork keeps the error, so the include that started the fork rethrows it with
 * the chain of its own level: the outermost BlockRenderException sees the whole path and
 * the build report prints it.
 */
final class IncludeRenderException extends ForkGenException
{
    /**
     * @param list<string> $chain block template and the includes down to the failure
     */
    public function __construct(
        public readonly array $chain,
        string $reason = '',
    ) {
        parent::__construct($reason);
    }
}
