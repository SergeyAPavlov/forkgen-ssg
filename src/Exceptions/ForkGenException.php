<?php

declare(strict_types=1);

namespace ForkGen\Exceptions;

use RuntimeException;

/**
 * Base exception of the generator: broken config, content or template.
 */
class ForkGenException extends RuntimeException
{
}
