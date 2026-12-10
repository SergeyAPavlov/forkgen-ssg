<?php

declare(strict_types=1);

namespace ForkGen\Tests\Schema;

use ForkGen\Schema\Route;
use ForkGen\Schema\Schema;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase
{
    public function testRouteForReturnsTheFirstMatch(): void
    {
        $first = new Route('/blog/*', []);
        $second = new Route('/blog/**', []);
        $schema = new Schema(['title' => 'Demo'], [$first, $second]);

        self::assertSame($first, $schema->routeFor('/blog/hello'));
        self::assertSame($second, $schema->routeFor('/blog'));
        self::assertNull($schema->routeFor('/'));
    }

    public function testExposesVarsAndWarnings(): void
    {
        $schema = new Schema(
            vars: ['site.title' => 'Demo', 'flags' => true],
            routes: [],
            warnings: ['route "/shop/**" matched nothing'],
        );

        self::assertSame(['site.title' => 'Demo', 'flags' => true], $schema->vars);
        self::assertSame([], $schema->routes);
        self::assertSame(['route "/shop/**" matched nothing'], $schema->warnings);
    }
}
