<?php

declare(strict_types=1);

namespace ForkGen\Render;

use ForkGen\Exceptions\ForkGenException;

/**
 * A failed block with the context the build report needs (docs/spec.md, sections 7.4 and
 * 12.2): the block number and name, the repeater item, the role of a list template and
 * the source file or directory the error came from.
 *
 * The message stays the message of the underlying error, so diagnostics keep matching
 * the catalog of section 12.3 and the report adds the place around it.
 */
final class BlockRenderException extends ForkGenException
{
    public const ROLE_WRAPPER = 'wrapper';

    public const ROLE_EMPTY = 'empty';

    /**
     * @param string|null $itemPath     URL path of the repeater item, for example "/blog/bye"
     * @param string|null $role         self::ROLE_WRAPPER or self::ROLE_EMPTY for list templates
     * @param string|null $source       field file, template file or directory for the report
     * @param list<string> $includeChain block template and the includes down to the failure
     */
    public function __construct(
        public readonly int $blockNumber,
        public readonly string $blockName,
        public readonly ?string $itemPath = null,
        public readonly ?string $role = null,
        public readonly ?string $source = null,
        public readonly array $includeChain = [],
        string $reason = '',
    ) {
        parent::__construct($reason);
    }
}
