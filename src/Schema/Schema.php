<?php

declare(strict_types=1);

namespace ForkGen\Schema;

/**
 * Validated routes.yaml: site variables flattened to dotted names and the route list in
 * source order. The first matching route wins (docs/spec.md, section 4.4).
 */
final class Schema
{
    /**
     * @param array<string, string|int|float|bool> $vars     flattened names, for example "author.name"
     * @param list<Route>                          $routes
     * @param list<string>                         $warnings non-fatal schema warnings
     */
    public function __construct(
        public readonly array $vars,
        public readonly array $routes,
        public readonly array $warnings = [],
    ) {
    }

    public function routeFor(string $directory): ?Route
    {
        foreach ($this->routes as $route) {
            if ($route->matches($directory)) {
                return $route;
            }
        }

        return null;
    }
}
