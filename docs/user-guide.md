# ForkGen — user guide

How to build a static site **without changing any code**: the content model, the routing
schema, templates, configuration and commands. Version 2.1.0. This is a user-facing document;
the full normative specification is [`spec.md`](spec.md) (in Russian).

## 1. What it is and what you need

ForkGen is a static site generator for PHP 8.1+. A `content/` directory tree becomes HTML:
**a directory is a page, a file is a field**. Every page is rendered in its own process
(a fork), so a broken template fails only its own page while the others are still written.
PHP is never executed in templates or content.

Requirements: PHP 8.1+ and Composer. Clone the repository and install the dependencies:

```bash
git clone https://github.com/SergeyAPavlov/forkgen-ssg.git
cd forkgen-ssg
composer install
```

## 2. Commands

```bash
php bin/forkgen build [--config=site/config.php] [--clean] [--no-incremental] [--log=LEVEL]
        [--output-dir=DIR] [--base-path=PATH] [--url-style=STYLE] [--now=ISO-8601]
php bin/forkgen serve [--config=site/config.php] [--port=8000] [--log=LEVEL] [--output-dir=DIR]
        [--url-style=STYLE] [--now=ISO-8601]
php bin/forkgen mockups [--config=site/config.php] [--check] [--dry-run] [--force] [--log=LEVEL]
        [--mockups-dir=DIR]
php bin/forkgen help
php bin/forkgen --version
```

| Command/option | Meaning |
|---|---|
| `build` | build the site into `output_dir` |
| `serve` | dev mode: build, start `php -S`, rebuild when sources change |
| `mockups` | compile block templates from the regions of the mockups (specification, section 29) |
| `--config=PATH` | config file (default `site/config.php`) |
| `--clean` | wipe `output_dir` and the cache before the build (build only) |
| `--no-incremental` | rebuild every page, keeping the cache file for a later build (build only) |
| `--output-dir=DIR` | output directory, overrides `output_dir`, relative to cwd (build and serve) |
| `--base-path=PATH` | URL prefix of the site, overrides `base_path` (build only) |
| `--url-style=STYLE` | `absolute`, `relative` or `file`, overrides `url_style` (build and serve) |
| `--now=VALUE` | freeze "now", ISO-8601, for a reproducible build |
| `--log=LEVEL` | stderr threshold: `debug`, `info`, `report`, `short`, `notice`, `warning`, `error` or `fail`, overrides `log.level` (build, serve and mockups) |
| `--port=N` | dev-server port, 1–65535, default 8000 (serve only) |
| `--mockups-dir=DIR` | mockups directory instead of `mockups_dir`, relative to cwd (mockups only) |
| `--check` | compare `templates_dir` with the mockups, write nothing (mockups only) |
| `--dry-run` | print the plan, write nothing (mockups only) |
| `--force` | write next to files no region produces (mockups only) |

All output of `build`, `serve` and `mockups` — the report and the errors — goes to stderr;
stdout carries only `help` and `--version`. The report is a set of records with levels
(section 14): an error is a record with the `forkgen: ` prefix. Exit codes: `0` — everything
built, `1` — config/schema/build error (and mockup drift for `mockups --check`), `2` — CLI
error (unknown command or option, an invalid `--now`/`--port`/`--log`, an unconfigured mockups
directory).

The overrides replace the config keys of the same name before the config is validated, so the
usual rules apply to them: a combination the config would reject (`--base-path` together with
`url_style: relative`) is a config error, exit code `1`, while a malformed value is a CLI error,
exit code `2`. The set is closed — there is no generic `--set` — and `--output-dir` is relative
to the current directory, not to the config file.

## 3. A minimal site

Tree:

```
site/
  config.php
  routes.yaml
  content/
    title.md
  templates/
    page.html
```

`site/config.php`:

```php
<?php

return [
    'content_dir'   => __DIR__ . '/content',
    'templates_dir' => __DIR__ . '/templates',
    'output_dir'    => dirname(__DIR__) . '/build',
];
```

`site/routes.yaml`:

```yaml
routes:
  - path: /
    blocks:
      - { name: body, template: page }
```

`site/content/title.md`:

```markdown
# Hello
```

`site/templates/page.html`:

```html
<!doctype html>
<h1>{{ title|text }}</h1>
{{ body }}
```

Run:

```bash
php bin/forkgen build --config=site/config.php
```

The result is `build/index.html` with `<h1>Hello</h1>`. A `content/` directory without a route
is not built; if no directory matches any route, the build fails with code 1.

## 4. Configuration `site/config.php`

The file returns an array. Relative paths are resolved against the directory of the config.

| Key | Req. | Meaning |
|---|---|---|
| `extends` | no | parent config file in the same directory: a file name, not a path |
| `content_dir` | yes | root of the content tree |
| `templates_dir` | yes | directory of block templates |
| `output_dir` | yes | build directory (created) |
| `routes_file` | no | schema file; defaults to `routes.yaml` next to the config |
| `assets_dir` | no | static directory; copied to `<output>/<basename>/` |
| `env` | no | names of environment variables available as `env.NAME` |
| `incremental` | no | reuse unchanged pages; strict `bool`, default `false` |
| `cache_dir` | no | key cache directory; defaults to `var` next to the config |
| `base_path` | no | URL prefix for a build below the domain root; default `/` |
| `url_style` | no | link form: `absolute` (default), `relative`, `file` |
| `sitemap` | no | write `<output>/sitemap.xml`; strict `bool`, default `false` |
| `languages` | no | language codes; non-empty list, first is the default language |
| `mockups_dir` | no | mockups directory of the `mockups` command; the build never reads it |
| `log` | no | logging: stderr threshold `level` (default `report`) and files `files` (path => list of levels), section 14 |
| `data_dir` | no | directory of data files: `data.<path>` (section 18) |
| `hooks` | no | map of hook name => `.php` file: `field_text`, `page_rendered`, `asset`, `after_build` (section 19) |

Example (from the demo):

```php
return [
    'content_dir'   => __DIR__ . '/content',
    'templates_dir' => __DIR__ . '/templates',
    'output_dir'    => dirname(__DIR__) . '/build',
    'assets_dir'    => __DIR__ . '/static',
    'incremental'   => true,
    'sitemap'       => true,
    'languages'     => ['ru'],
];
```

The file can be split with `extends`: the key names a parent file **in the same directory** and
the keys of the child win key by key, so a preview build can reuse the shared settings:

```php
// site/config.php — a draft build on top of config.common.php
return [
    'extends'    => 'config.common.php',
    'output_dir' => dirname(__DIR__) . '/build-preview',
];
```

The same keys can live in `config.yaml` or `config.yml`: the extension picks the format, the
keys and the messages are identical, and paths are relative to the file either way, so `__DIR__`
is not needed. A chain may mix the formats, because the extension decides how a file is read:

```yaml
# site/config.yaml
content_dir: content
templates_dir: templates
output_dir: ../build
incremental: true
```

Rules and invariants:

- An unknown key is an error (`Unknown config key "…"`).
- The extension picks the format: `.php` returns an array, `.yaml`/`.yml` is read strictly
  (YAML 1.2 booleans: `yes` and `on` stay strings and fail the boolean checks); another
  extension is an error (`Site config "<file>" must be a .php, .yaml or .yml file.`).
- `extends` is a file name in the config directory (`sub/base.php` and `base.txt` are errors);
  chains of any length are allowed and a cycle is an error. The parent is loaded first and the
  child replaces its keys one by one: lists such as `env` and `languages` are replaced as a
  whole, not appended.
- `content_dir` and `templates_dir` must exist; `output_dir` and `cache_dir` are created.
- `output_dir` must not sit inside the sources, sources must not sit inside `output_dir`,
  sources must not contain each other, and `cache_dir` must not overlap `output_dir` or the
  sources.
- `base_path` is normalized to `/my-site/`; segments are lowercase Latin letters, digits, `-`,
  `_`, `.`, `~`; `..`, `//`, `\` are errors. `base_path` requires `url_style: absolute`.
- The `assets_dir` name is a URL segment (same rules), otherwise the `site.assets_url` link
  would disagree with the directory name.
- `languages` are codes like `^[a-z]{2,8}(-[a-z0-9]{1,8})*$` (`en`, `pt-br`); `EN`, `en_US`,
  an empty list and duplicates are errors.
- `incremental` and `sitemap` must be real booleans (`"yes"` is an error).
- `mockups_dir` is a path like the other directories; its existence is not checked when the
  config is loaded (`build` never reads the mockups), but it must not sit inside
  `output_dir`, `content_dir`, `templates_dir` or `assets_dir`, nor contain them.
- `log` is a map of `level` (one of the level names, default `report`) and `files` (a map of
  path => non-empty list of levels). A child config replaces the whole `log` block. A log file
  must not be inside `output_dir`; unknown keys and unknown levels are errors. Log files from
  the config are appended to and their directories are created.
- `data_dir` must exist, joins the location invariants and is protected from `--clean` like
  `assets_dir`; its files are described in section 18.
- `hooks` is a map of hook name => path of a `.php` file, resolved against the config
  directory; a child config replaces the whole map. A hook file must not be inside `output_dir`;
  the file itself is loaded at the start of a build, so a missing file or a file that returns
  no function is a build error (section 19).

## 5. Content model

### 5.1 A directory is a page, a file is a field

`content/blog/hello/` is the page `/blog/hello/`. The page's fields are the files in that
directory:

| Extension | Role |
|---|---|
| `.md` | field: Markdown (CommonMark + GFM: tables, `~~strikethrough~~`, autolinks) |
| `.html` | field: markup as is, byte for byte |
| `.txt` | field: plain text, paragraphs in `<p>`, escaping `& < > "` |
| `.jpg`, `.jpeg`, `.png`, `.gif`, `.webp` | field: image (section 5.6) **and** an asset |
| anything else | asset: copied to the output with the same relative path |

The base name of a file is the field name: `content/about/title.md` → field `title`. A field
is looked up only in its own directory, without recursion. `title.md`, `title.html` and
`title.txt` at once is a `Duplicate field` error.

### 5.2 Fenced divs

Inside a `.md` field you can name a block that becomes a field of its own:

```markdown
# Heading

::: note
Note text.
:::
```

`{{ note }}` returns the contents without the wrapper; `{{ body }}` returns the whole document
where the div stays `<div class="note">…</div>`. An unclosed or nested div, `:::` without a
name, a duplicate name — all fail validation before the build.

### 5.3 Names

One rule for every directory and file: lowercase Latin letters, digits, `-`, `_`; file names
additionally allow `.` as the extension separator. A name starts with a lowercase letter or
`_`: a digit, `-` or `.` cannot be first (`frame-01`, not `01`; the base name of a file is the
field name, and a field name starts with a letter). Uppercase letters, Cyrillic (and any other
non-Latin letters), spaces and `# ? % & " ' < > | \ * :` are errors with a suggested fix
(`Invalid name "content/Blog": uppercase is not allowed, use "blog".`). Case and alphabet are
checked, not normalized — otherwise the URL would disagree with the directory name. A Cyrillic
directory gets a transliterated suggestion such as `"content/kontakty"` and is rejected until
renamed.

### 5.4 Service directories (`_`)

A directory or file whose name starts with `_` is a service entry: it is never routed, never
listed in `skipped`, and never copied. A block may point at it explicitly via `path`
(`/_shared`, `/_shared[]`) — handy for shared content and drafts.

### 5.5 Assets

Every content file other than `md`/`html`/`txt` is copied to the output with the same path
(`content/blog/hello/cover.jpg` → `build/blog/hello/cover.jpg`). Hidden files and directories
(starting with `.`) are ignored. A graphic file whose base name is a field name is also a
field — see section 5.6. The `asset` hook (section 19) replaces this copy, for the files of
the content tree and for the files of `assets_dir` alike.

### 5.6 Image fields

A graphic file whose base name is a field name is a field of its directory **and** an asset
(specification, section 33):

| Form | Result |
|---|---|
| `{{ cover }}` | `<img src="URL" width="W" height="H" alt="ALT" loading="lazy" decoding="async">` |
| `{{ cover\|text }}` | `URL` — for attributes, `<title>` and a hand-written tag |

- `{{ cover }}` prints a ready `<img>` tag with the real width and height of the file (read by
  `getimagesize()`, no GD needed), so the browser reserves the place and the page does not jump
  while the picture loads. The attribute order is fixed: `src`, `width`, `height`, `alt`,
  `loading`, `decoding`; `loading="lazy"` and `decoding="async"` keep a picture below the first
  screen from delaying the page. A hero picture that must load eagerly is written by hand:
  `<img src="{{ cover|text }}" width="1680" height="945" alt="Cover">`.
- `ALT` is the plain text of the field `cover-alt`, otherwise of the field `alt`, otherwise an
  empty string: the generator invents no descriptions, and an empty `alt` is a decorative
  picture. A text field is `md`, `html` or `txt`, or a fenced div of that name; the language
  rules apply (`alt.de.md`, `cover-alt.de.md`), tags are stripped, runs of spaces and line
  breaks become one space, and `& < > "` are escaped. A picture named `cover-alt.jpg` is a
  picture field of its own, not a description. `{{ alt|text }}` prints the same text in a
  caption — see the gallery recipes in section 16.
- `{{ cover|text }}` is the URL of the file: `<img src="{{ cover|text }}" alt="Cover">`. The
  address is converted from the page like `dir.url` (`url_style`, `base_path` and the language
  prefix of a version all work), and a file URL never gets `index.html`.
- Only a field name (§5.3) makes a picture a field: `cover.de.jpg`, `my.photo.png`, `page.png`
  and `logo.svg` stay plain assets, and two files with one field name (`cover.jpg` next to
  `cover.md` or `cover.png`) are a `Duplicate field` error.
- There are no translations of an image: `cover.de.jpg` is an asset; in a language version the
  same file is copied under the prefix and the tag points at that copy.
- A broken picture is an error of the page whose template prints it
  (`Image "content/…/cover.jpg" is not a readable image file.`); a directory is loaded without
  reading binary files, so a broken picture no template prints fails nothing.
- `|links` needs a value field: on an image it is an error
  (`Field "cover" is an image: the filter "links" needs a value field.`), and a collection
  cannot take an image field as its `field`.

## 6. The `site/routes.yaml` schema

The schema decides which directories become pages and which blocks a page is made of.

```yaml
vars:
  title: ForkGen demo
  base_url: https://example.test
  author:
    name: Sergey          # nesting flattens with dots: site.author.name

routes:
  - path: /
    blocks:
      - { name: hero, template: page }
```

### 6.1 `vars`

An optional map. Leaves are `string`, `int`, `bool`, `float`; lists and `null` are errors.
Nested maps flatten with dots and become `site.*` (see §7). The names `base_path` and
`assets_url` are reserved by built-in values.

### 6.2 A route record

| Key | Type | Req. | Meaning |
|---|---|---|---|
| `path` | string | yes | directory path pattern |
| `paginate` | map | no | `per_page: N` — pagination of the route's list |
| `page_file` | string | no | file name in the output root instead of `<directory>/index.html` |
| `blocks` | list | yes | non-empty list of blocks |

### 6.3 `path` patterns

Absolute, with a leading `/`; a trailing `/` is normalized away. `*` is exactly one segment,
`**` is zero or more segments, only as the last segment.

| Pattern | Matches | Does not match |
|---|---|---|
| `/` | `/` | `/about` |
| `/about` | `/about` | `/about/team` |
| `/blog/*` | `/blog/hello` | `/blog`, `/blog/a/b` |
| `/blog/**` | `/blog`, `/blog/hello`, `/blog/a/b` | `/`, `/about` |

The first matching route in list order wins — put the more specific pattern first. There are
no captures: matched segments are not passed into the template (use `dir.*` instead).

### 6.4 Blocks

| Key | Meaning |
|---|---|
| `name` | block name (unique in the route; the field name when there is no `template`) |
| `path` | source directory; defaults to the page directory |
| `template` | block template; without it the block is one field `name` |
| `repeat` | `all`, `range[x:y]` or `page`; only together with `[]` |
| `sort` | field or `dir.*` to sort items by |
| `order` | `asc` (default) / `desc` |
| `wrap` | list wrapper template |
| `empty` | template for an empty list |
| `separator` | separator between items, default `"\n"` |
| `where` | `{ field: <field> }`: keeps only the items with a non-empty field (§15) |
| `children` | submenu rendered under every item: a repeater of its own, allowed at any depth (§15.1) |

`path` forms: `rel`, `../rel`, `/abs`, any with a `[]` suffix (the direct subdirectories).
`..` is collapsed, escaping the content root is an error. `template` is a name without an
extension, the file `<templates_dir>/<name>.html`; a typo is a schema error before the build.

A repeater block example:

```yaml
- name: posts
  path: "[]"           # quotes are required: "[]" is a string
  repeat: all
  sort: date
  order: desc
  template: post-item
  wrap: post-list
  empty: post-list-empty
  separator: "\n"
```

## 7. Templates and built-in values

### 7.1 Format and placeholders

A text file `<templates_dir>/<name>.html`; PHP is never executed. Rendering is placeholder
substitution, the rest of the text is copied byte for byte.

| Form | Result |
|---|---|
| `{{ name }}` | value as is (HTML) |
| `{{ name\|text }}` | plain text: tags stripped, entities decoded, `& < > "` escaped |
| `{{ name\|links }}` | the values of a value field as links to their pages (section 9.1) |
| `\{{` | a literal `{{` (for JS templates inside a page) |

Spaces inside the braces are allowed (`{{title}}` = `{{ title }}`). `|text` is required for
attributes (`href`, `alt`, `datetime`) and `<title>`. There are three filters: none (HTML),
`|text` (plain text) and `|links` (links, section 9.1); a filter takes no arguments, so
`{{ a|raw }}`, `{{ tags|links(tags) }}`, `{{ tags|links|text }}`, `{{ }}`, `{{ a b }}` are
errors. There are no conditions, loops or expressions
in templates. An unknown name is an error listing what is available. Partials are included
via `{{ include "partials/site-head" }}` (rendered in a child fork of the page); an include has
no fields of its own and takes no arguments, includes nest up to 16 levels, and a cycle or a
missing template fails the page — every `.html` template is scanned during validation, so a
broken include is reported before the build.

### 7.2 Built-in values (a closed set)

| Value | Example | Meaning |
|---|---|---|
| `site.<path>` | `site.title`, `site.author.name` | `vars` leaves, nesting via dots |
| `site.base_path` | `/my-site/` | the config prefix |
| `site.assets_url` | `../../static/` | the `assets_dir` as a link; error without it |
| `site.lang` | `ru` | default language (needs `languages`) |
| `dir.name` | `hello` | directory name (empty at the content root) |
| `dir.path` | `/blog/hello` | directory path without a trailing `/` |
| `dir.url` | `/blog/hello/` | directory URL with a trailing `/`, form per `url_style` |
| `dir.mtime` | `2026-12-10T09:15:00Z` | directory modification time, ISO-8601 UTC |
| `item.index` | `3` | 1-based item number (repeater only) |
| `item.first` | `true` | first item (repeater only) |
| `item.last` | `false` | last item (repeater only) |
| `page.dir.*` | `/blog/` | same, for the page directory, in any context |
| `page.number` | `2` | pagination page number (only with `paginate`) |
| `page.total` | `3` | total pagination pages |
| `page.prev_url` | `/blog/` | previous page link; empty on the first |
| `page.next_url` | `/blog/page/3/` | next page link; empty on the last |
| `page.base` | `../../` | prefix from the page to the site root |
| `page.index` | `index.html` | file name in `file` mode, empty otherwise |
| `page.url` | `https://…` | absolute canonical URL (needs `base_url`) |
| `page.value` | `PHP` | collection value (collection page only) |
| `dir.value` | `PHP` | value of an item on the `/tags/` index |
| `dir.count` | `2` | record count of a value; number of direct subdirectories of any other directory (§16) |
| `page.lang` | `en` | page language (needs `languages`) |
| `page.lang_prefix` | `en/` | language URL prefix: `""` or `"<lang>/"` |
| `page.alternate.<code>` | `/en/blog/` | link to the same page in language `<code>` |
| `env.<NAME>` | `production` | environment variable from the `env` allowlist |
| `block.<name>` | `<nav>…</nav>` | HTML of a site block from `blocks` in routes.yaml (§15) |
| `data.<path>` | `<p>…</p>` | HTML of a data file from `data_dir`: `faq.md` is `data.faq` (§18) |
| `now` | `2026-12-10T12:34:56Z` | build moment, one value per build |

Times are always ISO-8601 UTC. `now` is one per build and overridden by `--now=…`. `site.*`
and `env.*` values are inserted as HTML — use `|text` in attributes.

### 7.3 Contexts

| Template | Directory for fields | Additionally |
|---|---|---|
| block | block directory (page or `path`) | — |
| repeater item | item directory | `item.index`, `item.first`, `item.last` |
| wrapper (`wrap`) | page directory | `items`, `count` |
| empty list (`empty`) | page directory | `count` = 0 |

`page.dir.*` is available in every context and always points at the page.

A repeater with the `children` key renders a submenu under every item: the item template gets
`{{ children }}` (ready HTML, like `items` of a wrapper), and in the wrapper, the empty
template and the includes of that submenu the directory of fields is the directory of the
item, not of the page (§15.1), while the item template of the submenu reads the sub-item.

### 7.4 Mockups

A mockup is a whole HTML page `<mockups_dir>/<name>.html` whose areas are marked with
comments; `php bin/forkgen mockups` cuts it into ordinary templates and drops everything
outside the regions (specification, section 29):

```html
<!-- #region hero -->
<section class="hero">
  <h1>{{ title|text }}</h1>
</section>
<!-- #endregion hero -->
```

- The region `hero` of `mockups/home.html` becomes `templates/home/hero.html` with the
  template name `home/hero`; a region called `index` means nothing special.
- The body is copied as written: markers go away with their line, indentation, empty lines
  and `{{ placeholders }}` stay, so the template is never edited by hand. `\r\n` is written
  as `\n`.
- A marker takes a whole line; spaces inside the comment are optional. A region name is
  lowercase letters, digits, `-`, `_`, starting with a letter; a marker without a name, a
  mismatched `#endregion`, an unclosed or a nested region fails the mockup, and the message
  names the line. Composition replaces nesting: `{{ include }}`.
- Files starting with `_` and files that are not `.html` are ignored; subdirectories are not
  read.
- The directory `templates/<name>/` belongs to the compiler: a foreign file there stops the
  run, `--force` writes next to it and never deletes anything.
- `--check` is the correspondence mode for CI and pre-commit: it checks the markup, the
  template bytes, unexpected files and the placeholder syntax; any difference is exit code
  `1`. `--dry-run` prints the plan and exits `0` whenever the mockups parse.
- `build` never reads the mockups: a compiled template is visible to the next build at once,
  and `--clean` leaves the mockups alone.


## 8. Repeaters

A block with `path: "[]"` and `repeat` walks the direct subdirectories of its source
directory.

- `repeat: all` — all items.
- `repeat: range[x:y]` — a slice, 1-based inclusive indices; `x > y` is empty, out-of-bounds
  is clamped.
- `repeat: page` — the items of the current pagination page (needs `paginate` on the route).

The operation order is fixed: **collect items → `where` filter → sort → range/page slice →
render**. `sort`
is a field or `dir.*`, default `dir.name`; `order` is `asc`/`desc`. Numbers compare
numerically, strings compare naturally without case (`post-2` < `post-10`), ties fall back to
`dir.name`. A missing sort key is a page error.

`wrap` receives the already-joined `items` and `count`; an empty list renders `empty` (or an
empty string without it); `separator` is inserted only between items. There are no nested
repeaters: an item template contains no blocks of its own — the only list inside an item is
the submenu declared by the `children` key of the block (§15.1).

## 9. Collections (tags and archives)

A collection turns one field of every record into pages. Declare it next to `vars`:

```yaml
collections:
  tags:
    source: /blog/*     # which directories are the records
    field: tags         # the field holding the values (comma or newline)
  archive:
    source: /blog/*
    field: date
    group: month        # 2026-01, 2025-12 (without group — plain values)
```

Values live in the content (`content/blog/hello/tags.md` → `php, fork-join`), no directories
are created for them — the pages are virtual. A value route names the collection:

```yaml
- path: /tags/*
  collection: tags
  blocks:
    - name: posts
      collection: tags     # the records of this value
      repeat: all
      template: post-item
      sort: date
      order: desc
      wrap: value-list
```

The value index (`/tags/`) is an ordinary route over the real `content/tags/` directory whose
items are the virtual value directories (`dir.value`, `dir.count`). On a value page
`page.value` gives the value itself. Values are slugged for URLs (`PHP 8` → `/tags/php-8/`,
`Депутаты` → `/tags/deputaty/`); Cyrillic is transliterated, a slug collision is an error.
`page_file` is not allowed on a collection route.

`values` on the collection declares values that get a page before a record carries them (a menu
tag filled later): the value joins the index with `dir.count` = 0 and has one empty page.
`values` is not allowed with `group`.

### 9.1 Links by a field value (`|links`)

A record can print its values as links to the pages of their collection — the third filter of a
placeholder. In the header of a record page:

```html
<p class="tags">{{ tags|links }}</p>
```

and in the card of a list (`post-item`, inside a repeater):

```html
<a class="card" href="{{ dir.url }}{{ page.index }}">
  <h2>{{ title|text }}</h2>
  <span class="tags">{{ tags|links }}</span>
</a>
```

The output is `<a href="/tags/php/">PHP</a>, <a href="/tags/fork-join/">fork-join</a>`: one
`<a href>` per value, `, ` between them, the value in the spelling of the first record of the
collection, and the address built like `dir.url` (`url_style`, `base_path`, the language prefix
of the page) from the page address, not from the card — every card of `/tags/php/page/2/` gets
the same prefix, and in the default absolute style the same `/tags/…/` link. If the collection
has no record with the value yet, the value
stays plain text; a field of separators only prints nothing.

- The collection is found by the field name: exactly one collection must have `field: tags`,
  it must have a value route (`/tags/*`) and no `group`. Otherwise the page fails with a
  message naming the field and the collections; there are no arguments, `|links(tags)` is an
  invalid placeholder.
- `|links` works on a field only: `page.value`, `dir.url`, `site.title`, `now` and the `items`
  of a wrapper are refused with `The filter "links" is not available for built-in value "…".`
- `|text` stays the filter for attributes and inline text: `|links` inserts `<a href>`, so it
  cannot go into `href`, `alt` or `<title>`.
- `|links` does not build the link to the index `/tags/`: that is an ordinary template link
  (`{{ page.base }}tags/{{ page.index }}`), and on a value page the value is already
  `page.value`.
- The page key covers the composition of the collection, so a record that joins a value
  rebuilds the pages that printed it as text ([`spec.md`](spec.md), section 30.6).

## 10. Language versions

`'languages' => ['ru', 'en']` turns the site multilingual. The first code is the default
language: its files carry no suffix (`title.md`) and its URLs carry no prefix (`/blog/`). A
translation is a file with the language suffix: `content/about/title.en.md` next to
`title.md`. A missing translation silently falls back to the base file (a partial translation
is legal).

Every directory with at least one file of a language gets a mirror under the prefix:
`/blog/hello/` → `/en/blog/hello/` (with its own `index.html`, assets and fork key). Parents
are mirrored automatically. Routes never mention the language: `/blog` serves both `/blog/`
and `/en/blog/`.

In the template:

```html
<html lang="{{ page.lang }}">
<link rel="alternate" hreflang="ru" href="{{ page.alternate.ru }}">
<link rel="alternate" hreflang="en" href="{{ page.alternate.en }}">
<a href="{{ page.alternate.en }}">English</a>
```

`site.lang` is the default language, `page.lang` is the page language,
`page.alternate.<code>` is the link to the same page in another language (`""` when that
version does not exist). In-language navigation is via `page.lang_prefix` (`""` or `"en/"`):
`{{ page.base }}{{ page.lang_prefix }}about/` stays in the current language on every page.

## 11. SEO files

- **`page_file`** — a page in a file of the output root instead of `<directory>/index.html`:
  `page_file: 404.html`, `page_file: feed.xml`. The name is one segment (lowercase letters,
  digits, `.`, `-`, `_`), incompatible with `paginate` and collections.
- **`page.url`** — the absolute canonical URL of a page (`base_url` + `base_path` + address);
  requires `base_url` in `vars`. Used in `<link rel="canonical">`.
- **`'sitemap' => true`** — writes `<output>/sitemap.xml` with every HTML page in model order
  (pages with `page_file` and failed pages are not included; `<lastmod>` is deliberately
  absent).
- **`og:image`** — the absolute URL of a picture for social previews is the site variable
  `base_url` plus the URL of an image field:
  `<meta property="og:image" content="{{ site.base_url }}{{ cover|text }}">`. `{{ cover|text }}`
  follows `url_style` (§12), so the line is right with the default `absolute` style and a
  `base_path`, and wrong in `relative` and `file` (those modes are for local preview). A page
  without the field cannot print the line — templates have no conditions — so put it into the
  template of a page that has a cover (a record or an album, §16); `og:url` is `{{ page.url }}`.

## 12. Link addressing

The model keeps canonical URLs; the form written into the HTML comes from `url_style`:

| `url_style` | a link to `/about/` built in `/blog/hello/` | use it when |
|---|---|---|
| `absolute` (default) | `/about/` | the site owns the domain root |
| `relative` | `../../about/` | `output_dir` may move or be served from a subdirectory |
| `file` | `../../about/index.html` | the output opens from disk, without a server |

`base_path` prefixes site-root links (`/my-site/about/`) for a build deployed below the domain
root; it requires `url_style: absolute`. The built-in values follow the mode:
`dir.url`/`page.dir.url` stay directory URLs (`{{ dir.url }}pic.png` works everywhere),
`page.prev_url`/`page.next_url` are already ready for `href`, and `page.base` + `page.index`
build a link to any page: `{{ page.base }}about/{{ page.index }}`. `site.assets_url` is
`<page.base><assets_dir name>/`, so `{{ site.assets_url }}css/site.css` works from any depth.
Hand-written links are not rewritten.

## 13. Incremental builds and the dev server

`'incremental' => true` keeps a per-page key in `<cache_dir>/cache.json` (SHA-256 over the
content of fields, templates with their include closure, `routes.yaml` and the `env`-allowlist
values). If the key matches and `index.html` is in place, the page is not rendered — the
report shows `reused: N`. Pages that read `now`/`dir.mtime` are never cached (`uses now`).
A site block with `children` adds the fields and the templates of every submenu level to the
key of every page (§15.1). Every file of `data_dir` and the `field_text` and `page_rendered`
hook files enter the key of every page as well (§18, §19); `asset` and `after_build` do not, so
editing them leaves every page reused while the new hooks process the assets and run on the
same build. `--clean` wipes both the output and the cache.

`forkgen serve` builds incrementally, starts `php -S 127.0.0.1:<port> -t <output_dir>` and
rebuilds when a source changes (polling every 250 ms): a content file, `data_dir`, a hook file.
A hook file is loaded again on every rebuild, so editing an existing hook works without a
restart; adding a hook name is a config change. There is no live reload — refresh the page
manually. A failing build is printed and the server keeps running.

## 14. The report and errors

```
Built 1 of 4 page(s) in 0.005 s (forks: 3, reused: 1).
failed /blog/hello/ block #2 "body" (content/blog/hello/body.md): Undefined field "body" ...
written:
  / (content)
  /blog/hello/ (content/blog/hello)
skipped:
  /drafts/ (no route)
  /about/ (unchanged)
notices:
  route "/shop/**" matched nothing
```

Records have levels, from the least to the most important: `debug`, `info`, `report`, `short`,
`notice`, `warning`, `error`, `fail`. A record is shown when its level is the threshold or a
more important one; the threshold is `report` unless `log.level` or `--log=LEVEL` says
otherwise. So the default build shows the summary (`short`), the failed pages (`error`), the
`written:` block (`report`) and the notices (`notice`). The `skipped:` block is `info`, so a
rebuild that reused every page prints one line and needs `--log=info` for the list:

```
$ php bin/forkgen build --log=info
Built 0 of 18 page(s) in 0.086 s (forks: 0, reused: 18).
skipped:
  / (unchanged)
  ...
```

`--log=short` leaves the summary line and the errors, `--log=debug` adds the records of the run
(`options: …`, `config: read …`, `page /blog/hello/: unchanged, reused`, `write …`,
`include …`), `--log=fail` leaves only a crash. The threshold never changes the exit code: a
failed build returns `1` even when `--log=fail` hid its error.

Errors are records of level `error` and start with `forkgen: ` in stderr: `failed …` is one
record per page, and every difference of `mockups --check` is an `error` record of its own.
`warning` records are rare failures that do not stop the work (a log file that cannot be
opened, a broken or foreign cache, a stray template kept by `--force`); `fail` is an unhandled
exception or a fatal error of PHP.

Log files come from the config and are appended to between runs:

```php
'log' => [
    'level' => 'report',
    'files' => [
        'var/log/build.log' => ['short', 'error'],
        'var/log/debug.log' => ['debug'],
    ],
],
```

A file receives exactly the levels it lists — a list, not a threshold. Every line carries its
own `YYYY-MM-DD HH:MM:SS [level] ` prefix, so `grep '\[error\]' var/log/build.log` finds any
line of a multi-line block, not only its header. The directories of the files are created; a
file that cannot be opened is a `warning` on stderr and the build goes on.

Validation collects **all** errors and prints them before the build (code 1); render errors
belong to the page — it goes into `failed`, the others are written (code 1). `skipped` lists
the reasons (`no route`, `unchanged`, `uses now`), `notices` are non-fatal. The full message
catalog is section 12.3 of the spec.

## 15. Site blocks and the menu

A site block is a named block of the top-level `blocks` map of `routes.yaml`. It renders
once per page **before** the blocks of the route, and a template inserts the ready HTML as
`{{ block.<name> }}` (the value works in any template, `include`, wrapper and repeater item).

```yaml
blocks:
  menu:
    path: "/[]"              # directories of the content root ("" is the page directory)
    repeat: all
    where: { field: menu }   # only directories with a non-empty "menu" field
    template: menu-item
    wrap: site-menu
    separator: "\n"

routes:
  - path: /**
    blocks:
      - { name: hero, template: page }
```

```html
<!-- templates/menu-item.html: the menu field is the label, dir.url is the link -->
<a href="{{ dir.url }}{{ page.index }}">{{ menu|text }}</a>
```

```html
<!-- templates/partials/site-nav.html: insert the block -->
{{ block.menu }}
```

- `blocks` is a map "name => block record" of section 6.4 without `name` and `collection`;
  `repeat: page` is unavailable (a site block has no route). The name may not be reserved;
  `block` is reserved now too.
- `where: { field: <field> }` filters the list: an item stays when its directory has the
  field (the file `menu.md`/`menu.en.md` or a fenced div) and its plain text is not empty.
  A directory without the field is skipped silently; virtual collection directories have no
  fields and are skipped too. The filter runs before `sort` and `range`.
- `path: "/"` is the content root, `path: ""` is the page directory: `path: "/[]"` lists
  the root directories from any page, a block without `path` is a shared header/footer.
- A block sees only the blocks defined **above** it; a forward or self reference is an error.
- Listing collection values without a filter: `path: "/tags[]"` with `{{ dir.url }}`,
  `{{ dir.value|text }}` and `{{ dir.count }}` in the item template — see section 9.
- Cache: editing the `menu` field rebuilds the whole site (the menu is on every page),
  editing `title.md` of a menu directory rebuilds only the page of that title.
  `sort: dir.mtime` in a site repeater makes pages uncacheable.

### 15.1 Nested menus (`children`)

A menu of groups is the same site block with the key `children`: a submenu rendered under
every item and handed to the item template as `{{ children }}`. The submenu is a repeater of
its own and may have `children` again — the depth of the menu is the depth of this nesting.

```yaml
blocks:
  menu:
    path: "/_menu[]"          # the service tree: no pages are built from "_" directories
    repeat: all
    where: { field: menu }    # an item is a directory with the "menu" field (its label)
    sort: order
    template: menu-item       # {{ children }}
    separator: "\n"
    children:
      template: menu-link     # a sub-item: usually prints {{ children }} of its own level
      where: { field: menu }
      sort: order
      wrap: menu-group        # a non-empty submenu: a group with items
      empty: menu-empty       # an empty submenu: one link with the fields of the item
      separator: "\n"
```

```html
<!-- templates/menu-item.html: the item itself only prints its submenu -->
{{ children }}

<!-- templates/menu-group.html: wrap of the submenu; menu is the field of the item -->
<details class="nav-group"><summary>{{ menu|text }}</summary><ul>{{ items }}</ul></details>

<!-- templates/menu-empty.html: empty of the submenu; href and menu are fields of the item -->
<a class="site-nav__single" href="{{ href|text }}">{{ menu|text }}</a>

<!-- templates/menu-link.html: template of the submenu; href and menu are fields of the sub-item -->
<li><a href="{{ href|text }}">{{ menu|text }}</a></li>
```

The content is a service directory `content/_menu/`: an item is a directory with `menu.md`
(the label), `order.md` (the position) and, when the item is a link, `href.md` (the URL from
the site root, which need not lie inside the menu tree). A sub-item of a group is a directory
inside the directory of the group.

- `children` takes the keys of a site block: `path`, `repeat`, `sort`, `order`, `template`,
  `wrap`, `empty`, `separator`, `where` and `children` again. `name`, `collection` and
  `repeat: page` are schema errors; `children.template` is required, as is `template` of the
  block itself. Diagnostics name the block the author wrote and prefix the options of the
  submenu with `children.` (`children.sort`, `invalid children.order`).
- The base of a submenu is the directory of the item: without `path` it lists the direct
  subdirectories of the item, and `children.path` (ending in `[]`, as any list) moves the
  base below the item. `repeat` is `all` by default; `range[x:y]` is allowed.
- The directory of fields of the wrapper and the empty template of a submenu is the
  directory of the **item** (`{{ menu }}`, `{{ href }}`), while the item template of the
  submenu reads the **sub-item**; `include` inside those templates sees the item as well.
- A group and a link are told apart by data, not by conditions: an empty submenu renders
  `empty` (one link), a non-empty one renders `wrap` (a group with `items`). A group heading
  needs `menu.md` only: its item template prints `{{ children }}` and never reads `href`. A
  node that is both a link and a group puts its link markup in `wrap` — and then it needs
  `href.md` as well. A directory without `menu.md` is skipped by `where` (a draft item);
  `tests/Fixtures/menu` is a three-level menu of this kind.
- Cache: editing `menu.md` of a sub-item rebuilds the whole site, as does editing any menu
  template; a subdirectory without the `menu` field changes no page key.
- The engine does not highlight the active item: `aria-current` and opening the group of the
  current page by `location.pathname` are a few lines of the site's own JS.

## 16. Galleries

ForkGen has no gallery engine: an album is a directory, a frame is a subdirectory, a picture
is an image field (§5.6) and a list of frames is a repeater. Two recipes cover the usual
cases; `tests/Fixtures/gallery` is a working site with both of them.

Frame directories follow the name rule of §5.3: `frame-01`, `frame-02`; `01` is not a valid
name (a name starts with a letter or `_`).

### 16.1 A gallery of a record (A1)

Frames are the direct subdirectories of the record directory:

```
content/blog/hello/
  title.md
  body.md
  frame-01/
    cover.jpg
    alt.md
  frame-02/
    cover.jpg
    alt.md
```

`cover.jpg` is the image field of the frame (§5.6), `alt.md` is its description: `{{ cover }}`
takes it as `alt="…"` (the field `cover-alt`, otherwise `alt`, §5.6), and `{{ alt|text }}`
prints the same text in the caption. A frame can carry more picture fields (`thumb.jpg`) and
text fields.

```yaml
- path: /blog/*
  blocks:
    - { name: post, template: post }
    - name: photos
      path: "[]"
      repeat: all
      sort: dir.name
      template: photo-item
      wrap: photo-list
      empty: photo-list-empty
      separator: "\n"
```

```html
<!-- templates/photo-item.html -->
<figure>{{ cover }}<figcaption>{{ alt|text }}</figcaption></figure>
```

```html
<!-- templates/photo-list.html -->
<div class="gallery">{{ items }}</div>
```

```html
<!-- templates/photo-list-empty.html -->
<p class="gallery-empty">No photos</p>
```

The output of `/blog/hello/`:

```html
<div class="gallery"><figure><img src="/blog/hello/frame-01/cover.png" width="2" height="3" alt="First frame" loading="lazy" decoding="async"><figcaption>First frame</figcaption></figure>
…
</div>
```

- `{{ alt|text }}` is an ordinary field read: a frame without `alt.md` fails its page
  (`Undefined field "alt" …`). If captions are optional, leave the `<figcaption>` out of the
  item template — the `alt` attribute of the tag is empty then.
- `{{ dir.count }}` on the record page is the number of frames (§7.2), so a "12 photos" line
  next to the gallery is `{{ dir.count }}` in the record template.
- Frames are not pages while the record route has one segment (`/blog/*`). A route
  `/blog/**` would turn `frame-01` into a page of its own — keep the record route narrow.
- Any other subdirectory of the record would be an item too; service directories (`_drafts`)
  and hidden ones are never listed (§5.4). When the record has other subdirectories, keep the
  frames in a container: `blog/hello/photos/frame-01/…` with `path: "photos[]"` — the same
  item template, only the list source changes.
- Language versions (§10): a directory gets a mirror only where it has a translated file.
  `/de/blog/hello/` exists when the record has a German file, and its gallery lists only
  frames that have a German file of their own (`frame-01/alt.de.md`): a frame with `alt.md`
  only is not mirrored and is absent in the German version. Translate the caption together
  with the frame.

### 16.2 Albums (A2)

An album is a directory with a cover and the same frame subdirectories; an index page lists
the albums, and a site block shows a teaser:

```
content/gallery/
  title.md
  body.md
  eda/
    title.md
    date.txt
    cover.jpg
    cover-alt.md
    frame-01/…
    frame-02/…
  sea/
    title.md
    date.txt
    cover.jpg
    frame-01/…
```

```yaml
vars:
  title: Gallery
  base_url: https://example.test

blocks:
  gallery-teaser:
    path: "/gallery[]"
    repeat: range[1:3]
    where: { field: cover }
    sort: date
    order: desc
    template: album-card
    wrap: album-list
    separator: "\n"

routes:
  - path: /gallery
    blocks:
      - { name: body, template: gallery }
      - name: albums
        path: "[]"
        repeat: all
        where: { field: cover }
        sort: date
        order: desc
        template: album-card
        wrap: album-list
        empty: album-list-empty
        separator: "\n"

  - path: /gallery/*
    blocks:
      - { name: album, template: album-page }
      - name: photos
        path: "[]"
        repeat: all
        sort: dir.name
        template: photo-item
        wrap: photo-list
        empty: photo-list-empty
        separator: "\n"
```

```html
<!-- templates/album-card.html -->
<a class="album" href="{{ dir.url }}{{ page.index }}">
  <h2>{{ title|text }}</h2>
  <span class="count">{{ dir.count }}</span>
</a>
```

```html
<!-- templates/album-list.html -->
<div class="albums">{{ items }}</div>
```

```html
<!-- templates/album-page.html: the album has title.md, date.txt and cover.jpg -->
<article class="album">
  <h1>{{ title|text }}</h1>
  <time datetime="{{ date|text }}">{{ date|text }}</time>
  {{ cover }}
</article>
```

- `{{ dir.count }}` in an album card is the number of direct subdirectories of the album —
  its frames (§7.2), so the card prints "12". In the card `dir.*` is the album directory and
  `page.index` closes the link for `url_style: file` (§12).
- The cover description is `cover-alt.md` (one album: `alt.md` would work too): `{{ cover }}`
  takes `alt` from `cover-alt`, otherwise `alt`, otherwise stays empty (§5.6).
- `where: { field: cover }` keeps only directories that have a cover field; it does not check
  `date`. `sort: date` needs a `date` field in every album, otherwise the page fails with
  `Undefined sort key "date" for item "/gallery/…".` (`date.txt` holds the date, §8).
- The teaser is a site block (§15): `{{ block.gallery-teaser }}` in any template shows the
  first three albums by date; `repeat: range[1:3]` slices after the filter and the sort.
- The index route `/gallery` is an exact path, `/gallery/*` serves the albums; the frame
  directories are in neither, so they stay non-pages. An album without frames prints the
  `empty` template (`photo-list-empty`), an index without albums — `album-list-empty`.
- In a language version the list shows only mirrored albums and frames (§10 and §16.1).

### 16.3 Social tags and the loader

The social `og:image` of a page with a cover is assembled from `site.base_url` and
`{{ cover|text }}` — the recipe and its limits are in section 11. `og:url` is `{{ page.url }}`.

Pictures, thumbnails and EXIF dates are prepared before the build: `bin/forkgen-gallery`
(section 17, specification section 34) resizes the source photos, makes the frame directories
and the fields of both recipes above, so the guide's layout is what the loader writes.

## 17. The gallery loader (`forkgen-gallery`)

Pictures are prepared before the build by a separate command, `bin/forkgen-gallery`
(specification, section 34): it resizes photos, makes thumbnails, writes the fields,
descriptions and dates and lays the files out as one of the gallery recipes of section 16.
The build needs no PHP extension; the loader needs `exif` and one of `gd` or `imagick`:

```bash
php bin/forkgen-gallery --version
php bin/forkgen-gallery help
php bin/forkgen-gallery exif D:/photos/IMG_0001.jpg   # tags to write a plan
php bin/forkgen-gallery check site/import/eda.yaml    # validate, print the files, write nothing
php bin/forkgen-gallery import site/import/eda.yaml   # import into the content tree
```

The output (the summary, the files, the `routes.yaml` block, the tags of `exif`) goes to
stdout; errors go to stderr as `forkgen-gallery: …`. Exit codes: `0` — done, `1` — plan or
import error, `2` — CLI error.

### 17.1 A plan

A plan is a YAML file next to the site (`site/import/eda.yaml`); paths are counted from the
plan file. An album of the recipe 16.2:

```yaml
source: D:/Фото/Эда-2026
target: ../content/gallery/eda
layout: album
order: exif
skip: '^\.|thumb'
parse: '^(?<date>\d{4}-\d{2}-\d{2})_(?<slug>[^.]+)$'
image:
  name: cover
  resize: { max_width: 1600, max_height: 1600, quality: 82 }
  format: jpg
  background: '#ffffff'
thumbs:
  - { name: thumb, size: 480, quality: 80 }
fields:
  - { name: date, from: 'exif.DateTimeOriginal', format: date }
  - { name: caption, from: sidecar }
alt: sidecar
album:
  cover: first
  cover_resize: { max_width: 800, quality: 82 }
  title: Эда
  date: min
```

- `layout`: `album` — cover, `title.md`, `date.txt` and frames; `frames` — only frames of a
  record (16.1); `fields` — files right in the target, as fields of the target page (§5.6).
- `order`: `name` (natural), `mtime`, `exif` (the date of shooting).
- `skip` — regex of file names to leave out; `parse` — regex with named groups of the base
  name, so a field can take a group (`from: name.slug`) and a name template can use `{slug}`
  (plus `{n}` and `{n:02}` for the frame number).
- `image`: output name (`cover`), `resize` box without upscaling, `format: jpg` or `keep`
  (keeps the source format), `background` for a JPEG from a transparent picture.
- `thumbs`: small copies, each is a field of the frame (`thumb.jpg`, so `{{ thumb }}` in the
  template prints `<img …>` as well).
- `fields`: `from` is `exif.<Tag>`, `name.<group>`, `sidecar` (`<name>.md` or `<name>.txt`
  next to the picture) or a literal; `format: date` writes `YYYY-MM-DD`, so `sort: date`
  works.
- `alt: sidecar` writes `alt.md` of the frame from the sidecar, when there is one; a literal
  writes it always.
- `album`: `cover` is the frame number or `first`; `cover_resize` makes the album cover
  smaller than the frames; `title` becomes `title.md` (default: the target directory name);
  `date: min` or `max` writes `date.txt` from the field `date`.

### 17.2 What it writes and how it behaves

- Frames are directories `frame-01`, `frame-02`, … in the order after `skip` and the sort —
  a name starts with a letter (§5.3), so the number goes after `frame-`.
- `--dry-run` (and `check`) validate the whole plan, read the sources through the driver and
  print the files, writing nothing at all.
- A target directory that is not empty is refused (`Target directory "…" is not empty.`);
  `--force` overwrites the files of the plan and never deletes anything. Nothing is written
  outside the target.
- The same driver gives the same bytes on a repeated import (GD and Imagick encoders differ,
  so commit the result of one driver).
- Without the `exif` extension a plan without EXIF fields still works (orientation is
  ignored); `order: exif`, `from: exif.Tag` and the `exif` command need the extension.
- After the import the printed `routes.yaml:` block is the snippet for the layout — copy it
  into the schema, or take it from section 16.
- `fields` layout is the case without subdirectories: the files are fields of the target
  page, so its template uses `{{ cover }}`, `{{ thumb }}`, `{{ caption }}`.

### 17.3 Limits

The loader keeps one plan to one target directory, reads the top level of the source only
and knows the raster formats of section 5.6 (`jpg`, `jpeg`, `png`, `gif`, `webp`). It is an
import tool, not a part of `build`: `forkgen build` never runs it.

## 18. Data files (`data_dir`)

Shared values that belong to no page (a footer FAQ, navigation labels, a legal text) live in
`data_dir`:

```php
'data_dir' => __DIR__ . '/data',
```

A file becomes a built-in value `data.<path>`: the name is the path without the extension,
the segments joined with dots.

```
site/data/faq.md           → {{ data.faq }}
site/data/nav/label.txt    → {{ data.nav.label }}
site/data/legal/terms.html → {{ data.legal.terms }}
```

- Formats are the field formats: `.md` is Markdown with GFM, `.html` is inserted as it is,
  `.txt` becomes paragraphs. `{{ data.faq }}` inserts HTML, `{{ data.faq|text }}` strips the
  tags; `|links` is refused for a data value.
- `data.*` works in any template, partial, wrapper and empty state — no `path` is needed.
- Names are validated like field names, segment by segment (lowercase letters, digits, `-`,
  `_`, starting with a letter); `_` and `.` entries are skipped; another extension, a bad name
  or two files with one name (`.md` and `.html`) fail validation with one message per file.
- There are no per-language data translations: `data.*` is the same in every language version.
- `data` is a reserved name since 2.0: a field file or fenced div `data`, a route block or site
  block named `data`, `where.field: data`, `sort: data` and a `vars` entry `data` are
  validation errors.
- Every file of `data_dir` is part of the incremental key of every page, so editing a data file
  rebuilds the whole site. `forkgen serve` watches the directory.
- A data file passes the `field_text` hook (section 19) before it is rendered.

## 19. Build hooks (`hooks`)

Four points where your own PHP changes what the build produces:

```php
'hooks' => [
    'field_text'    => __DIR__ . '/hooks/field-text.php',
    'page_rendered' => __DIR__ . '/hooks/page-rendered.php',
    'asset'         => __DIR__ . '/hooks/asset.php',
    'after_build'   => __DIR__ . '/hooks/after-build.php',
],
```

Each file returns an anonymous function and receives the build `Logger` as its second argument.
The files are loaded at the start of every build, before the schema, `data_dir` and `--clean`:
a missing or broken hook stops the build before anything is deleted or written.

- `field_text(ForkGen\Hook\FieldText $field, ForkGen\Log\Logger $logger): string` — the text of
  a field file (or data file) after normalization and before rendering, the fence check, the
  collection index and `|links` read it. `$field` has `name`, `file` (the path diagnostics
  show), `format` (`md`, `html`, `txt`), `lang` (a translation code or `null`) and `text`.
- `page_rendered(ForkGen\Hook\PageResult $page, ForkGen\Log\Logger $logger): void` — the HTML of
  a page after its fork and before the file is written. `$page` has `url`, `file` (relative to
  `output_dir`), `lang` and the mutable `html`: `$page->html = str_replace(…, $page->html);`.
- `asset(ForkGen\Hook\Asset $asset, ForkGen\Log\Logger $logger): void` — every asset instead of
  the plain copy: a file next to a page (a cover, a gallery photo) and a file of `assets_dir`.
  `$asset` has `from` (the absolute path of the source), `to` (the absolute path of the output
  file, whose directory already exists), `file` (the output file relative to `output_dir`),
  `kind` (`content` or `assets`) and `lang` (the code of a language copy of the content tree,
  `null` for the base copy and for `assets_dir`). What ends up in the output is yours: write
  `$asset->to` yourself, write other bytes, write extra files next to it or write nothing and
  skip the asset. The collision with a page (`Output collision: "…" is already written by a
  page.`) is checked before the hook is called, so `$asset->to` never belongs to a page.
- `after_build(ForkGen\Config\SiteConfig $config, ForkGen\Log\Logger $logger): void` — once, after
  the pages, the sitemap and the assets, only when no page failed. A build that reuses every
  page calls it too. A failure is a build error (exit code 1) and nothing is rolled back.

Example — a year placeholder in every text field and data file:

```php
// hooks/field-text.php
use ForkGen\Hook\FieldText;
use ForkGen\Log\Logger;

return static function (FieldText $field, Logger $logger): string {
    return str_replace('{{year}}', '2026', $field->text);
};
```

Example — a style sheet of `assets_dir` loses its comments and line breaks, a source map is
not published at all, every other asset is copied as it is:

```php
// hooks/asset.php
use ForkGen\Hook\Asset;
use ForkGen\Log\Logger;

return static function (Asset $asset, Logger $logger): void {
    if (str_ends_with($asset->file, '.map')) {
        return;
    }

    if ($asset->kind === Asset::ASSETS && str_ends_with($asset->file, '.css')) {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($asset->from));
        file_put_contents($asset->to, trim((string) preg_replace('/\s*\R\s*/', ' ', $css)));

        return;
    }

    copy($asset->from, $asset->to);
};
```

Rules and limits:

- A hook file is self-contained: it returns a closure with its settings captured by `use` and
  declares no named functions or classes (`serve` loads it again on every rebuild). Only the
  hook file is hashed: editing `field_text` or `page_rendered` rebuilds the whole site; editing
  `asset` or `after_build` leaves every page reused, while the new hooks process the assets and
  run on the same build; a helper file included by a hook needs `--clean` or a touch of the hook
  file.
- A `field_text` failure stops validation for `.md` files, collection values and data files,
  and fails only the page for `.html` and `.txt` fields. A `page_rendered` failure fails only
  that page. An `asset` or `after_build` failure fails the build (`Hook "asset" failed for
  "static/css/site.css": …`, exit code 1) and nothing is rolled back: the pages, the cache and
  the assets already written stay where they are.
- Hooks are loaded from the config on start: `forkgen serve` watches the hook files and reloads
  them per rebuild, but adding a hook name (or removing one) needs a restart.
- There are no hooks for directories or computed fields.
