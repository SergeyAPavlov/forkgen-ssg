# ForkGen

A small static site generator that renders every page in its own fork on top of
[`sergeyapavlov/php-fork-join`](https://github.com/SergeyAPavlov/php-fork-join).

A broken template fails only its own page: the other pages are still written, the report
names the block and the source file, and the CLI exits with code `1`.

> Status: `0.2.0`. The content model is a `content/` directory tree plus a YAML routing
> schema (`routes.yaml`); the full specification is in [docs/spec.md](docs/spec.md)
> (Russian). [NOTES.md](NOTES.md) is the internal development journal.

## How it works

1. A directory of the content tree is a page: `content/blog/hello/` becomes `/blog/hello/`.
   Routes in `routes.yaml` decide which directories are pages and which blocks render them.
2. Each page is a flat concatenation of blocks. A block either renders one content field
   (`title.md`, `body.md`, ...) or runs a text template with `{{ placeholders }}`.
3. A repeater block walks the direct subdirectories of its source directory, sorts them,
   applies `range` and renders every item with `item.*` values.
4. `SiteGenerator` runs one fork per page with `ForkJoin::all()` and writes successful
   results as directory-style HTML (`/about/` → `about/index.html`).
5. Assets are copied after the pages: content files keep their relative path, and
   `assets_dir` is copied into `<output>/<basename(assets_dir)>/`.

## Requirements

- PHP 8.1 or newer
- Composer 2

## Installation

```bash
composer install
```

The library is wired through a VCS repository (`sergeyapavlov/php-fork-join`, branch
`dev-master`) configured in `composer.json`. The entry uses `"no-api": true` because
Composer generates an SSH URL for private GitHub repositories resolved through the GitHub
API, while the repository has to be cloned over HTTPS. Without the API, resolution goes
through plain `git` using the HTTPS URL, so no proxy or token is needed. To switch to
Packagist later:

1. remove the `repositories` block from `composer.json`;
2. change the constraint to a released version, e.g. `"sergeyapavlov/php-fork-join": "^0.1"`;
3. drop `config.preferred-install` (it only exists to install the private repo from source);
4. run `composer update sergeyapavlov/php-fork-join`.

## Usage

```bash
php bin/forkgen build --config=site/config.php   # render the demo site into build/
php bin/forkgen build --clean                    # wipe the output directory first
php bin/forkgen build --now=2026-01-01T00:00:00Z # reproducible "now" value
php bin/forkgen --version
php bin/forkgen help
composer demo                                    # build --config=site/config.php --clean
php -S localhost:8000 -t build                   # look at the result (optional)
```

The report goes to stdout, errors go to stderr with the `forkgen: ` prefix. Exit codes:
`0` — everything is built, `1` — config, schema or build error, `2` — CLI error (unknown
command or option, unexpected argument, an invalid `--now` value).

## Site format

### `site/config.php`

The file returns an array; relative paths are resolved against the directory of the
config file.

```php
return [
    'content_dir'   => __DIR__ . '/content',
    'templates_dir' => __DIR__ . '/templates',
    'output_dir'    => dirname(__DIR__) . '/build',
    'routes_file'   => __DIR__ . '/routes.yaml', // optional, defaults to routes.yaml
    'assets_dir'    => __DIR__ . '/static',      // optional
    'env'           => ['APP_ENV'],              // optional: env.NAME allowlist
];
```

Unknown keys are rejected. The output directory must not overlap the sources, and the
source directories must not contain each other.


### `routes.yaml`

```yaml
vars:
  title: ForkGen demo
  base_url: https://example.test

routes:
  - path: /
    blocks:
      - { name: hero, template: page }

  - path: /blog/*          # exactly one segment after /blog
    blocks:
      - { name: post, template: post }

  - path: /blog
    paginate: { per_page: 10 }
    blocks:
      - name: posts
        path: "[]"        # direct subdirectories of the page directory
        repeat: page      # the slice of the current pagination page
        template: post-item
        sort: date
        order: desc
        wrap: post-list
        empty: post-list-empty
        separator: "\n"
```

Patterns are absolute and anchored: `/`, `/about`, `/blog/*` and `/blog/**`; the first
matching route wins. `vars` become `site.*` values. The demo puts `<!doctype>`, `<head>`,
the navigation and `</html>` into partials, so the blocks above only name the content.

### Content tree

- A directory is a page when a route matches it; the URL is the directory path.
- Fields are files: `title.md`, `body.md`, `date.txt`, `note.html`. Markdown supports GFM
  and fenced divs (`::: note`), which also become fields.
- Directories starting with `_` are service directories: they are never routed or copied,
  but a block can point at them with `path`.
- Any other file in the tree is an asset and is copied as is.
- Names are lowercase letters, digits, `-` and `_`; invalid names fail validation with a
  suggested replacement.

### Templates

Templates are `.html` files in `templates_dir`, referenced without the extension.
Placeholders: `{{ name }}` inserts a value as HTML, `{{ name|text }}` inserts plain text
(for attributes and inline text), `\{{` is a literal `{{`. PHP is never executed.
Unknown placeholders and unclosed `{{` are errors.

`{{ include "partials/site-head" }}` renders another template in a child fork of the page,
so layouts and partials produce a real fork tree and `forkCount` counts the work. A partial
sees the page: its fields, `dir.*`, `page.dir.*`, `site.*`, `env.*` and `page.*`, but no
repeater `item.*` — an include has no fields of its own. Names follow the template rules
(no extension, no `..`, no leading `/`), and includes take no filters or arguments.
Includes may nest 16 levels deep; a deeper chain and a cycle fail the page with
`Include depth exceeded (16) at "..."`. Every `.html` template is scanned during schema
validation, so a missing or malformed include fails before the build:
`Unknown include template "partials/site-head" (from "page")`.

Built-in values: `site.*`, `dir.name|path|url|mtime`, `page.dir.*`, `item.index|first|last`
(inside a repeater only), `env.NAME` (from the `env` allowlist) and `now` (one value per
build, ISO-8601 UTC, overridden by `--now`).

## Build output and report

```
build/
  index.html
  about/index.html
  blog/index.html
  blog/hello/index.html
  blog/hello/cover.jpg
  static/css/site.css
```

```
Built 2 of 3 page(s) in 0.005 s (forks: 3).
  failed /blog/hello/ block #2 "body" (content/blog/hello/body.md): Undefined field "body" ...
  failed /blog/bye/ block #1 "post" include "post → partials/site-head → partials/site-nav" (templates/partials/site-nav.html): Unknown placeholder "menu" ...
skipped:
  /drafts/ (no route)
warnings:
  route "/shop/**" matched nothing
```

A failed page does not stop the build: the report names the page, the block number and
name, the repeater item (`item "/blog/bye"`), the role of a list template (`wrapper` /
`empty`), the include chain down to the failing partial and the source file or directory.
Directories no route matched are listed under `skipped`; non-fatal schema warnings under
`warnings`.

## Project layout

```
bin/forkgen                 CLI entry point
src/Console/Application.php build/help/version, --config/--clean/--now, exit codes
src/Config/SiteConfig.php   config loading and path validation
src/Schema/                 routes.yaml: SchemaLoader, Schema, Route, BlockDefinition
src/Content/                SiteTreeLoader, SiteTree, ContentDirectory, Page, Markdown, FieldResolver
src/Render/                 TemplateRenderer, TemplateScanner, BlockRenderer, PageRenderer,
                            BlockRenderException, IncludeRenderException
src/Generate/               SiteGenerator (forks, assets, --clean), BuildReport
site/                       demo site: config, routes.yaml, content, templates, static
tests/                      PHPUnit tests and fixture sites (tests/Fixtures)
docs/spec.md                content model and routing schema specification
```

## Tests

```bash
composer test
```

## Roadmap

0.3 is planned in `docs/spec.md` (sections 19–21). Two of its three stages are on master
already: collections and pagination (`paginate`, `repeat: page`, `page.number`/`page.total`)
and nested forks (`{{ include "partials/site-head" }}` renders a child fork). Still ahead:

- incremental builds (`incremental`, `cache_dir`, `reused` in the report);
- the `0.3.0` release with the documentation pass.

Not planned yet: tags and archives, RSS/sitemap/404, `serve`/watch, i18n, plugins and events,
asset minification and hashed filenames, composite addressing (`file.item`), nested
repeaters, percent-encoded URLs.

## License

MIT — see [LICENSE](LICENSE).
