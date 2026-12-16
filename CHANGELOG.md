# Changelog

All notable changes to ForkGen are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.1.0] - 2026-12-16

### Added

- The `asset` hook (`docs/spec.md`, section 38): the config key `hooks` accepts a fourth name,
  `asset`, for a PHP file that returns `asset(Asset $asset, Logger $logger): void`. The hook
  replaces the copy of sections 10.2 and 10.3 — every file of the content tree (image fields
  included) and every file of `assets_dir` — and decides what the output file becomes: the same
  bytes, other bytes, several files next to it or nothing at all. `$asset` carries `from` (the
  source), `to` (the output path), `file` (relative to `output_dir`), `kind`
  (`Asset::CONTENT` or `Asset::ASSETS`) and `lang` (the language of a mirror copy); the
  directory of `to` is created and the collision with a page is checked before the hook is
  called. Without the hook the file is copied as before. A failure is a build error
  (`Hook "asset" failed for "<file>": <message>`, exit code 1) with no rollback, and an unknown
  hook name now lists four names in `known`. The hook has no fingerprint line: editing it leaves
  every page `reused` while the assets are processed again on every build; `serve` watches the
  hook file and reprocesses the assets on rebuild.
- The `hooks` fixture (`tests/Fixtures/hooks`) gains an `asset` hook that minifies a style sheet
  and copies the content picture as it is, keeping the recipe of section 38 in tests.

## [2.0.0] - 2026-12-16

### Added

- Build hooks (`docs/spec.md`, section 36): the config key `hooks` maps `field_text`,
  `page_rendered` and `after_build` to `.php` files that return an anonymous function. Every
  hook receives the build `Logger`; the file is required in a static closure of its own at the
  start of a build, before the schema, the data directory and `--clean`, so a missing or broken
  hook stops the build before anything is deleted or written. `serve` watches the hook files:
  editing an existing hook rebuilds the site without a restart; a new hook name is a change of
  the config and needs one.
- `field_text(FieldText $field, Logger $logger): string` changes the text of a field before it
  is rendered: the hook gets the name, the path diagnostics show, the format, the language of a
  translation and the text after normalization, and its result is what the renderer, the fence
  validation, the collection index and the `|links` filter read. A data file of `data_dir`
  passes the same hook with `name: data.<path>`.
- `page_rendered(PageResult $page, Logger $logger): void` changes the HTML of a page after its
  fork returned and before the file is written: `url`, `file` (relative to `output_dir`),
  `lang` and the mutable `html`; a failure is a failure of that page, and a page reused from
  the cache skips the hook.
- `after_build(SiteConfig $config, Logger $logger): void` runs once after the pages, the
  sitemap and the assets, is skipped when a page failed and runs on every rebuild that reuses
  every page; a failure is a build error (exit code 1) with no rollback.
- Data files outside the content tree (`docs/spec.md`, section 37): the optional config key
  `data_dir` turns `.md`, `.html` and `.txt` files into the built-in values `data.<path>`
  (`faq.md` → `data.faq`, `nav/label.txt` → `data.nav.label`), rendered by the rules of the
  field formats and usable in any template; `|text` strips their tags and `|links` refuses
  them. A name is the path without its extension, its segments validated by the field-name
  rules; `_` and `.` entries are skipped, and a bad format, a bad name or two files with one
  name (`.md` and `.html`) are validation errors collected in one pass. The directory is
  watched by `serve`; there are no per-language data translations in this release.
- The `hooks` fixture (`tests/Fixtures/hooks`) with all three hooks and a data directory keeps
  the recipes of sections 36 and 37 in tests.

### Changed

- The incremental fingerprint is version 12 (section 19.3): the hashes of the `field_text` and
  `page_rendered` hook files enter every page as `hook <name> <sha|->`, every data file enters
  as `data <name> <sha256>`, and the div cache key carries the `field_text` hash
  (`body.md hook <sha256>`). Editing a hook or a data file rebuilds the whole site; editing
  `after_build` leaves every page reused and runs the new hook.
- `Application::watchedPaths()` watches `data_dir` and the hook files of the config.
- **Breaking:** `data` is a reserved name (sections 6.1 and 37.5): a content field or fenced
  div `data`, a route block or site block named `data`, `where.field: data`, `sort: data` and a
  `vars` entry `data` are validation errors now. A site with such names must rename them;
  without `data_dir` and with `hooks` unset everything else builds as before.

## [1.9.0] - 2026-12-16

### Added

- Nested menus (`docs/spec.md`, section 35): a repeater takes the key `children` — a submenu
  rendered below every item and handed to the item template as `{{ children }}` (ready HTML,
  like `{{ items }}` of a wrapper; `|text` strips its tags, `|links` refuses it). The submenu is
  a repeater of its own with the keys of a site block (`path`, `repeat`, `sort`, `order`,
  `template`, `wrap`, `empty`, `separator`, `where`), allowed in a site block and in a route
  block and nesting recursively; `name`, `collection` and `repeat: page` are unavailable and
  `children.template` is required (as is `template` of the block itself). Its base is the
  directory of the item — `children.path` with `[]` moves it below the item — and its page
  directory is the item: `wrap` and `empty` read the fields of the item (`{{ menu }}`,
  `{{ href }}`), the item template of the submenu reads the sub-item, and an `include` sees the
  item. Schema diagnostics keep the name of the block the author wrote and name the options
  `children.<key>`; a failure of a submenu is reported under the outer block.
- A group and a link are told apart by data, not by conditions: an empty submenu renders
  `empty` (one link with the fields of the item), a non-empty one renders `wrap` (a group with
  `items`). The recipe "item template `{{ children }}`, submenu `empty: menu-link`, `wrap:
  menu-group`" builds a nested navigation of any declared depth; `tests/Fixtures/menu` is a
  three-level menu over the service tree `content/_menu/` (`menu.md` label, `href.md` link,
  `order.md` position).

### Changed

- The incremental fingerprint is version 11 (section 19.3): the `children` submenus add the
  candidate directories of every level and their templates to the material of every page,
  recursively; `sort: dir.mtime` on any level makes a page uncacheable, and the `children`
  placeholder of an item template is not a field of the item.
- Spec §5.1, §5.5, §7.3, §12.3, §19.3 and §32 describe the new key; the demo site stays flat.

## [1.8.0] - 2026-12-16

### Added

- Image fields (`docs/spec.md`, section 33) print `<img src width height alt loading="lazy"
  decoding="async">`: the attribute order is fixed (`src`, `width`, `height`, `alt`,
  `loading`, `decoding`), a picture below the first screen does not delay the page, and a
  hero picture that must load eagerly is written by hand from `{{ cover|text }}` (section
  33.3).
- `alt` of an image field comes from the text field `cover-alt`, otherwise `alt`, otherwise
  stays empty: tags are stripped, entities decoded, runs of spaces and line breaks become one
  space, `& < > "` are escaped; the language rules apply (`alt.de.md`, `cover-alt.de.md`) and
  a fenced div of that name counts too. `cover-alt.jpg` is a picture field of its own, not a
  description; `{{ alt|text }}` in a caption is the same field.
- `dir.count` of an ordinary directory is the number of its direct subdirectories (files,
  `_` and `.` entries are not counted; a language version counts only subdirectories with a
  version of their own); a virtual value directory still counts the records of its value
  (sections 8 and 26.6). An album card can print the number of frames.
- Gallery recipes (`docs/user-guide.md`, section 16, both languages): a gallery of a record
  (frames as direct subdirectories `frame-01`, `frame-02`, …) and albums with an index and a
  site-block teaser; `og:image` is assembled from `site.base_url` and `{{ cover|text }}`
  (section 11). `tests/Fixtures/gallery` and `SiteBuildTest` keep the recipes in step with
  the engine.
- Gallery loader `bin/forkgen-gallery` (`docs/spec.md`, section 34, `src/Gallery/`): commands
  `import <plan.yaml> [--dry-run] [--force] [--driver=auto|gd|imagick]`, `check <plan.yaml>`,
  `exif <file>`, `help`, `--version`. A YAML plan says `source`, `target`, `layout` (`album`,
  `frames`, `fields`), `order` (`name`, `mtime`, `exif`), `skip`, `parse` (named groups), the
  image (`name`, `resize`, `format: jpg|keep`, `background`), `thumbs`, `fields`
  (`exif.Tag`, `name.group`, `sidecar`, literal; `format: date`), `alt` and the album cover,
  title and date. Drivers GD and Imagick sit behind `ImageDriver`, apply the EXIF orientation
  and strip metadata; everything is validated before the first byte is written, a non-empty
  target is refused without `--force`, a dry run writes nothing and the same driver renders
  the same bytes. The loader needs `ext-exif` and one of `ext-gd`/`ext-imagick`
  (`suggest` in `composer.json`); the build still needs no extension.
- User guide section 17 in both languages describes the loader.

### Changed

- The incremental fingerprint is version 10 (section 19.3): a site block whose item template
  prints an image field hashes the text fields `<name>-alt` and `alt` of its items, and a
  page whose templates print `dir.count` or `page.dir.count` adds a `children <path> <names>`
  line per directory it reads, so an empty subdirectory rebuilds a page that counts it while
  other pages keep their key.
- `ContentDirectory` carries the names of its subdirectories (`$children`), `SiteTreeLoader`
  fills them and `LanguageMirror` keeps only the subdirectories that have a mirror;
  `TemplateScanner::usesDirectoryCount()` recognises `dir.count`/`page.dir.count`.
- Section 3.1 of the spec states the rule the code always enforced: a name starts with a
  lowercase Latin letter or `_` (a digit, `-` or `.` cannot be first), so gallery frames are
  `frame-01`; the user guide (section 5.3) says the same.
- Spec §8, §19.3, §26.6, §33.3, §33.7, §6.3 and §7.2 are updated for the new tag, the `alt`
  chain and `dir.count`; the user guide sections 5.6, 7.2 and 11 and the README describe them.

## [1.7.0] - 2026-12-16

### Added

- Image fields (`docs/spec.md`, section 33): a graphic file whose base name is a field name
  (`cover.jpg`, `photo.png`, `pic.gif`, `shot.webp`, `cover.jpeg`) is a field of its directory
  **and** an asset. `{{ cover }}` prints `<img src="/blog/hello/cover.jpg" width="W" height="H"
  alt="">` with the size of the file itself (read by `getimagesize()`, no GD needed), so the
  page does not jump while the picture loads; `{{ cover|text }}` is the URL of the file for
  attributes, `<title>` and hand-written `alt` (`<img src="{{ cover|text }}" alt="Cover">`).
  The URL is converted from the page address like `dir.url` (`url_style`, `base_path` and the
  language prefix all work, a file URL never gets `index.html`), and the field of a repeater
  item keeps the address of the page. The file stays in `assets` and is copied next to the page
  (and under the language prefix of a mirror).
- Image field rules: only a field name of section 6.1 makes a picture a field — `cover.de.jpg`,
  `my.photo.png`, `page.png` and `logo.svg` stay plain assets, a service directory keeps its
  graphics as assets (it is never copied), and `cover.jpg` next to `cover.md` or `cover.png` is
  `Duplicate field "cover"`. There are no translations of an image: `cover.de.jpg` is an asset.
  A broken picture is an error of the page whose template prints it (`Image "<file>" is not a
  readable image file.`), not of the tree: a directory is loaded without reading binary files.
- The collection index rejects an image field that a collection names as its `field`
  (`Collection "tags": field "cover" in "blog/a/cover.jpg" is an image, not a value field.`),
  and `|links` refuses an image (`Field "cover" is an image: the filter "links" needs a value
  field.`).

### Changed

- The incremental fingerprint (version 9) covers image fields: a graphic file is a field of its
  directory, so its hash enters the page material as a `content <path> <sha256>` line and a
  replacement of the picture rebuilds the pages that read the directory; the `links` lines of
  section 30.6 skip images. `FieldFile` gains `IMAGE_FORMATS` and `isImage()`.
- The demo site is unchanged: `cover.jpg` of `blog/hello` is now the field `cover`, but no demo
  template prints it, and the output stays byte for byte the same.

## [1.6.0] - 2026-12-16

### Added

- The `|links` filter of placeholders (`docs/spec.md`, section 30): `{{ tags|links }}` prints
  the values of a value field as links to the pages of their collection —
  `<a href="/tags/php/">PHP</a>, <a href="/tags/fork-join/">fork-join</a>`. Exactly one
  collection must name the field as its `field`, it must have a value route and must not group
  dates; values are split by the one parser of `CollectionIndex::names()` (the same as
  `/tags/`), the name is the spelling of the first record of the value, the address follows
  `url_style`, `base_path` and the language prefix of the page (it is converted from the page
  address, not from the card), and a value the index does not know stays plain text. `|links`
  works on fields only and takes no arguments: `{{ tags|links(tags) }}`, `{{ tags|links:tags }}`
  and `{{ tags|links|text }}` are invalid placeholders, built-in values (`page.value`,
  `dir.url`, `site.title`, `now`) and `items`/`count` of a wrapper are refused. The messages
  name the field and the collections (no collection, two collections, no route, `group`). The
  demo site does not use the filter and its output is byte for byte unchanged.
- `CollectionIndex::has()` (whether a collection has a value that the index knows) and the
  public `CollectionIndex::names()` (the one parser of a value field, shared with `|links`).

### Changed

- The incremental fingerprint (version 8) covers the collection composition behind `|links`:
  every value printed with the filter adds a `links <collection> <slug> in` line (or
  `links <collection> <value> out` when the index has no such value), so a record that joins a
  value rebuilds the pages that printed it as text, while a page whose values were in the index
  all along keeps its key. The field names are read from the templates of the page (route
  blocks, `wrap`/`empty`, includes and site blocks), as for the other material.
- Placeholder parsing returns the filter (`TemplateScanner::FILTER_NONE`, `FILTER_TEXT`,
  `FILTER_LINKS`) instead of a plain-text flag; the renderer dispatches on it, `FieldResolver`
  gains `links()` and takes the collection index from `SiteGenerator` (`null` makes the filter
  fail instead of printing unchecked links), and the mockup check keeps using the same parser.
- `docs/user-guide.md` and `docs/user-guide.ru.md` describe the filter (section 9.1) and the
  three placeholder forms (section 7.1); the developer guides name `links()` and the fingerprint
  lines.

## [1.5.0] - 2026-12-15

### Added

- Site blocks (`docs/spec.md`, section 32): the optional top-level `blocks` map of
  `routes.yaml` defines named blocks that render once per page before the blocks of the route
  and are inserted as `{{ block.<name> }}` in every template, `include`, wrapper and repeater
  item. A site block takes the block keys without `name` (the map key is the name) and
  `collection`; `repeat: page` is rejected because a site block has no route. A block sees
  only the blocks defined above it.
- The `where` filter of repeaters (`where: { field: <field> }`): an item stays in the list
  only when its directory has the field in the language of the page with a non-empty plain
  text (a fenced div counts as a field). The filter runs before `sort` and `range`, so a
  skipped directory takes no slot; virtual directories of a collection have no fields and are
  skipped too. `where` works in route blocks as well.
- `block.<name>` built-in value; `block` joins the reserved names (`site`, `dir`, `env`,
  `now`, `item`, `page`).
- `path: "/"` addresses the content root, distinct from `""` (the page directory), so a site
  block with `path: "/[]"` lists the root directories from any page.
- The demo site builds its navigation from `menu.md` fields of `about`, `blog` and `tags`
  through the `menu` site block; the nav partial is now one `{{ block.menu }}` line.

### Changed

- The incremental fingerprint (version 7) covers site blocks: their templates and the fields
  they can read (`where.field`, the sort key, the fields named by the item template, or the
  block's field) of every candidate directory, so editing `menu.md` rebuilds the whole site
  while editing `title.md` of a menu directory rebuilds only the page of that title.
- The schema debug record names the site blocks: `schema: N route(s), M collection(s), K site
  block(s) from "<routes.yaml>"`.

## [1.4.0] - 2026-12-15

### Added

- Logging levels (`docs/spec.md`, section 31): eight levels `debug`, `info`, `report`,
  `short`, `notice`, `warning`, `error`, `fail` (`src/Log/LogLevel.php`), one `Logger` with a
  threshold and the `--log=LEVEL` option of `build`/`serve`/`mockups`, and log files from the
  config key `log` (`level` — the stderr threshold, default `report`; `files` — path => list
  of levels), appended between runs with `YYYY-MM-DD HH:MM:SS [level] ` on every line. A record
  is one level plus one or more lines and is never cut by the threshold: a report block is
  printed whole or not at all. An unreadable or foreign cache, a stray template kept by
  `--force`, a log file that cannot be opened and a temporary server log that cannot be
  removed are `warning` records; an unhandled exception or a fatal error is `fail`.
- The build report adds the `written:` block (`  <page> (<source>)` per written page) and the
  mockup report adds `created:`/`updated:`/`unchanged:` blocks; `warnings:` is renamed
  `notices:`.
- Debug records of the run (config files and `extends`, options, schema, tree walk, cache
  decision and fork key of every page, written files and copied assets, include chains, mockup
  parsing); fingerprint hashes are not printed.
- PHPUnit test of the documentation links (`tests/Docs/MarkdownLinksTest.php`): every relative
  link and anchor of a tracked `*.md` file is checked against the exact file name case.

### Changed

- All output of `build`, `serve` and `mockups` — reports and errors — goes to stderr; stdout
  carries only `help` and `--version`.
- The default threshold `report` hides the `skipped:` block of an incremental rebuild: a
  rebuild without changes prints one summary line, `--log=info` adds the `(unchanged)` lines,
  `--log=debug` the records of the run. `failed …` and the differences of `mockups --check` are
  one `error` record each and keep the `forkgen: ` prefix. The threshold never changes an exit
  code.

## [1.2.0] - 2026-12-12

First public release.

### Added

- Mockup compiler (`docs/spec.md`, section 29): `forkgen mockups` cuts the marked regions of
  `mockups/<name>.html` into `templates/<name>/<region>.html`; `--check` fails on drift,
  `--dry-run` prints the plan and `--force` overwrites foreign files in a mockup directory.
- PHPStan level 8 (`composer stan`), php-cs-fixer with PER-CS 2.0 (`composer cs`), GitHub
  Actions CI, `CONTRIBUTING.md`, `SECURITY.md`, issue and pull request templates,
  `CHANGELOG.md`, `.editorconfig`, `.gitattributes`.

## [1.1.0] - 2026-12-12

### Added

- Config chain (`docs/spec.md`, sections 2, 13 and 28): `extends` links files of one directory
  (`array_replace`, a cycle is an error) and a YAML config (`config.yaml`/`config.yml`) with
  the same keys and checks.
- One-run CLI overrides: `--output-dir`, `--base-path`, `--url-style` and `--no-incremental`.

### Changed

- `composer.lock` resolves against the lowest supported PHP (`config.platform.php = "8.1.0"`).

## [1.0.0] - 2026-12-12

Stable release: the content model, routing schema, templates, link addressing, dev server,
SEO files and build cache are complete (sections 1–27).

## [0.9.1] - 2026-12-12

### Added

- `page.lang_prefix` for navigation inside a language version.

## [0.9.0] - 2026-12-12

### Added

- Language versions (`docs/spec.md`, section 27): `languages` in the config,
  `<field>.<lang>.<ext>` translation files, `<lang>/` mirrors of the same directories,
  `site.lang`, `page.lang` and `page.alternate.<code>`, per-language assets and sorting,
  `PageFingerprint::VERSION = 5`.

## [0.8.0] - 2026-12-11

### Added

- Collections by field value (`docs/spec.md`, section 26): the `collections` key describes
  records and fields, a route with `collection` gets one page per value (`/tags/php/`,
  `/archive/2026/01/` with `group: month`), `dir.value` and `dir.count` describe value
  directories, and `page.value` gives the value to the template.

## [0.7.0] - 2026-12-11

### Added

- Fenced div index cache for markdown fields (`docs/spec.md`, section 25.2): validation does
  not re-parse an unchanged file. `site.assets_version` (25.1) is postponed.

## [0.6.0] - 2026-12-11

### Added

- SEO (`docs/spec.md`, section 24): `page_file` writes a page to a root output file
  (`404.html`, `feed.xml`), `page.url` gives the absolute canonical URL and `sitemap: true`
  writes `sitemap.xml` without `<lastmod>`; the demo gains a 404 page, an RSS feed and
  canonical links.

## [0.5.0] - 2026-12-11

### Added

- `forkgen serve` (`docs/spec.md`, section 23): watches content, templates and assets,
  rebuilds changed pages and serves the output over HTTP (`--host`/`--port`); `env` allowlist
  values join the page content key (`PageFingerprint` 3).

## [0.4.0] - 2026-12-11

### Added

- Link addressing (`docs/spec.md`, section 22): `url_style` (`absolute`, `relative`, `file`)
  converts links at the render boundary, `base_path` shifts a build below the domain root,
  `page.base`, `page.index` and `site.assets_url` build portable links; `assets_dir` is
  validated as a URL segment, and a `file`-style build opens from disk.

## [0.3.0] - 2026-12-11

### Added

- Collections and pagination (`paginate`, `repeat: page`, `page.*`), nested forks
  (`{{ include "..." }}` renders in a child fork) and incremental builds (`incremental`,
  `cache_dir`, `reused`) — `docs/spec.md`, sections 19–21.

[Unreleased]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/2.1.0...HEAD
[2.1.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/2.0.0...2.1.0
[2.0.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/1.9.0...2.0.0
[1.9.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/1.8.0...1.9.0
[1.8.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/1.7.0...1.8.0
[1.7.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/1.6.0...1.7.0
[1.6.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/1.5.0...1.6.0
[1.5.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/1.4.0...1.5.0
[1.4.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/1.2.0...1.4.0
[1.2.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/1.1.0...1.2.0
[1.1.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/1.0.0...1.1.0
[1.0.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/0.9.1...1.0.0
[0.9.1]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/0.9.0...0.9.1
[0.9.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/0.8.0...0.9.0
[0.8.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/0.7.0...0.8.0
[0.7.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/0.6.0...0.7.0
[0.6.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/0.5.0...0.6.0
[0.5.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/0.4.0...0.5.0
[0.4.0]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/0.3.0...0.4.0
[0.3.0]: https://github.com/SergeyAPavlov/forkgen-ssg/releases/tag/0.3.0
