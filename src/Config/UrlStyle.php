<?php

declare(strict_types=1);

namespace ForkGen\Config;

/**
 * How the generator writes URLs into HTML (docs/spec.md, sections 8 and 22).
 *
 * The model keeps canonical URLs only ("/blog/hello/"); a different form is produced at
 * the render boundary, so the report, output files and error messages never depend on it
 * (section 22.4). "absolute" is the 0.3 behaviour and the default.
 */
enum UrlStyle: string
{
    /** Site-root absolute: "/blog/hello/", prefixed with "base_path" when it is set. */
    case Absolute = 'absolute';

    /** Relative to the current page: "../../blog/hello/". */
    case Relative = 'relative';

    /** Relative to the current page, with the file name: "../../blog/hello/index.html". */
    case File = 'file';
}
