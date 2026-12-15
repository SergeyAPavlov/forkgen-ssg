<?php

declare(strict_types=1);

namespace ForkGen\Schema;

/**
 * Validated routes.yaml: site variables flattened to dotted names, the collections of
 * section 26.4, the site blocks of section 32 and the route list in source order. The
 * first matching route wins (docs/spec.md, section 4.4).
 */
final class Schema
{
    /**
     * @param array<string, string|int|float|bool> $vars        flattened names, for example "author.name"
     * @param list<Route>                          $routes
     * @param list<string>                         $warnings    non-fatal schema warnings
     * @param array<string, Collection>            $collections name => collection
     * @param array<string, BlockDefinition>       $blocks      name => site block, in the order they render
     */
    public function __construct(
        public readonly array $vars,
        public readonly array $routes,
        public readonly array $warnings = [],
        public readonly array $collections = [],
        public readonly array $blocks = [],
    ) {}

    /**
     * First route of a content directory. A collection route describes the URL of a value,
     * not a directory, so it is never the answer here (section 26.4).
     */
    public function routeFor(string $directory): ?Route
    {
        foreach ($this->routes as $route) {
            if ($route->collection === null && $route->matches($directory)) {
                return $route;
            }
        }

        return null;
    }

    /**
     * Route that generates the pages of a collection: one collection, one route
     * (section 26.4).
     */
    public function collectionRoute(string $name): ?Route
    {
        foreach ($this->routes as $route) {
            if ($route->collection === $name) {
                return $route;
            }
        }

        return null;
    }
}
