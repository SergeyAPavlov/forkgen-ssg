# ForkGen

A minimal static site generator that renders every page in its own fork on top of
[`sergeyapavlov/php-fork-join`](https://github.com/SergeyAPavlov/php-fork-join).

> Status: skeleton (`0.1.0-dev`). The PHP-page content model described below is being replaced
> by a `content/` tree plus a YAML routing schema (`site/routes.yaml`), specified in
> [docs/spec.md](docs/spec.md) (Russian) and planned for `0.2.0`. See [NOTES.md](NOTES.md)
> for the roadmap.

## How it works

1. `ContentLoader` discovers pages: every `.php` file in the pages directory returns
   an array with a title, an optional path/template and template data.
2. `SiteGenerator` turns each page into a fork: `ForkJoin::all()` renders all pages,
   and a broken template fails only its own fork.
3. Successful results are written as directory-style HTML (`/about/` → `about/index.html`).
4. The report lists failures by page path together with the source file, and the CLI
   exits with code 1 when at least one page failed.

Every page gets a fork key derived from its id: `blog/hello` → `blog-hello`, `контакты` →
`контакты`. Two different ids can map to the same key (`blog/hello` and `blog-hello`), so a
site with colliding keys is rejected during content discovery instead of letting one fork
overwrite the result of another.

## Requirements

- PHP 8.1 or newer
- Composer 2

## Installation

```bash
composer install
```

The library is wired through a VCS repository (`sergeyapavlov/php-fork-join`, branch
`dev-master`) configured in `composer.json`. The entry uses `"no-api": true` because Composer
generates an SSH URL for private GitHub repositories resolved through the GitHub API, while the
repository has to be cloned over HTTPS. Without the API, resolution goes through plain `git`
using the HTTPS URL, so no proxy or token is needed. To switch to Packagist later:

1. remove the `repositories` block from `composer.json`;
2. change the constraint to a released version, e.g. `"sergeyapavlov/php-fork-join": "^0.1"`;
3. drop `config.preferred-install` (it only exists to install the private repo from source);
4. run `composer update sergeyapavlov/php-fork-join`.

## Usage

```bash
php bin/forkgen build --config=site/config.php   # render the demo site into build/
php bin/forkgen build --clean                    # wipe build/ first
php bin/forkgen --version
php bin/forkgen help
composer demo                                    # same as the first command
```

## Site format

`site/config.php` returns the site configuration (relative paths are resolved against
the config file directory):

```php
return [
    'title' => 'ForkGen demo',
    'base_url' => 'https://example.test',
    'pages_dir' => __DIR__ . '/pages',
    'templates_dir' => __DIR__ . '/templates',
    'output_dir' => dirname(__DIR__) . '/build',
    'layout' => 'layout', // optional, defaults to "layout"
];
```

A page (`site/pages/about.php`) returns an array:

```php
return [
    'title' => 'About',              // required
    'path' => '/about/',             // optional, derived from the file name
    'template' => 'page',            // optional, defaults to "page"
    'data' => ['paragraphs' => []],  // optional, exposed to the template
];
```

Templates are plain PHP files in the templates directory. They receive `$site`,
`$page`, `$pages` and — in the layout — `$content`.

When a template throws, only that page fails: the report line names the URL and the source
file, e.g. `failed /broken/ (site/pages/broken.php): boom`, and the CLI returns 1.

## Project layout

```
bin/forkgen                 CLI entry point
src/Config/SiteConfig.php   config loading and path resolution
src/Content/                page discovery (ContentLoader, Page)
src/Render/Renderer.php     template + layout rendering
src/Generate/               SiteGenerator (forks), BuildReport
src/Console/Application.php build/help commands, exit codes
site/                       demo site: config, pages, templates
tests/                      PHPUnit tests
docs/spec.md                content model and routing schema specification (0.2)
```

## Tests

```bash
composer test
```

## License

MIT — see [LICENSE](LICENSE).
