# ForkGen

**English** | [Русский](README.ru.md)

[![CI](https://github.com/SergeyAPavlov/forkgen-ssg/actions/workflows/ci.yml/badge.svg)](https://github.com/SergeyAPavlov/forkgen-ssg/actions/workflows/ci.yml)
[![PHP Version](https://img.shields.io/badge/php-8.1%2B-blue.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

A small static site generator that renders every page in its own fork on top of
[`sergeyapavlov/php-fork-join`](https://github.com/SergeyAPavlov/php-fork-join).

A broken template fails only its own page: the other pages are still written, the report
names the block and the source file, and the CLI exits with code `1`.

> Status: `2.1.0`. The content model is a `content/` directory tree plus a YAML routing
> schema (`routes.yaml`); link addressing writes the model URLs as site-root paths,
> page-relative links or `file://`-ready links (section 22); `forkgen serve` rebuilds the
> site on change and serves it with the built-in PHP server (section 23); a page can name its
> output file (`page_file`: `404.html`, `feed.xml`), `page.url` gives the canonical URL of a
> page and `sitemap: true` writes `sitemap.xml` (section 24); the incremental cache also
> keeps the fenced div names of markdown fields, so validation does not re-parse an unchanged
> file (section 25); collections group records by a field value (`tags.md` → `/tags/php/`,
> `date` + `group: month` → `/archive/2026/01/`) without generating content directories
> (section 26); a site can serve several languages from one tree: `languages` in the config,
> `<field>.<lang>.<ext>` translations and `/en/…` mirrors of the same directories (section 27).
> 1.1 splits the config: `extends` chains files of one directory, a YAML config
> (`config.yaml`) is accepted next to the PHP one, and `--output-dir`, `--base-path`,
> `--url-style` and `--no-incremental` override the file for one run (sections 2, 13 and 28).
> 1.2 compiles mockups into block templates: `forkgen mockups` cuts the marked regions of
> `mockups/<name>.html` into `templates/<name>/<region>.html`, `--check` compares the tree
> with the mockups and `--dry-run` prints the plan (section 29). The build model does not
> change — a mockup is a design reference, not a page layout.
> 1.4 adds logging levels: every record has one of `debug`, `info`, `report`, `short`,
> `notice`, `warning`, `error`, `fail`, the stderr threshold is `log.level` or `--log=LEVEL`
> (default `report`), and `log.files` routes levels into log files with a timestamp and a level
> on every line (section 31).
> 1.5 adds site blocks and the `where` filter: the top-level `blocks` map of `routes.yaml`
> defines named blocks (a menu, a shared header) rendered once per page and inserted as
> `{{ block.<name> }}`; `where: { field: menu }` keeps only the directories that carry the
> field, so the menu is data of the content tree, not hardcoded markup (section 32).
> 1.7 adds image fields: a graphic file named as a field (`cover.jpg`) is a field of its
> directory and an asset at once — `{{ cover }}` prints `<img src width height alt>` with the
> size of the file itself, `{{ cover|text }}` is the URL for attributes and a hand-written
> `alt` (section 33).
> 1.8 adds gallery recipes and a loader: `{{ cover }}` prints `loading="lazy"
> decoding="async"` and takes its `alt` from the text field `cover-alt` or `alt`, `dir.count`
> counts the direct subdirectories of any directory, and `bin/forkgen-gallery` imports photos
> into the layouts of the user guide (sections 16 and 17; specification sections 33 and 34).
> 1.9 adds nested menus: a repeater takes the key `children` — a submenu rendered under every
> item and handed to the item template as `{{ children }}` — so a site block builds groups of
> any declared depth (section 35; user guide section 15.1). A group is told from a link by
> data: an empty submenu renders `empty`, a non-empty one `wrap`.
> 2.0 adds build hooks and data files: `hooks` maps `field_text`, `page_rendered` and
> `after_build` to PHP files that return an anonymous function (section 36), and `data_dir`
> turns `.md`, `.html` and `.txt` files outside the content tree into the built-in values
> `data.<path>` (section 37). The name `data` is reserved since 2.0.
> 2.1 adds the `asset` hook: it replaces the copy of every asset of the content tree and of
> `assets_dir` and decides what the output file becomes — other bytes, several files or
> nothing at all (section 38).
> The full specification is in [docs/spec.md](docs/spec.md) (Russian).

## Documentation

- [docs/spec.md](docs/spec.md) — the full specification (Russian).
- [docs/user-guide.md](docs/user-guide.md) — how to build a site without touching the code;
  [docs/user-guide.ru.md](docs/user-guide.ru.md) — the same in Russian.
- [docs/developer-guide.md](docs/developer-guide.md) — code organization, decisions and
  limitations; [docs/developer-guide.ru.md](docs/developer-guide.ru.md) — the same in Russian.
- [README.ru.md](README.ru.md) — this README in Russian.
- [COMPARISON.md](COMPARISON.md) — a comparison with Hugo and Jekyll (Russian).
- [CHANGELOG.md](CHANGELOG.md) — release notes.

## How it works

1. A directory of the content tree is a page: `content/blog/hello/` becomes `/blog/hello/`.
   Routes in `routes.yaml` decide which directories are pages and which blocks render them.
   A route with `collection` is the exception: it gets one virtual page per field value
   (`/tags/php/`) and renders the records that carry the value (section 26).
2. Each page is a flat concatenation of blocks. A block either renders one content field
   (`title.md`, `body.md`, ...) or runs a text template with `{{ placeholders }}`.
3. A repeater block walks the direct subdirectories of its source directory, sorts them,
   applies `range` and renders every item with `item.*` values.
4. `SiteGenerator` runs one fork per page with `ForkJoin::all()` and writes successful
   results as directory-style HTML (`/about/` → `about/index.html`).
5. Assets are copied after the pages: content files keep their relative path, and
   `assets_dir` is copied into `<output>/<basename(assets_dir)>/` — the name
   `site.assets_url` points at (section 22.4).
6. With `incremental` on, `PageFingerprint` gives every page a content key and a page whose
   key and `index.html` did not change is not rendered at all (`reused` in the report).

## Requirements

- PHP 8.1 or newer
- Composer 2
- For `bin/forkgen-gallery` only: the `exif` extension and one of `gd` or `imagick` (declared
  as `suggest` in `composer.json`); the build itself needs none of them

## Installation

ForkGen is an application, not a library: clone the repository and install its dependencies.

```bash
git clone https://github.com/SergeyAPavlov/forkgen-ssg.git
cd forkgen-ssg
composer install
```

The fork-join library is installed from Packagist:
[`sergeyapavlov/php-fork-join`](https://packagist.org/packages/sergeyapavlov/php-fork-join)
(`"sergeyapavlov/php-fork-join": "^0.1"` in `composer.json`). No custom repositories or
authentication are needed — a plain `composer install` is enough.

## Usage

```bash
php bin/forkgen build --config=site/config.php   # render the demo site into build/
php bin/forkgen build --clean                    # wipe the output directory and the cache
php bin/forkgen build --now=2026-01-01T00:00:00Z # reproducible "now" value
php bin/forkgen build --output-dir=preview       # another output directory (relative to cwd)
php bin/forkgen build --base-path=/docs/         # deploy the same site below /docs/
php bin/forkgen build --url-style=relative       # links relative to the current page
php bin/forkgen build --no-incremental           # rebuild every page, keep the cache file
php bin/forkgen build --log=info                 # stderr threshold: debug … fail (section 31)
php bin/forkgen serve                            # dev server: rebuilds on change, serves build/
php bin/forkgen mockups                          # compile mockups into templates/ (section 29)
php bin/forkgen mockups --check                  # verify templates/ against the mockups
php bin/forkgen mockups --dry-run                # print the plan, write nothing
php bin/forkgen --version
php bin/forkgen help
php bin/forkgen-gallery import site/import/eda.yaml   # import photos into content (section 17)
php bin/forkgen-gallery check site/import/eda.yaml    # validate a plan, print the files, write nothing
php bin/forkgen-gallery exif photo.jpg                # print EXIF tags to write a plan
composer demo                                    # build --config=site/config.php --clean
```

Run the plain build twice: the second run prints `Built 0 of 18 page(s) in … s (forks: 0,
reused: 18)` and writes nothing.

All output of `build`, `serve` and `mockups` — the report and the errors — goes to stderr;
stdout carries only `help` and `--version`. Records have levels (`--log=LEVEL`, `log.level`):
the default `report` shows the summary, the failed pages, the `written:` block and notices,
while `--log=info` adds the `skipped:` block and `--log=debug` the records of the run. Errors
are `error` records with the `forkgen: ` prefix. Log files of `log.files` get
`YYYY-MM-DD HH:MM:SS [level] ` on every line. Exit codes: `0` — everything is built, `1` —
config, schema or build error (and mockup drift for `mockups --check`), `2` — CLI error
(unknown command or option, unexpected argument, an invalid `--now`, `--port` or `--log`
value, an unconfigured mockups directory).

`--output-dir`, `--base-path` and `--url-style` replace the config keys of the same name
before the config is validated, so the usual rules apply to them: a combination the config
would reject (`--base-path` together with `url_style: relative`) is a config error, exit code
`1`, while a malformed value is a CLI error, exit code `2`. The set is closed — there is no
generic `--set` — and `--output-dir` is relative to the current directory, not to the config
file. `--base-path` and `--no-incremental` belong to `build` alone; `--output-dir` and
`--url-style` are accepted by `serve` too.

## Site format

### `site/config.php` or `site/config.yaml`

The file returns an array; relative paths are resolved against the directory of the
config file.

```php
return [
    'extends'       => 'config.common.php',      // optional: parent file of the same directory
    'content_dir'   => __DIR__ . '/content',
    'templates_dir' => __DIR__ . '/templates',
    'output_dir'    => dirname(__DIR__) . '/build',
    'routes_file'   => __DIR__ . '/routes.yaml', // optional, defaults to routes.yaml
    'assets_dir'    => __DIR__ . '/static',      // optional
    'mockups_dir'   => __DIR__ . '/mockups',     // optional: mockups of "forkgen mockups" (29)
    'data_dir'      => __DIR__ . '/data',        // optional: data.<path> files (section 37)
    'hooks'         => [                         // optional: build hooks (section 36)
        'field_text' => __DIR__ . '/hooks/field-text.php',
    ],
    'env'           => ['APP_ENV'],              // optional: env.NAME allowlist
    'incremental'   => true,                     // optional: reuse unchanged pages
    'cache_dir'     => __DIR__ . '/var',         // optional, defaults to var/ next to the config
    'base_path'     => '/my-site/',              // optional: URL prefix below the domain root
    'url_style'     => 'absolute',               // optional: absolute | relative | file
    'sitemap'       => true,                     // optional: write sitemap.xml (section 24.3)
    'languages'     => ['ru', 'en'],             // optional: language versions (section 27)
];
```

Unknown keys are rejected, and `incremental` and `sitemap` must be real booleans. The output
directory and the cache directory must not overlap the sources, the sources must not contain
each other, and the cache must not sit inside the output directory. The name of `assets_dir`
is a URL segment as well — lowercase letters, digits, `-`, `_`, `.`, `~` — because the
directory is copied to `<output>/<name>/` and linked as `site.assets_url`. `base_path` and
`url_style` are explained under [Link addressing](#link-addressing), `sitemap` under
[SEO files](#seo-files), `languages` under [Languages](#languages), `mockups_dir` under
[Mockups](#mockups), `data_dir` under [Data files](#data-files) and `hooks` under
[Hooks](#hooks).

The file can be split with `extends`: the key names a parent file **in the same directory** —
a file name, not a path — the parent is loaded first, and the keys of the child win key by
key. Lists such as `env` and `languages` are replaced as a whole, not appended, so a child
can drop a language. Chains are allowed, a cycle is an error, and every file of a chain lives
in one directory, which keeps a relative path meaning the same thing everywhere:

```php
// site/config.common.php — the settings every build shares
return [
    'content_dir'   => __DIR__ . '/content',
    'templates_dir' => __DIR__ . '/templates',
    'output_dir'    => dirname(__DIR__) . '/build',
    'incremental'   => true,
];
```

```php
// site/config.php — a draft build that reuses the shared file
return [
    'extends'    => 'config.common.php',
    'output_dir' => dirname(__DIR__) . '/build-preview',
];
```

`bin/forkgen build --config=site/config.php` reads both files; the page URLs and the cache
still follow the config that is in effect, so a preview build can keep its own `cache_dir`
and `base_path` next to the shared settings.

The same settings can live in `config.yaml` or `config.yml`: the extension picks the format,
the keys and the messages are identical, and paths are relative to the file either way, so
`__DIR__` is not needed.

```yaml
# site/config.yaml
content_dir: content
templates_dir: templates
output_dir: ../build
mockups_dir: mockups
data_dir: data
hooks:
  field_text: hooks/field-text.php
env: [APP_ENV]
incremental: true
```

A chain mixes the formats — `config.yaml` may extend `config.common.php` and the other way
round — because the extension decides how a file is read, not how the site is configured.
YAML is read strictly (YAML 1.2 booleans): `incremental: true` is a boolean, while `yes` and
`on` stay strings and fail the same check a PHP value would fail.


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
- A graphic file named as a field (`cover.jpg`) is an image field **and** an asset:
  `{{ cover }}` prints `<img src width height alt loading="lazy" decoding="async">` with the
  size the file itself stores and the description of `cover-alt`/`alt`, `{{ cover|text }}` is
  the URL for attributes and a hand-written tag (section 33).
- A gallery is a repeater over subdirectories: frames of a record (`frame-01/cover.jpg` with
  `alt.md`) and albums with a cover (`dir.count` is the number of frames) are recipes of the
  user guide (section 16); `bin/forkgen-gallery` writes them from a YAML plan (section 17).
- Directories starting with `_` are service directories: they are never routed or copied,
  but a block can point at them with `path`.
- Any other file in the tree is an asset and is copied as is.
- Names are lowercase Latin letters, digits, `-` and `_`; invalid names fail validation with a
  suggested replacement (Cyrillic gets a transliterated suggestion and is rejected).

### Data files

`'data_dir' => __DIR__ . '/data'` adds values outside the content tree (section 37):

- A `.md`, `.html` or `.txt` file is a value whose name is its path without the extension,
  the segments joined with dots: `faq.md` → `data.faq`, `nav/label.txt` → `data.nav.label`.
- `{{ data.faq }}` prints the HTML of the file by the rules of its format (Markdown with GFM,
  `.html` as is, `.txt` paragraphs), `{{ data.faq|text }}` strips the tags; `|links` refuses a
  data value. Any template, partial or wrapper prints `data.*` — no `path` is needed.
- Names are validated like field names, segment by segment; `_` and `.` entries are skipped; a
  bad format, a bad name or two files with one name (`.md` and `.html`) fail validation with
  one message per file. There are no per-language data translations: `data.*` is the same in
  every language version.
- The directory must exist and is protected from `--clean` like `assets_dir`; a data file
  passes the `field_text` hook, and any edit of a data file rebuilds the whole site.
- `data` is a reserved name since 2.0: a field, block, `where.field`, sort key or `vars` entry
  named `data` is a validation error.

### Languages

`'languages' => ['ru', 'en']` turns one content tree into a multilingual site (section 27).
The first code is the default language: its files carry no language suffix and its URLs carry
no prefix, so a site with a single language stays exactly as it was.

- A translation is a file with the language suffix: `content/blog/hello/title.en.md` next to
  `title.md`, `body.en.md`, `intro.de.txt`. A missing translation falls back to the base file
  silently — a partial translation is normal, and an empty translation file is a value.
- Every directory with at least one translated file gets a mirror under the prefix:
  `/blog/hello/` → `/en/blog/hello/`. The mirror has its own assets copy
  (`/en/blog/hello/cover.jpg`), its own output file (`build/en/blog/hello/index.html`) and
  its own fork key, but the same records: `repeat`, `sort`, `dir.url` and `page.base` work
  per language, and a route serves both — `routes.yaml` does not mention the language.
- A directory without translations gets no mirror (`/en/blog/bye/` does not exist), but its
  parent is mirrored anyway when a child needs it.
- Values of a collection are read from the base field: `/en/tags/php/` exists when at least
  one record that carries `php` in `tags.md` is translated. A value that only exists in a
  translation (`tags.en.md`) gets no page and no slug.
- `site.lang` and `page.lang` are the language codes, so `<html lang="{{ page.lang }}">` needs
  no literal. `page.alternate.ru` and `page.alternate.en` are the links to the same page in
  another language (`""` when that version does not exist) — a switcher and `hreflang`:

```html
<html lang="{{ page.lang }}">
<link rel="alternate" hreflang="ru" href="{{ page.alternate.ru }}">
<link rel="alternate" hreflang="en" href="{{ page.alternate.en }}">
<a href="{{ page.alternate.en }}">English</a>
```

Both need `languages` in the config: without the key, a template that uses them fails the
page instead of writing `lang=""`. A route with `page_file` (`/feed`, `/not-found`) is
written once and has no language versions. Navigation written from the site root adds
`page.lang_prefix`, which is `""` in the default language and `"en/"` in a version, so
`{{ page.base }}{{ page.lang_prefix }}about/` stays inside the current language on every
page (section 27.7).

### Collections by field value

A collection turns one field of every record into pages (`docs/spec.md`, section 26). Declare
it next to `vars`, then give one route to the values:

```yaml
collections:
  tags:
    source: /blog/*          # which directories are the records
    field: tags              # the field that holds the values
  archive:
    source: /blog/*
    field: date
    group: month             # 2026-01, 2025-12: the value is a date period

routes:
  - path: /tags/*            # one wildcard segment per value segment
    collection: tags
    blocks:
      - name: posts
        collection: tags     # the records that carry this tag
        repeat: all
        template: post-item
        sort: date
        order: desc
        wrap: value-list

  - path: /archive/*/*       # a month is two segments
    collection: archive
    blocks:
      - { name: posts, collection: archive, repeat: all, template: post-item, wrap: value-list }
```

Values live in the record, not in the tree: `content/blog/hello/tags.md` holds
`php, fork-join` (a comma or a newline separates values), and the field is not rendered —
`{{ tags|text }}` prints it as written, `{{ tags|links }}` prints the values as links
(`<a href="/tags/php/">PHP</a>, …`). No `content/tags/php/` is created: the value page is
a virtual page whose data directory is the virtual directory of the value. A value index
(`/tags/`) is an ordinary route over a real directory (`content/tags/`) whose items are the
virtual value directories, so `dir.value` and `dir.count` list the tags and their record
counts, while `page.value` gives the value on its own page (`PHP`, `2026-01`). Values are
slugged for URLs (`PHP 8` → `/tags/php-8/`), two values with one slug are an error, and a
record without the field simply has no collection pages. `paginate` pages the records of the
value (`/tags/php/page/2/`); `page_file` is not allowed on a collection route.

`values` declares values that need a page before any record carries them (a menu tag filled
later): such a value joins the index with `dir.count` = 0 and gets one empty page until records
arrive. `values` is not allowed with `group` — a date group exists only through a record.

### Templates

Templates are `.html` files in `templates_dir`, referenced without the extension.
Placeholders: `{{ name }}` inserts a value as HTML, `{{ name|text }}` inserts plain text
(for attributes and inline text), `{{ name|links }}` inserts the values of a collection field
as links to their pages, `\{{` is a literal `{{`. An image field (`cover.jpg`) prints a ready
`<img>` tag with the size of the file, and `{{ cover|text }}` is its URL (section 33). PHP is
never executed. Unknown placeholders and unclosed `{{` are errors.

`{{ include "partials/site-head" }}` renders another template in a child fork of the page,
so layouts and partials produce a real fork tree and `forkCount` counts the work. A partial
sees the page: its fields, `dir.*`, `page.dir.*`, `site.*`, `env.*` and `page.*`, but no
repeater `item.*` — an include has no fields of its own. Names follow the template rules
(no extension, no `..`, no leading `/`), and includes take no filters or arguments.
Includes may nest 16 levels deep; a deeper chain and a cycle fail the page with
`Include depth exceeded (16) at "..."`. Every `.html` template is scanned during schema
validation, so a missing or malformed include fails before the build:
`Unknown include template "partials/site-head" (from "page")`.

Built-in values: `vars` as `site.*`, plus `site.base_path` and `site.assets_url`;
`dir.name|path|url|mtime`, `page.dir.*`, `item.index|first|last`
(inside a repeater only), `page.number|total|prev_url|next_url` (on a paginated route
only), `page.value` (on a collection route only), `dir.value`/`dir.count` (on a virtual
value directory only), `page.base`/`page.index` (the link prefix and the `file`-style file
name), `page.url`
(the absolute canonical URL), `page.lang` and `site.lang` plus `page.alternate.<code>` (with
`languages` in the config), `page.lang_prefix` (the language's URL prefix for navigation),
`data.<path>` (a file of `data_dir`, section 37), `env.NAME` (from the `env` allowlist) and `now` (one value per
build, ISO-8601 UTC, overridden by `--now`). With the default `url_style: absolute` the URLs
are site-root paths, so `{{ dir.url }}` is ready for `href`; `page.index` is empty and
changes nothing. See [Link addressing](#link-addressing) for the other modes.

### Hooks

`'hooks' => ['field_text' => __DIR__ . '/hooks/field-text.php', ...]` adds PHP callbacks to a
build (section 36). Each file returns an anonymous function; the names are `field_text`,
`page_rendered`, `asset`, `after_build`. Hooks are required at the start of every build, before
the schema, the data directory and `--clean`, so a missing or broken hook stops the build
before anything is deleted or written. Each hook receives the build `Logger` as its second
argument.

```php
// hooks/field-text.php — the text of a field before Markdown and fenced divs
use ForkGen\Hook\FieldText;
use ForkGen\Log\Logger;

return static function (FieldText $field, Logger $logger): string {
    return str_replace('{{year}}', '2026', $field->text);
};
```

- `field_text(FieldText $field, Logger $logger): string` changes the text of every field file
  and data file before rendering, fence validation, the collection index and `|links` read
  it. `$field` has `name`, `file`, `format` (`md`, `html`, `txt`), `lang` and `text` after
  normalization.
- `page_rendered(PageResult $page, Logger $logger): void` changes the HTML of a page after its
  fork and before the file is written: `url`, `file` (relative to `output_dir`), `lang` and
  the mutable `html`. A failure fails only that page; a page reused from the cache skips the
  hook.
- `asset(Asset $asset, Logger $logger): void` replaces the copy of every asset — a file of the
  content tree or of `assets_dir` (section 38). `$asset` has `from` (the source), `to` (the
  output path, whose directory already exists), `file` (the output file relative to
  `output_dir`), `kind` (`content` or `assets`) and `lang` (the language code of a language
  copy, `null` otherwise); what ends up in the output is the hook's business: it writes the
  file itself, other bytes, extra files next to it or nothing at all. Without the hook the file
  is copied. A failure is a build error with no rollback.
- `after_build(SiteConfig $config, Logger $logger): void` runs once after the pages, the
  sitemap and the assets, only when no page failed (a build that reuses every page calls it
  too). A failure is a build error with no rollback.
- A hook file is self-contained: it returns a closure with its settings captured by `use` and
  declares no named functions or classes (a rebuild of `serve` requires the file again). Only
  the hook file is hashed: editing `field_text` or `page_rendered` rebuilds the whole site,
  editing `asset` or `after_build` leaves every page reused and the new hook runs on the same
  build.
- `serve` watches the hook files: editing an existing hook works without a restart; adding a
  hook name is a config change and needs one.

### Mockups

A mockup is a whole HTML page in `mockups_dir` whose areas are marked with HTML comments;
`forkgen mockups` copies the bytes between a marker pair into an ordinary block template and
drops the rest of the page (section 29):

```html
<!-- #region hero -->
<section class="hero">
  <h1>{{ title|text }}</h1>
  {{ body }}
</section>
<!-- #endregion hero -->
```

The region `hero` of `mockups/home.html` becomes `templates/home/hero.html`, the template
name `home/hero`. The directory `templates/home/` belongs to the compiler: a file no region
produces stops the run with `Stray file ...` until `--force`, which writes next to it but
never deletes anything. Placeholders are written straight into the mockup — the body is
copied as written, with the indentation it has there — and `{{ include }}` composes regions
instead of nesting them. Mockup names follow the content rules (`home`, `blog-post`); files
starting with `_` or not ending in `.html` are ignored. `--check` compares the templates with
the mockups and exits `1` on a missing, stale or unexpected file, `--dry-run` prints what
would be written, and `build` never reads the mockups: a mockup is a design reference, not a
page layout.

### Link addressing

The model keeps canonical URLs (`/blog/hello/`); the form written into the HTML comes from
`url_style` (`docs/spec.md`, section 22):

| `url_style` | a link to `/about/` built in a template of `/blog/hello/` | use it when |
|---|---|---|
| `absolute` (default) | `/about/` | the site owns the domain root; the HTML is the one of 0.3 |
| `relative` | `../../about/` | `output_dir` may move or be served from a subdirectory |
| `file` | `../../about/index.html` | the output must open from disk, without a server |

`base_path` prefixes the site-root URLs (`/my-site/about/`) for a build deployed below the
domain root; it requires `url_style: absolute`, because a relative link cannot start with
an absolute prefix.

The built-in values follow the mode. `dir.url` and `page.dir.url` are directory URLs and
stay directories (`{{ dir.url }}pic.png` keeps working), while `page.prev_url` and
`page.next_url` are page links and get `index.html` in `file`. `page.index` is `index.html`
in `file` and an empty string otherwise, so `href="{{ page.base }}about/{{ page.index }}"`
and `href="{{ dir.url }}{{ page.index }}"` are valid in all three modes. Partials and
`_shared` content have to build links this way; `site.assets_url` is
`<page.base><name of assets_dir>/`, so `href="{{ site.assets_url }}css/site.css"` works
from any depth. Links written by hand in templates or in Markdown are not rewritten.

Switching `url_style` or `base_path`, or renaming `assets_dir`, changes the HTML of every
page, so those values are part of the incremental content key: the next build renders every
page instead of reusing HTML in the old form.

### SEO files

Three capabilities, no new dependencies (`docs/spec.md`, section 24):

- `page_file` on a route writes its page to that file in the root of `output_dir` instead of
  `<directory>/index.html`, so a 404 page and a feed are pages like any other:

  ```yaml
  - path: /not-found
    page_file: 404.html
    blocks:
      - { name: body, template: page }

  - path: /feed
    page_file: feed.xml
    blocks:
      - name: items
        path: "/blog[]"       # absolute path with a list suffix
        repeat: all
        template: feed-item
        sort: date
        order: desc
        wrap: feed
  ```

  The URL of such a page is the file (`/404.html`), so `page.base`, `page.index` and
  `page.url` stay correct; the name is one lowercase segment (letters, digits, `.`, `-`, `_`),
  and two pages naming the same file are an `Output collision` error.

- `page.url` is the canonical URL of a page: `base_url` from `vars`, `base_path` from the
  config and the page URL. It is always absolute and ignores `url_style`, so one line in a
  layout covers the whole site: `<link rel="canonical" href="{{ page.url }}">`. A site
  without `base_url` fails with `Built-in value "page.url" requires "base_url" in vars.`

- `'sitemap' => true` writes `sitemap.xml` into the root of `output_dir` with every HTML page
  in model order, canonical URL of each. Pagination pages are listed too; pages with
  `page_file` (artifacts, not pages) and pages that failed this build are not. `<lastmod>` is
  deliberately absent: it would come from mtime, and a fresh clone has the mtimes of the
  clone, so the same content would give a different sitemap on every machine.

The demo site uses all three: `/not-found` → `build/404.html`, `/feed` → `build/feed.xml`
(RSS 2.0 over the blog posts) and `build/sitemap.xml` with sixteen URLs. A build without
`sitemap`, `page_file` or `page.url` behaves exactly as in 0.5.

## Incremental builds

With `'incremental' => true` the generator keeps a content key per page in
`<cache_dir>/cache.json`. The key covers:

- the fields of the page directory and of every block source directory, including every
  item of a repeater (`title.md`, fenced divs, ...);
- for a collection page, every record of its value (a new record with this tag rebuilds the
  page, an edit of an unrelated field does not) and, for a page that lists values, the
  records each value holds — so a record joining a tag rebuilds `/tags/`, while editing its
  body rebuilds only the value pages;
- the block templates — `template`, `wrap`, `empty` — with their whole include closure;
- `routes.yaml`: routes, `vars`, sort keys and pagination;
- the hook files of `hooks` (`field_text` and `page_rendered`, by hash) and every file of
  `data_dir` — any template may print `data.<path>`, so every page depends on all of them
  (sections 36.7 and 37.6). `asset` has no line — the HTML of a page never depends on the bytes
  of an asset, so editing it leaves every page reused and the new hook processes the assets
  again (section 38.6) — and `after_build` has none either. The fenced div cache key carries
  the `field_text` hash as well.

The key is a SHA-256 over sorted `path = sha256(content)` lines with paths relative to the
content root, so moving the site does not change it. A page is reused when its key matches
the cache **and** its output file (`index.html`, `404.html`, `feed.xml`, ...) is still in the
output directory: no fork runs, nothing is written, and the report counts the page in
`reused`.

Editing `content/blog/hello/title.md` rebuilds that post and the blog listings that show
its title; editing `templates/partials/site-nav.html` rebuilds every page that includes it.

The same file also keeps the fenced div names of every markdown field (the `divs` section),
keyed by the file path with its size and modification time. Validation is the phase that runs
before any fork, so those names are its cache: an unchanged file is not parsed again. The
section only affects how fast a broken div is reported, never the HTML; an entry is written
after a successful parse only, and every successful build prunes the entries of files that
are gone.

`now`, `dir.mtime` and `page.dir.mtime` produce HTML that no content key can predict, so
pages that render them — or sort a repeater by `dir.mtime` — are always rebuilt and are
listed as `uses now`:

```
$ php bin/forkgen build --log=info
Built 1 of 1 page(s) in 0.003 s (forks: 1, reused: 0).
skipped:
  / (uses now)
```

`--clean` removes the output directory and the cache. A page whose directory is gone loses
its cache entry, but its HTML stays in the output until `--clean` (section 10.4 of the
specification). HTML itself is not stored in the cache, so a deleted output file is rebuilt
instead of being restored.

The cache is local: it is not meant to travel between machines or CI runs. The values of the
variables in the `env` allowlist are part of the key (as hashes, so a token never lands in the
cache), so changing `env.NAME` rebuilds the pages that read it; variables outside the allowlist
never change the key. `--now` does not affect the cache, and `now` never reaches a cached page.

## Development server

```bash
php bin/forkgen serve                 # build, serve on 127.0.0.1:8000, rebuild on change
php bin/forkgen serve --port=8080     # another port, 1-65535
```

`serve` builds the site, starts `php -S 127.0.0.1:8000 -t build` and rebuilds whenever a file
of `content_dir`, `templates_dir`, `assets_dir`, `data_dir` or `routes_file` changes, and when
a hook file of `hooks` changes — a rebuild requires the hook files again, so editing an
existing hook works without a restart (a new hook name is a config change and needs one).
Editing `site/content/blog/hello/title.md` prints the changed path and
`Built 5 of 12 page(s) … (reused: 7)` next to the running server; refresh the browser to see
the result. `Ctrl+C` stops both processes. Config files are not watched: `serve` keeps the
settings of its start, so restart it after editing `site/config.php` or any file of its
`extends` chain.

- The incremental build is forced on even when the config says `"incremental": false`, so the
  cache (`var/cache.json` by default) appears; one edit rebuilds only the pages that read the
  file.
- A failing build does not stop the server: the error is printed and the next change triggers
  another build. Only an unreadable config at start or a busy port ends the process:
  `Port 8000 is already in use; pass another one with --port.`
- `--clean` is not an option of `serve` (exit code `2`) — use `build --clean`.
- `--port` is an integer from 1 to 65535, anything else is a CLI error; the server listens on
  `127.0.0.1` only.
- There is no live reload: refresh the page manually. The request log of the built-in server is
  not printed; it is shown only if the server dies unexpectedly.

The watcher polls the tree every 250 ms (`docs/spec.md`, section 23.2): Windows has no inotify,
and a snapshot of a small site is cheaper than one build. A page whose directory is deleted
keeps its `index.html` until `build --clean`, the same as a plain build.

## Build output and report

```
build/
  index.html
  about/index.html
  blog/index.html
  blog/hello/index.html
  blog/hello/cover.jpg
  static/css/site.css
  404.html            # a page with page_file (section 24.1)
  feed.xml            # a page with page_file built by a repeater
  sitemap.xml         # written when "sitemap" is on (section 24.3)
```

```
Built 1 of 4 page(s) in 0.005 s (forks: 3, reused: 1).
failed /blog/hello/ block #2 "body" (content/blog/hello/body.md): Undefined field "body" ...
failed /blog/bye/ block #1 "post" include "post → partials/site-head → partials/site-nav" (templates/partials/site-nav.html): Unknown placeholder "menu" ...
written:
  / (content)
  /blog/hello/ (content/blog/hello)
skipped:
  /drafts/ (no route)
  /about/ (unchanged)
notices:
  route "/shop/**" matched nothing
```

The records have levels: the summary is `short`, `failed …` is one `error` record per page,
`written:` is `report`, `skipped:` is `info`, `notices:` is `notice`; the default threshold
`report` shows everything except the `skipped:` block, which needs `--log=info`.

A failed page does not stop the build: the report names the page, the block number and
name, the repeater item (`item "/blog/bye"`), the role of a list template (`wrapper` /
`empty`), the include chain down to the failing partial and the source file or directory.
Directories no route matched are listed under `skipped` together with the pages the
incremental build did not render (`unchanged`) or could not cache (`uses now`); non-fatal
schema gaps go under `notices`. The `reused: N` part appears only when `incremental` is on.

Log files are configured in the config and receive an explicit list of levels, not a
threshold; every line of a record carries its own timestamp and level:

```php
'log' => [
    'level' => 'report',
    'files' => ['var/log/build.log' => ['short', 'error']],
],
```

## Project layout

```
bin/forkgen                 CLI entry point
bin/forkgen-gallery         gallery loader CLI entry point (section 34)
src/Console/Application.php build/serve/mockups/help/version, options, exit codes
src/Gallery/                gallery loader: Plan, PlanLoader, GalleryImporter, ImageDriver,
                            GdDriver, ImagickDriver, Exif, RoutesSnippet
src/Config/                 SiteConfig (loading, path and link validation), UrlStyle
src/Schema/                 routes.yaml: SchemaLoader, Schema, Route, BlockDefinition,
                            Collection
src/Content/                SiteTreeLoader, SiteTree, ContentDirectory, CollectionIndex,
                            Page, Markdown, FieldResolver, UrlConverter, CanonicalUrl,
                            Mockup, Data (data_dir values)
src/Hook/                   Hooks (field_text, page_rendered, asset, after_build), HookLoader,
                            FieldText, PageResult, Asset
src/Render/                 TemplateRenderer, TemplateScanner, BlockRenderer, PageRenderer,
                            BlockRenderException, IncludeRenderException
src/Generate/               SiteGenerator (forks, assets, sitemap, cache, --clean),
                            PageFingerprint, BuildCache, BuildReport, Sitemap,
                            MockupCompiler, MockupReport
src/Log/                    LogLevel, Logger (threshold + stderr), LogFile (file sink)
src/Serve/                  DevServer (php -S + rebuild loop), TreeWatcher (polling snapshot)
src/Support/                Path (realpath containment), Transliteration
src/Exceptions/             ForkGenException (base exception)
site/                       demo site: config, routes.yaml, content, templates, static
tests/                      PHPUnit tests and fixture sites (tests/Fixtures)
docs/spec.md                content model, routing schema, collections, links, mockups,
                            dev server, SEO and incremental builds
phpstan.neon.dist           PHPStan level 8 configuration
.php-cs-fixer.dist.php      php-cs-fixer configuration (PER-CS 2.0)
```

## Tests

```bash
composer test   # PHPUnit
composer stan   # PHPStan level 8 over src/
composer cs     # php-cs-fixer, PER-CS 2.0 (dry run)
composer demo   # build the demo site from site/
```

The gallery loader tests use a fake image driver; the tests of the real GD, Imagick and exif
drivers skip themselves when the extension is not loaded.

## Contributing

Issues and pull requests are welcome — see [CONTRIBUTING.md](CONTRIBUTING.md) for the
workflow and [SECURITY.md](SECURITY.md) for vulnerability reports.

## License

MIT — see [LICENSE](LICENSE).
