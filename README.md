# ForkGen

A small static site generator that renders every page in its own fork on top of
[`sergeyapavlov/php-fork-join`](https://github.com/SergeyAPavlov/php-fork-join).

A broken template fails only its own page: the other pages are still written, the report
names the block and the source file, and the CLI exits with code `1`.

> Status: `0.3.0`. The content model is a `content/` directory tree plus a YAML routing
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
6. With `incremental` on, `PageFingerprint` gives every page a content key and a page whose
   key and `index.html` did not change is not rendered at all (`reused` in the report).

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
php bin/forkgen build --clean                    # wipe the output directory and the cache
php bin/forkgen build --now=2026-01-01T00:00:00Z # reproducible "now" value
php bin/forkgen --version
php bin/forkgen help
composer demo                                    # build --config=site/config.php --clean
php -S localhost:8000 -t build                   # look at the result (optional)
```

Run the plain build twice: the second run prints `Built 0 of 10 page(s) (forks: 0,
reused: 10)` and writes nothing.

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
    'incremental'   => true,                     // optional: reuse unchanged pages
    'cache_dir'     => __DIR__ . '/var',         // optional, defaults to var/ next to the config
];
```

Unknown keys are rejected, and `incremental` must be a real boolean. The output directory
and the cache directory must not overlap the sources, the sources must not contain each
other, and the cache must not sit inside the output directory.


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
  and fenced divs (`::: note`), which also become fields. A broken div — unclosed,
  malformed, reserved or colliding with a field — fails validation before the build, so
  a typo in one div does not leave the rest of the site half-built.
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
(inside a repeater only), `page.number|total|prev_url|next_url` (on a paginated route
only), `page.base`/`page.index` (the link prefix and the `file`-style file name), `env.NAME`
(from the `env` allowlist) and `now` (one value per build, ISO-8601 UTC, overridden by
`--now`). With the default `url_style: absolute` the URLs are site-root paths, so
`{{ dir.url }}` is ready for `href`; `page.index` is empty and changes nothing.

## Incremental builds

With `'incremental' => true` the generator keeps a content key per page in
`<cache_dir>/cache.json`. The key covers:

- the fields of the page directory and of every block source directory, including every
  item of a repeater (`title.md`, fenced divs, ...);
- the block templates — `template`, `wrap`, `empty` — with their whole include closure;
- `routes.yaml`: routes, `vars`, sort keys and pagination.

The key is a SHA-256 over sorted `path = sha256(content)` lines with paths relative to the
content root, so moving the site does not change it. A page is reused when its key matches
the cache **and** its `index.html` is still in the output directory: no fork runs, nothing
is written, and the report counts the page in `reused`.

Editing `content/blog/hello/title.md` rebuilds that post and the blog listings that show
its title; editing `templates/partials/site-nav.html` rebuilds every page that includes it.

`now`, `dir.mtime` and `page.dir.mtime` produce HTML that no content key can predict, so
pages that render them — or sort a repeater by `dir.mtime` — are always rebuilt and are
listed as `uses now`:

```
Built 1 of 1 page(s) in 0.003 s (forks: 1, reused: 0).
skipped:
  / (uses now)
```

`--clean` removes the output directory and the cache. A page whose directory is gone loses
its cache entry, but its HTML stays in the output until `--clean` (section 10.4 of the
specification). HTML itself is not stored in the cache, so a deleted output file is rebuilt
instead of being restored.

The cache is local: it is not meant to travel between machines or CI runs. `env` values are
not part of the key, so changed `env.*` values also require `--clean`; `--now` does not
affect the cache, and `now` never reaches a cached page.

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
Built 1 of 4 page(s) in 0.005 s (forks: 3, reused: 1).
  failed /blog/hello/ block #2 "body" (content/blog/hello/body.md): Undefined field "body" ...
  failed /blog/bye/ block #1 "post" include "post → partials/site-head → partials/site-nav" (templates/partials/site-nav.html): Unknown placeholder "menu" ...
skipped:
  /drafts/ (no route)
  /about/ (unchanged)
warnings:
  route "/shop/**" matched nothing
```

A failed page does not stop the build: the report names the page, the block number and
name, the repeater item (`item "/blog/bye"`), the role of a list template (`wrapper` /
`empty`), the include chain down to the failing partial and the source file or directory.
Directories no route matched are listed under `skipped` together with the pages the
incremental build did not render (`unchanged`) or could not cache (`uses now`); non-fatal
schema warnings go under `warnings`. The `reused: N` part appears only when
`incremental` is on.

## Project layout

```
bin/forkgen                 CLI entry point
src/Console/Application.php build/help/version, --config/--clean/--now, exit codes
src/Config/SiteConfig.php   config loading and path validation
src/Schema/                 routes.yaml: SchemaLoader, Schema, Route, BlockDefinition
src/Content/                SiteTreeLoader, SiteTree, ContentDirectory, Page, Markdown, FieldResolver
src/Render/                 TemplateRenderer, TemplateScanner, BlockRenderer, PageRenderer,
                            BlockRenderException, IncludeRenderException
src/Generate/               SiteGenerator (forks, assets, cache, --clean), PageFingerprint,
                            BuildCache, BuildReport
site/                       demo site: config, routes.yaml, content, templates, static
tests/                      PHPUnit tests and fixture sites (tests/Fixtures)
docs/spec.md                content model and routing schema specification
```

## Tests

```bash
composer test
```

## Roadmap

0.3 is complete (`docs/spec.md`, sections 19–22): collections and pagination (`paginate`,
`repeat: page`, `page.number`/`page.total`), nested forks (`{{ include "partials/site-head" }}`
renders a child fork) and incremental builds (`incremental`, `cache_dir`, `reused`).

Next is 0.4: link addressing — `base_path`, relative URLs (`url_style: relative`) and
`file://` builds (`url_style: file`), so that `output_dir` works from a subdirectory of a
domain and from a double-click on `index.html` (section 22). The config keys `base_path`,
`url_style` and the built-in value `site.base_path` are in place and validated, and the
conversion itself works: `dir.url`, `page.dir.url`, `page.prev_url` and `page.next_url`
are written in the selected form, and `page.base`/`page.index` build links that stay
valid in every mode. Templates use `href="{{ page.base }}about/{{ page.index }}"` and
`href="{{ dir.url }}{{ page.index }}"`. `site.assets_url` and a portable `file://` file
set land in the last stage, together with 0.4.0.

Not planned yet: tags and archives, RSS/sitemap/404, `serve`/watch, i18n, plugins and events,
asset minification and hashed filenames, composite addressing (`file.item`), nested
repeaters, percent-encoded URLs.

## License

MIT — see [LICENSE](LICENSE).
