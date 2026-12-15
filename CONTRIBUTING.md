# Contributing

Issues and pull requests are welcome.

## Requirements

- PHP 8.1 or newer
- Composer 2

## Workflow

1. Fork the repository and create a branch from `master`.
2. Install dependencies: `composer install` (the repository commits `composer.lock`,
   resolved against PHP 8.1 via `config.platform.php`).
3. Make the change and cover it with tests.
4. Run the checks:

   ```bash
   composer test   # PHPUnit (3 symlink tests are skipped on Windows)
   composer stan   # PHPStan level 8 over src/
   composer cs     # php-cs-fixer, PER-CS 2.0 (dry run)
   composer demo   # build the demo site from site/
   ```

5. Commit, push and open a pull request.

The code, comments, tests, program messages and the English documentation are written in
English; `docs/spec.md`, `COMPARISON.md`, `README.ru.md` and the Russian guides
(`docs/user-guide.ru.md`, `docs/developer-guide.ru.md`) are written in Russian. Commit
messages are in English.

## Code style

`composer cs:fix` applies the project style (PER-CS 2.0). Please keep `composer cs` green and
keep PHPStan happy without adding ignores to `phpstan.neon.dist` unless they are really
unavoidable.

## Documentation

`docs/spec.md` is the normative source: change the spec first (section, keys, behaviour,
error messages of section 12.3, stages and tests), then the code. User-visible changes get an
entry in `CHANGELOG.md` under `Unreleased`; `README.md`/`README.ru.md` and the guides in
`docs/` are updated in both languages when relevant.

## Tests

Every behaviour change needs a test in `tests/`. CI runs the suite on PHP 8.1–8.4, so do not
use syntax or functions newer than PHP 8.1. Error messages are asserted verbatim, so a wording
change must also update the tests and the message catalog of spec section 12.3. The suite also
checks the relative links and anchors of the Markdown documentation against the exact file name
case, so a renamed page must be reflected in the links of `README.md`, `README.ru.md` and the
guides.
