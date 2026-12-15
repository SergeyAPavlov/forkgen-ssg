# ForkGen — developer guide

How the code is organized, why the specification makes the decisions it makes, what the
limitations are, and how to add functionality. Version 1.7.0. The normative source is
[`spec.md`](spec.md) (in Russian); [`../CHANGELOG.md`](../CHANGELOG.md) lists the releases.

## 1. Architecture overview

The generator is strictly layered: data flows in one direction and each layer knows nothing
about the layers above it.

```
bin/forkgen                  CLI entry point, finds the autoloader
src/Console/Application.php  build/serve/mockups/help/version, option parsing, exit codes 0/1/2
src/Config/                  SiteConfig (config loading/validation), UrlStyle
src/Schema/                  SchemaLoader, CollectionLoader, BlockLoader, Schema, Route,
                             BlockDefinition, Collection
src/Content/                 SiteTreeLoader, SiteTree, ContentDirectory, CollectionIndex,
                             Page, Pagination, Markdown, FieldResolver, FieldScope,
                             FieldFile, FieldNames, SourcePath, Subdirectories, DivCache,
                             UrlConverter, CanonicalUrl, LanguageMirror, Mockup
src/Render/                  TemplateRenderer, TemplateScanner, BlockRenderer, PageRenderer,
                             BlockRenderException, IncludeRenderException
src/Generate/                SiteGenerator, PageFingerprint, BuildCache, BuildReport, Sitemap,
                             MockupCompiler, MockupReport
src/Log/                     LogLevel (8 levels), Logger (threshold + stderr), LogFile (file sink)
src/Serve/                   DevServer, TreeWatcher
src/Support/                 Path (path containment via realpath), Transliteration
src/Exceptions/              ForkGenException (base exception)
```

The key architectural move is **one fork per page**: `SiteGenerator` renders each page in its
own process via `ForkJoin::all()` from `sergeyapavlov/php-fork-join`. A broken template is
therefore isolated in its own fork and does not break the other pages. Include partials are
rendered in **child** forks of the page (`ForkKey::child()`), so `forkCount` in the report is
real work.

## 2. Execution model (phases)

1. **Validation** — `SiteConfig` → `SchemaLoader` (parse and validate `routes.yaml`) →
   `SiteTreeLoader` (walk `content/`, names, symlinks, fenced divs, route matching,
   collection pages and language mirrors). All errors are collected and printed before the
   build (code 1); `--clean` runs only after a successful validation, so a broken config
   does not wipe the previous build.
2. **Page keys** — `PageFingerprint` gives each page a SHA-256 over its material (fields,
   repeater items, templates with their include closure, `routes.yaml`, `env`-allowlist
   values, and the `|links` lines of the collection values the page prints).
3. **Cache reuse** — `BuildCache` compares the key and the existing `index.html`; a matching
   page is not rendered (`reused`).
4. **Forks** — `ForkJoin::all()` renders the remaining pages in parallel.
5. **Write** — successful pages are written to `output_dir`, then the cache is updated
   atomically.
6. **Assets** — content files and `assets_dir` are copied after the pages.
7. **Report and output** — `BuildReport` returns records with levels (`messages()`): the summary
   (`short`), `failed` (`error`), `written:` (`report`), `skipped:` (`info`), `notices:`
   (`notice`). `Logger` shows the records that pass the threshold on stderr and writes the
   records of `log.files` to their files. `debug` records of the phases above go through the
   same logger; without a logger the generator is silent.

## 3. Responsibilities of key classes

- **`SiteConfig`** — reads a `.php` or YAML config and its `extends` chain, validates keys and
  location invariants, normalizes `base_path`/`url_style`, resolves paths against the config
  directory.
- **`SchemaLoader`** — parses `routes.yaml`, collects schema errors. Collections live in
  `CollectionLoader`, blocks in `BlockLoader`; both push errors into a shared list by
  reference.
- **`SiteTreeLoader`** — walks the tree, validates names and fenced divs, matches routes,
  builds collection pages and fills `Page::$alternates`. Language mirrors live in
  `LanguageMirror`.
- **`FieldResolver`** — name resolution order: built-in value → file → fenced div → error;
  field cache; URL conversion at the render boundary. `links()` turns the values of a collection
  field into `<a href>` links (section 30): it reads the field like any field, splits the values
  with `CollectionIndex::names()`, finds the one collection whose `field` is the name (a route,
  no `group`), and keeps a value the index does not know as plain text. The index comes from
  `SiteTree::$collections`; `null` makes the filter fail instead of printing unchecked links.
  An image field (section 33) renders as an `<img>` tag: `FieldFile::isImage()` marks the
  format, `image()` reads the size with `getimagesize()` once per file and `imageUrl()`
  converts the file URL from the page address like `dir.url`; the text form of an image field
  is its URL.
- **`TemplateRenderer`** — text templates `{{ name }}` with the filters of `TemplateScanner`
  (`FILTER_NONE`, `FILTER_TEXT`, `FILTER_LINKS`); the scanner also checks includes and
  `usesBuildTime` during schema validation, and the mockup check uses the same parser.
- **`BlockRenderer`** — field block, template block, repeaters (where/sort/range/page/wrap/empty)
  and a site block without a route; `PageRenderer` renders the site blocks of `blocks` (section
  32) before the blocks of the route and concatenates blocks without separators (`block.<name>`
  travels through `Page::$blocks` and `FieldScope::$blocks`).
- **`SiteGenerator`** — the orchestrator: the phases above, `--clean`, assets, sitemap.
- **`PageFingerprint`/`BuildCache`** — incremental builds; `BuildCache` also keeps the fenced
  div name cache (the `divs` section). The fingerprint reads the fields printed with `|links`
  from the templates of the page and adds a `links <collection> <slug> in` (or `<value> out`)
  line per value, because the composition of a collection decides whether the value is a link
  (section 30.6). Image fields enter the page material as `content <path> <sha256>` lines like
  any other field of the directory (section 33.5); `VERSION` is 9.
- **`DevServer`/`TreeWatcher`** — dev mode: `php -S` as a child process + change polling.
- **`MockupCompiler`/`MockupReport`** — the `mockups` command: cuts the regions of
  `mockups/<name>.html` into `templates/<name>/<region>.html`, compares the tree for `--check`
  and prints the plan for `--dry-run`.
- **`LogLevel`/`Logger`/`LogFile`** — the logging model of spec section 31: the eight-level
  scale (`debug`, `info`, `report`, `short`, `notice`, `warning`, `error`, `fail`), the
  threshold over one record (a record is a level plus one or more lines and is never cut in the
  middle), the stderr format (`forkgen: ` for `warning`/`error`/`fail`, `[HH:MM:SS] ` in
  `serve`) and the file sinks (`YYYY-MM-DD HH:MM:SS [level] ` on every line, opened per write).
  Reports return `list<array{level: LogLevel, message: string}>` from `messages()`;
  `Application` and `DevServer` call `Logger::records()`. Every other class takes an optional
  `?Logger $logger = null`, so tests and unit calls stay silent.

## 4. Code conventions

- `declare(strict_types=1)`, PER-CS 2.0, `final` classes, `readonly` properties.
- Exceptions extend `ForkGenException`.
- Full types plus `list<…>` PHPDoc; `composer stan` (PHPStan level 8 over `src`) is clean
  (0 findings).
- Error messages follow the catalog of spec section 12.3 verbatim; tests assert them
  word-for-word.
- The version lives in `Application::VERSION`, `composer.json`, the README and the guide
  headers; the first two are checked by `ApplicationTest::testVersionMatchesComposerJson`.
- The spec is the source of truth: when code and spec disagree, fix the spec first, then the
  code.
- `docs/spec.md` is in Russian; commits, code, comments, tests, program messages and the
  English documentation are in English.

## 5. Decisions made in the spec (and why)

- **Directory = page, file = field, no front matter.** The URL must equal the directory name,
  so metadata and structure live in a separate YAML schema (`routes.yaml`).
- **A closed set of built-in values** (`site.*`, `dir.*`, `item.*`, `page.*`, `env.*`,
  `now`): anything not in the table is an error, not an empty string.
- **Templates without logic.** No conditions, loops or expressions; repetition/sorting/
  pagination is declared in the schema. Rendering stays predictable and simple (the cost is
  no `{{ if }}`).
- **Case is checked, not normalized.** Otherwise the URL would disagree with the directory
  name, and on a case-insensitive filesystem `EN` and `en` would be one directory.
- **Fail-fast validation.** All config/schema/tree errors first, only then `--clean` and the
  build — a broken config never wipes the previous build.
- **Deterministic sorting.** The filesystem order is never observed: always `sort`/`order`,
  ties by `dir.name` asc.
- **One fork per page** instead of try/catch in one process: process-level isolation is
  stronger (no state leaks between pages).
- **Portable addressing** (`url_style`/`base_path`): the model keeps canonical URLs, and the
  conversion happens only in `FieldResolver` at the render boundary.
- **Image fields** (`cover.jpg` is a field and an asset at once): the size is read by
  `getimagesize()` at render time, so the build needs no GD and the tree never opens binary
  files; a broken picture is an error of the page that prints it (section 33). The tag is
  `src`, `width`, `height`, `alt` (empty): the generator invents no descriptions, and a
  hand-written tag takes `{{ cover|text }}` for attributes and `alt`.
- **Content-based incremental builds**, not mtime: the key is a SHA-256 over the page
  material, the cache does not travel between machines.
- **A mockup is a design reference, not a layout**: `forkgen mockups` is a separate command
  that writes into `templates_dir`, and `build` never reads the mockups, so a compiled
  template is seen by the next build only.
- **One output stream with levels**: everything a command has to say, reports included, goes
  to stderr; stdout carries only `help` and `--version`. The threshold is `report` by default,
  so an incremental rebuild without changes prints one line, while the `skipped:` block and the
  debug records wait for `--log=info`/`--log=debug`. A record is one level plus whole lines, so
  a block of the report is never cut by the threshold. The threshold never changes an exit
  code, and log files receive an explicit list of levels rather than a second threshold.

## 6. Limitations (deliberate)

- **No plugins or themes** — extension is only via core and spec changes.
- **No conditions or loops in templates** (see §5); includes take no arguments and have no
  fields of their own.
- **No nested repeaters** — blocks are flat, an item template contains no other blocks.
- **No image processing in the build** — no resize, thumbnails, `srcset`, EXIF orientation or
  descriptions (`alt`): an image field prints the file as is (specification, section 33.7).
- **No live reload** in `serve` — refresh the page manually; orphaned `index.html` files are
  cleaned only by `build --clean`.
- **No auto-generated menus** — navigation is a partial with hand-written links.
- **Collections read only base fields**: a translated collection field creates no new values
  and no new slugs; values exist only from `tags.md` (not `tags.en.md`).
- **`page_file` has no language versions** (a site artifact, not a page).
- **No composite addressing** (`body.element`), no `site.pages`-style access.
- **The cache is local** (`cache.json`), not meant to travel between machines/CI; pages with
  `now`/`dir.mtime` are never cached.
- **No `<lastmod>`** in `sitemap.xml` (mtime is not reproducible after a clone).

## 7. Testing

- PHPUnit 10; run `composer test` (a single `tests` suite, 3 symlink skips on Windows).
- Temporary directories via the `tests/Support/TempDirectory.php` and `FixtureDirectory.php`
  traits; fixture sites live in `tests/Fixtures` (`demo` — a copy of the demo, `failing` —
  deliberately broken cases, `images` — image fields).
- Tests assert error messages verbatim (per §12.3), so any wording change must also update
  the test and the message catalog.
- `tests/Docs/MarkdownLinksTest.php` checks every relative link and anchor of the tracked
  `*.md` files against the exact file name case (GitHub is case sensitive, Windows is not).
- Before a commit: `composer test` and `composer demo` (build the demo site).

## 8. How to add functionality

1. **First a spec section** in `docs/spec.md` (boundaries, keys, behavior, errors in §12.3,
   stages and tests) — and only then code. If the spec is wrong, fix the spec first.
2. **Code** layer by layer, following §4; messages only from the catalog.
3. **Tests** for every validation/behavior case; existing tests must stay green.
4. **Documentation**: `README.md`/`README.ru.md`, and when relevant
   `user-guide.md`/`developer-guide.md` (in both languages); user-visible changes get a
   `CHANGELOG.md` entry under `Unreleased`.
5. **Check**: `composer test`, `composer demo`, `composer stan`, `composer cs`.
6. **One commit** for code + tests + documentation; a release is a separate commit with a
   version and a tag.

## 9. Static analysis and quality

- `composer stan` runs PHPStan at level 8 over `src` (`phpstan.neon.dist`) and is clean
  (0 findings).
- `composer cs` checks the code style with php-cs-fixer (PER-CS 2.0, `.php-cs-fixer.dist.php`);
  `composer cs:fix` applies it.
- The comparison with Hugo and Jekyll, including the size of the core and the test suite, is
  in [`../COMPARISON.md`](../COMPARISON.md).

