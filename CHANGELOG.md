# Changelog

All notable changes to ForkGen are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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

[Unreleased]: https://github.com/SergeyAPavlov/forkgen-ssg/compare/1.4.0...HEAD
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
