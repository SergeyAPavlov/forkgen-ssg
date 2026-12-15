# ForkGen

[English](README.md) | **Русский**

[![CI](https://github.com/SergeyAPavlov/forkgen-ssg/actions/workflows/ci.yml/badge.svg)](https://github.com/SergeyAPavlov/forkgen-ssg/actions/workflows/ci.yml)
[![PHP Version](https://img.shields.io/badge/php-8.1%2B-blue.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

> Русский перевод [`README.md`](README.md). Авторитетен английский оригинал.

Небольшой статический генератор сайтов, рендерящий каждую страницу в отдельном форке поверх
[`sergeyapavlov/php-fork-join`](https://github.com/SergeyAPavlov/php-fork-join).

Сломанный шаблон ломает только свою страницу: остальные страницы всё равно записываются,
отчёт называет блок и файл-источник, а CLI завершается с кодом `1`.

> Статус: `1.9.0`. Модель контента — дерево каталогов `content/` плюс YAML-схема маршрутов
> (`routes.yaml`); адресация ссылок записывает URL модели как пути от корня сайта,
> ссылки относительно страницы или ссылки, готовые для `file://` (раздел 22);
> `forkgen serve` пересобирает сайт при изменениях и раздаёт его встроенным PHP-сервером
> (раздел 23); страница может задать имя своего выходного файла (`page_file`: `404.html`,
> `feed.xml`), `page.url` даёт канонический URL страницы, а `sitemap: true` пишет
> `sitemap.xml` (раздел 24); инкрементальный кэш также хранит имена fenced div'ов
> markdown-полей, поэтому валидация не перечитывает неизменённый файл (раздел 25);
> коллекции группируют записи по значению поля (`tags.md` → `/tags/php/`, `date` +
> `group: month` → `/archive/2026/01/`) без порождения каталогов контента (раздел 26);
> сайт может раздавать несколько языков из одного дерева: `languages` в конфиге,
> переводы `<field>.<lang>.<ext>` и зеркала `/en/…` тех же каталогов (раздел 27).
> 1.1 делит конфиг: `extends` связывает файлы одного каталога, рядом с PHP-конфигом
> принимается YAML (`config.yaml`), а `--output-dir`, `--base-path`, `--url-style` и
> `--no-incremental` переопределяют файл на один запуск (разделы 2, 13 и 28).
> 1.2 компилирует мокапы в шаблоны блоков: `forkgen mockups` режет размеченные регионы
> `mockups/<имя>.html` на `templates/<имя>/<регион>.html`, `--check` сверяет дерево с
> мокапами, а `--dry-run` печатает план (раздел 29). Модель сборки не меняется: мокап —
> дизайн-референс, а не макет страницы.
> 1.4 добавляет уровни логирования: у каждой записи один из уровней `debug`, `info`,
> `report`, `short`, `notice`, `warning`, `error`, `fail`, порог stderr задаёт `log.level`
> или `--log=LEVEL` (по умолчанию `report`), а `log.files` разводит уровни по лог-файлам с
> меткой времени и уровнем на каждой строке (раздел 31).
> 1.5 добавляет сайтовые блоки и фильтр `where`: map `blocks` верхнего уровня `routes.yaml`
> объявляет именованные блоки (меню, общую шапку), которые рендерятся один раз на каждой
> странице и вставляются как `{{ block.<name> }}`; `where: { field: menu }` оставляет только
> каталоги с этим полем, поэтому меню — данные дерева контента, а не захардкоженная
> разметка (раздел 32).
> 1.7 добавляет поля-картинки: графический файл с именем поля (`cover.jpg`) — поле своего
> каталога и ассет одновременно; `{{ cover }}` печатает `<img src width height alt>` с
> размерами самого файла, `{{ cover|text }}` — URL для атрибутов и рукописного `alt`
> (раздел 33).
> 1.8 добавляет рецепты галерей и загрузчик: `{{ cover }}` печатает `loading="lazy"
> decoding="async"` и берёт `alt` из текстового поля `cover-alt` или `alt`, `dir.count`
> считает непосредственные подкаталоги любого каталога, а `bin/forkgen-gallery` импортирует
> фото по раскладкам руководства пользователя (разделы 16 и 17; спецификация — разделы 33 и 34).
> 1.9 добавляет вложенные меню: у повторителя есть ключ `children` — подменю, которое
> рендерится под каждым элементом и попадает в его шаблон как `{{ children }}`, — поэтому
> сайтовый блок строит группы любой объявленной глубины (раздел 35; §15.1 руководства).
> Группа от ссылки различается данными: пустое подменю рендерит `empty`, непустое — `wrap`.
> Полная спецификация — в [docs/spec.md](docs/spec.md) (на русском).

## Документация

- [docs/spec.md](docs/spec.md) — полная спецификация (на русском).
- [docs/user-guide.md](docs/user-guide.md) — как собрать сайт, не трогая код;
  [docs/user-guide.ru.md](docs/user-guide.ru.md) — то же на русском.
- [docs/developer-guide.md](docs/developer-guide.md) — устройство кода, решения и ограничения;
  [docs/developer-guide.ru.md](docs/developer-guide.ru.md) — то же на русском.
- [README.md](README.md) — этот README на английском.
- [COMPARISON.md](COMPARISON.md) — сравнение с Hugo и Jekyll.
- [CHANGELOG.md](CHANGELOG.md) — история релизов.

## Как это работает

1. Каталог дерева контента — это страница: `content/blog/hello/` становится `/blog/hello/`.
   Роуты в `routes.yaml` решают, какие каталоги — страницы и какие блоки их рендерят.
   Исключение — роут с `collection`: он получает по одной виртуальной странице на значение
   поля (`/tags/php/`) и рендерит записи с этим значением (раздел 26).
2. Каждая страница — плоская конкатенация блоков. Блок либо рендерит одно поле контента
   (`title.md`, `body.md`, …), либо исполняет текстовый шаблон с `{{ плейсхолдерами }}`.
3. Блок-повторитель обходит непосредственные подкаталоги своего каталога-источника,
   сортирует их, применяет `range` и рендерит каждый элемент со значениями `item.*`.
4. `SiteGenerator` запускает по форку на страницу через `ForkJoin::all()` и записывает
   успешные результаты как directory-style HTML (`/about/` → `about/index.html`).
5. Ассеты копируются после страниц: файлы контента сохраняют свой относительный путь, а
   `assets_dir` копируется в `<output>/<basename(assets_dir)>/` — то имя, на которое
   указывает `site.assets_url` (раздел 22.4).
6. При включённом `incremental` `PageFingerprint` даёт каждой странице ключ содержимого, и
   страница, чей ключ и `index.html` не изменились, вообще не рендерится (`reused` в отчёте).

## Требования

- PHP 8.1 или новее
- Composer 2
- Только для `bin/forkgen-gallery`: расширение `exif` и одно из `gd` или `imagick` (объявлены
  в `composer.json` как `suggest`); сборке они не нужны

## Установка

ForkGen — приложение, а не библиотека: клонируйте репозиторий и поставьте зависимости.

```bash
git clone https://github.com/SergeyAPavlov/forkgen-ssg.git
cd forkgen-ssg
composer install
```

Библиотека форков ставится с Packagist:
[`sergeyapavlov/php-fork-join`](https://packagist.org/packages/sergeyapavlov/php-fork-join)
(`"sergeyapavlov/php-fork-join": "^0.1"` в `composer.json`). Никаких дополнительных
репозиториев и авторизации не нужно — достаточно `composer install`.

## Использование

```bash
php bin/forkgen build --config=site/config.php   # собрать демо-сайт в build/
php bin/forkgen build --clean                    # стереть каталог вывода и кэш
php bin/forkgen build --now=2026-01-01T00:00:00Z # воспроизводимое значение "now"
php bin/forkgen build --output-dir=preview       # другой каталог вывода (от текущего каталога)
php bin/forkgen build --base-path=/docs/         # выложить тот же сайт ниже /docs/
php bin/forkgen build --url-style=relative       # ссылки относительно текущей страницы
php bin/forkgen build --no-incremental           # пересобрать всё, кэш сохранить
php bin/forkgen build --log=info                 # порог stderr: debug … fail (раздел 31)
php bin/forkgen serve                            # dev-сервер: пересборка по изменениям, раздаёт build/
php bin/forkgen mockups                          # собрать шаблоны из мокапов (раздел 29)
php bin/forkgen mockups --check                  # сверить templates/ с мокапами
php bin/forkgen mockups --dry-run                # напечатать план, ничего не записывать
php bin/forkgen --version
php bin/forkgen help
php bin/forkgen-gallery import site/import/eda.yaml   # импорт фото в контент (раздел 17)
php bin/forkgen-gallery check site/import/eda.yaml    # проверить план, напечатать файлы
php bin/forkgen-gallery exif photo.jpg                # теги EXIF, чтобы написать план
composer demo                                    # build --config=site/config.php --clean
```

Запустите обычную сборку дважды: второй прогон напечатает `Built 0 of 18 page(s) in … s
(forks: 0, reused: 18)` и ничего не запишет.

Весь вывод `build`, `serve` и `mockups` — отчёт и ошибки — идёт в stderr; stdout несут
только `help` и `--version`. Записи отчёта имеют уровни (`--log=LEVEL`, `log.level`):
обычный порог `report` показывает сводку, упавшие страницы, блок `written:` и замечания,
`--log=info` добавляет блок `skipped:`, `--log=debug` — записи хода сборки. Ошибки — записи
`error` с префиксом `forkgen: `. Лог-файлы `log.files` получают `YYYY-MM-DD HH:MM:SS [level] `
на каждой строке. Коды выхода: `0` — всё собрано, `1` — ошибка конфига, схемы или сборки (и
расхождение мокапов для `mockups --check`), `2` — ошибка CLI (неизвестная команда или опция,
неожиданный аргумент, неверное значение `--now`, `--port` или `--log`, незаданный каталог
мокапов).

`--output-dir`, `--base-path` и `--url-style` заменяют одноимённые ключи конфига до его
валидации, поэтому к ним применяются обычные правила: сочетание, которое конфиг отверг бы
(`--base-path` вместе с `url_style: relative`), — ошибка конфига с кодом `1`, а битое
значение — ошибка CLI с кодом `2`. Набор закрытый (общего `--set` нет), а `--output-dir`
считается от текущего каталога, а не от файла конфига. `--base-path` и `--no-incremental`
есть только у `build`; `--output-dir` и `--url-style` принимает и `serve`.

## Формат сайта

### `site/config.php` или `site/config.yaml`

Файл возвращает массив; относительные пути резолвятся относительно каталога конфига.

```php
return [
    'extends'       => 'config.common.php',      // опционально: файл-родитель в том же каталоге
    'content_dir'   => __DIR__ . '/content',
    'templates_dir' => __DIR__ . '/templates',
    'output_dir'    => dirname(__DIR__) . '/build',
    'routes_file'   => __DIR__ . '/routes.yaml', // опционально, по умолчанию routes.yaml
    'assets_dir'    => __DIR__ . '/static',      // опционально
    'mockups_dir'   => __DIR__ . '/mockups',     // опционально: мокапы команды forkgen mockups (29)
    'env'           => ['APP_ENV'],              // опционально: allowlist env.NAME
    'incremental'   => true,                     // опционально: переиспользовать неизменённые страницы
    'cache_dir'     => __DIR__ . '/var',         // опционально, по умолчанию var/ рядом с конфигом
    'base_path'     => '/my-site/',              // опционально: URL-префикс ниже корня домена
    'url_style'     => 'absolute',               // опционально: absolute | relative | file
    'sitemap'       => true,                     // опционально: писать sitemap.xml (раздел 24.3)
    'languages'     => ['ru', 'en'],             // опционально: языковые версии (раздел 27)
];
```

Неизвестные ключи отвергаются, а `incremental` и `sitemap` должны быть настоящими булевыми.
Каталог вывода и каталог кэша не должны пересекаться с источниками, источники не должны
содержать друг друга, а кэш не должен лежать внутри каталога вывода. Имя `assets_dir` — тоже
URL-сегмент (строчные буквы, цифры, `-`, `_`, `.`, `~`), потому что каталог копируется в
`<output>/<name>/` и на него ссылается `site.assets_url`. `base_path` и `url_style` описаны в
разделе [Адресация ссылок](#адресация-ссылок), `sitemap` — в разделе [SEO-файлы](#seo-файлы),
`languages` — в разделе [Языки](#языки), `mockups_dir` — в разделе [Мокапы](#мокапы).

Файл можно разделить ключом `extends`: он называет файл-родитель **в том же каталоге** —
имя файла, а не путь. Родитель загружается первым, ключи ребёнка побеждают по одному;
списки вроде `env` и `languages` заменяются целиком, а не склеиваются, поэтому ребёнок может
убрать язык. Цепочки допустимы, цикл — ошибка, а все файлы цепочки лежат в одном каталоге,
поэтому относительный путь везде значит одно и то же:

```php
// site/config.common.php — настройки, общие для всех сборок
return [
    'content_dir'   => __DIR__ . '/content',
    'templates_dir' => __DIR__ . '/templates',
    'output_dir'    => dirname(__DIR__) . '/build',
    'incremental'   => true,
];
```

```php
// site/config.php — черновая сборка поверх общего файла
return [
    'extends'    => 'config.common.php',
    'output_dir' => dirname(__DIR__) . '/build-preview',
];
```

`bin/forkgen build --config=site/config.php` читает оба файла; адреса страниц и кэш следуют
действующему конфигу, поэтому у черновой сборки могут быть свои `cache_dir` и `base_path`
рядом с общими настройками.

Те же настройки можно держать в `config.yaml` или `config.yml`: расширение выбирает формат,
ключи и сообщения одинаковы, а пути всё равно считаются от файла, поэтому `__DIR__` не нужен.

```yaml
# site/config.yaml
content_dir: content
templates_dir: templates
output_dir: ../build
mockups_dir: mockups
env: [APP_ENV]
incremental: true
```

Цепочка смешивает форматы — `config.yaml` может наследовать `config.common.php` и наоборот, —
потому что расширение решает, как читать файл, а не как настроен сайт. YAML читается строго
(булевы YAML 1.2): `incremental: true` — булево, а `yes` и `on` остаются строками и падают на
той же проверке, что и значение в PHP.

### `routes.yaml`

```yaml
vars:
  title: ForkGen demo
  base_url: https://example.test

routes:
  - path: /
    blocks:
      - { name: hero, template: page }

  - path: /blog/*          # ровно один сегмент после /blog
    blocks:
      - { name: post, template: post }

  - path: /blog
    paginate: { per_page: 10 }
    blocks:
      - name: posts
        path: "[]"        # непосредственные подкаталоги каталога страницы
        repeat: page      # срез текущей страницы пагинации
        template: post-item
        sort: date
        order: desc
        wrap: post-list
        empty: post-list-empty
        separator: "\n"
```

Паттерны абсолютные и якорные: `/`, `/about`, `/blog/*` и `/blog/**`; побеждает первый
подходящий роут. `vars` становятся значениями `site.*`. Демо выносит `<!doctype>`, `<head>`,
навигацию и `</html>` в партиалы, поэтому блоки выше называют только контент.

### Дерево контента

- Каталог — это страница, когда с ним совпал роут; URL — путь каталога.
- Поля — файлы: `title.md`, `body.md`, `date.txt`, `note.html`. Markdown поддерживает GFM и
  fenced div'ы (`::: note`), которые тоже становятся полями. Битый div — незакрытый,
  сломанный, зарезервированный или конфликтующий с полем — валится до сборки, так что
  опечатка в одном div не оставляет сайт собранным наполовину.
- Графический файл с именем поля (`cover.jpg`) — поле-картинка **и** ассет: `{{ cover }}`
  печатает `<img src width height alt loading="lazy" decoding="async">` с размерами самого
  файла и описанием из `cover-alt`/`alt`, `{{ cover|text }}` — URL для атрибутов и
  рукописного тега (раздел 33).
- Галерея — повторитель по подкаталогам: кадры записи (`frame-01/cover.jpg` и `alt.md`) и
  альбомы с обложкой (`dir.count` — число кадров) — рецепты руководства пользователя
  (раздел 16); `bin/forkgen-gallery` пишет их по YAML-плану (раздел 17).
- Каталоги, начинающиеся с `_`, — служебные: они не роутятся и не копируются, но блок может
  указать их в `path`.
- Любой другой файл дерева — ассет и копируется как есть.
- Имена — строчные латинские буквы, цифры, `-` и `_`; невалидные имена валятся с
  предложенным исправлением (для кириллицы подсказка строится транслитом, имя отклоняется).

### Языки

`'languages' => ['ru', 'en']` превращает одно дерево контента в многоязычный сайт
(раздел 27). Первый код — язык по умолчанию: его файлы без суффикса языка и его URL без
префикса, поэтому одноязычный сайт остаётся ровно прежним.

- Перевод — файл с суффиксом языка: `content/blog/hello/title.en.md` рядом с `title.md`,
  `body.en.md`, `intro.de.txt`. Отсутствующий перевод молча падает на базовый файл —
  частичный перевод нормален, а пустой файл перевода — это значение.
- Каждый каталог хотя бы с одним переведённым файлом получает зеркало под префиксом:
  `/blog/hello/` → `/en/blog/hello/`. У зеркала своя копия ассетов
  (`/en/blog/hello/cover.jpg`), свой выходной файл (`build/en/blog/hello/index.html`) и свой
  форк-ключ, но те же записи: `repeat`, `sort`, `dir.url` и `page.base` работают по языкам,
  и роут обслуживает оба — `routes.yaml` язык не упоминает.
- Каталог без переводов зеркала не получает (`/en/blog/bye/` не существует), но его
  родитель зеркалируется, когда нужен потомку.
- Значения коллекции читаются из базового поля: `/en/tags/php/` существует, когда переведена
  хотя бы одна запись с `php` в `tags.md`. Значение, существующее только в переводе
  (`tags.en.md`), не получает ни страницы, ни slug.
- `site.lang` и `page.lang` — коды языка, поэтому `<html lang="{{ page.lang }}">` не нуждается
  в литерале. `page.alternate.ru` и `page.alternate.en` — ссылки на ту же страницу в другом
  языке (`""`, когда версии нет) — переключатель и `hreflang`:

```html
<html lang="{{ page.lang }}">
<link rel="alternate" hreflang="ru" href="{{ page.alternate.ru }}">
<link rel="alternate" hreflang="en" href="{{ page.alternate.en }}">
<a href="{{ page.alternate.en }}">English</a>
```

Оба требуют `languages` в конфиге: без ключа шаблон, использующий их, валит страницу, а не
пишет `lang=""`. Роут с `page_file` (`/feed`, `/not-found`) пишется один раз и языковых версий
не имеет. Навигация от корня сайта добавляет `page.lang_prefix` (`""` в языке по умолчанию и
`"en/"` в версии), поэтому `{{ page.base }}{{ page.lang_prefix }}about/` остаётся внутри
текущего языка на каждой странице (раздел 27.7).

### Коллекции по значению поля

Коллекция превращает одно поле каждой записи в страницы (`docs/spec.md`, раздел 26).
Объявляется рядом с `vars`, затем значениям отдаётся один роут:

```yaml
collections:
  tags:
    source: /blog/*          # какие каталоги — записи
    field: tags              # поле со значениями
  archive:
    source: /blog/*
    field: date
    group: month             # 2026-01, 2025-12: значение — период дат

routes:
  - path: /tags/*            # по одному wildcard-сегменту на сегмент значения
    collection: tags
    blocks:
      - name: posts
        collection: tags     # записи с этим тегом
        repeat: all
        template: post-item
        sort: date
        order: desc
        wrap: value-list

  - path: /archive/*/*       # месяц — два сегмента
    collection: archive
    blocks:
      - { name: posts, collection: archive, repeat: all, template: post-item, wrap: value-list }
```

Значения живут в записи, а не в дереве: `content/blog/hello/tags.md` содержит
`php, fork-join` (запятая или перевод строки разделяет значения), и поле не рендерится —
`{{ tags|text }}` печатает его как есть, `{{ tags|links }}` — значениями-ссылками
(`<a href="/tags/php/">PHP</a>, …`). Каталог `content/tags/php/` не создаётся: страница
значения виртуальна, её каталог данных — виртуальный каталог значения. Индекс значений
(`/tags/`) — обычный роут по реальному каталогу (`content/tags/`), чьи элементы — виртуальные
каталоги значений, поэтому `dir.value` и `dir.count` перечисляют теги и их счётчики, а
`page.value` даёт значение на его собственной странице (`PHP`, `2026-01`). Значения
превращаются в slug для URL (`PHP 8` → `/tags/php-8/`), два значения с одним slug — ошибка, а
запись без поля просто не имеет страниц коллекций. `paginate` страницы записей значения
(`/tags/php/page/2/`); `page_file` на роуте коллекции недопустим.

Ключ `values` объявляет значения, которым нужна страница до появления записей (пункт меню,
который наполнится позже): значение попадает в индекс с `dir.count` = 0 и получает одну
пустую страницу, пока записи не придут. Вместе с `group` ключ запрещён — период дат
существует только через запись.

### Шаблоны

Шаблоны — файлы `.html` в `templates_dir`, на которые ссылаются без расширения.
Плейсхолдеры: `{{ name }}` вставляет значение как HTML, `{{ name|text }}` — plain text
(для атрибутов и инлайн-текста), `{{ name|links }}` — значения поля коллекции ссылками на их
страницы, `\{{` — литерал `{{`. Поле-картинка (`cover.jpg`) печатает готовый тег `<img>` с
размерами файла, а `{{ cover|text }}` — его URL (раздел 33). PHP не исполняется никогда.
Неизвестные плейсхолдеры и незакрытые `{{` — ошибки.

`{{ include "partials/site-head" }}` рендерит другой шаблон в дочернем форке страницы,
поэтому layout'ы и партиалы дают настоящее дерево форков, а `forkCount` считает работу.
Партиал видит страницу: её поля, `dir.*`, `page.dir.*`, `site.*`, `env.*` и `page.*`, но не
`item.*` повторителя — у include нет собственных полей. Имена следуют правилам шаблонов
(без расширения, без `..`, без ведущего `/`), а include не принимает фильтров и аргументов.
Вложенность include — до 16 уровней; глубже и цикл валят страницу с
`Include depth exceeded (16) at "..."`. Каждый `.html`-шаблон сканируется при валидации
схемы, поэтому отсутствующий или битый include валится до сборки:
`Unknown include template "partials/site-head" (from "page")`.

Встроенные значения: `vars` как `site.*`, плюс `site.base_path` и `site.assets_url`;
`dir.name|path|url|mtime`, `page.dir.*`, `item.index|first|last`
(только в повторителе), `page.number|total|prev_url|next_url` (только на роуте с пагинацией),
`page.value` (только на роуте коллекции), `dir.value`/`dir.count` (только на виртуальном
каталоге значения), `page.base`/`page.index` (префикс ссылки и имя файла в стиле `file`),
`page.url` (абсолютный канонический URL), `page.lang` и `site.lang` плюс
`page.alternate.<code>` (при `languages` в конфиге), `page.lang_prefix` (URL-префикс языка
для навигации), `env.NAME` (из allowlist `env`) и `now` (одно значение на сборку, ISO-8601
UTC, переопределяется `--now`). При `url_style: absolute` (по умолчанию) URL — пути от корня
сайта, поэтому `{{ dir.url }}` готов к `href`; `page.index` пуст и ничего не меняет. Прочие
режимы — в разделе [Адресация ссылок](#адресация-ссылок).

### Мокапы

Мокап — цельная HTML-страница в `mockups_dir`, области которой размечены HTML-комментариями;
`forkgen mockups` копирует байты между парой маркеров в обычный шаблон блока, а остальное
отбрасывает (раздел 29):

```html
<!-- #region hero -->
<section class="hero">
  <h1>{{ title|text }}</h1>
  {{ body }}
</section>
<!-- #endregion hero -->
```

Регион `hero` файла `mockups/home.html` становится `templates/home/hero.html` с именем
шаблона `home/hero`. Каталог `templates/home/` принадлежит компилятору: файл, которого не
породил ни один регион, останавливает запуск (`Stray file ...`), пока не передан `--force`,
который пишет рядом, но ничего не удаляет. Плейсхолдеры пишутся прямо в мокап — тело
копируется как есть, вместе со своим отступом, — а `{{ include }}` компонует регионы вместо
вложения. Имена мокапов следуют правилам контента (`home`, `blog-post`); файлы, начинающиеся
с `_`, и файлы без `.html` игнорируются. `--check` сверяет шаблоны с мокапами и выходит с
кодом `1` на отсутствующий, устаревший или лишний файл, `--dry-run` печатает план, а `build`
мокапы не читает вовсе: мокап — дизайн-референс, а не макет страницы.

### Адресация ссылок

Модель хранит канонические URL (`/blog/hello/`); форма, записанная в HTML, задаётся
`url_style` (`docs/spec.md`, раздел 22):

| `url_style` | ссылка на `/about/` из шаблона `/blog/hello/` | когда использовать |
|---|---|---|
| `absolute` (по умолчанию) | `/about/` | сайт владеет корнем домена; HTML как в 0.3 |
| `relative` | `../../about/` | `output_dir` могут двигать или раздавать из подкаталога |
| `file` | `../../about/index.html` | вывод открывается с диска, без сервера |

`base_path` добавляет префикс к корневым ссылкам (`/my-site/about/`) для сборки ниже корня
домена; он требует `url_style: absolute`, потому что относительная ссылка не может начинаться
с абсолютного префикса.

Встроенные значения следуют режиму. `dir.url` и `page.dir.url` — URL каталога и остаются
каталогами (`{{ dir.url }}pic.png` работает), а `page.prev_url` и `page.next_url` — ссылки на
страницу и получают `index.html` в `file`. `page.index` — `index.html` в `file` и пустая
строка иначе, поэтому `href="{{ page.base }}about/{{ page.index }}"` и
`href="{{ dir.url }}{{ page.index }}"` валидны во всех трёх режимах. Партиалы и контент
`_shared` должны строить ссылки именно так; `site.assets_url` — `<page.base><имя assets_dir>/`,
поэтому `href="{{ site.assets_url }}css/site.css"` работает с любой глубины. Ссылки,
написанные вручную в шаблонах или Markdown, не переписываются.

Смена `url_style` или `base_path`, или переименование `assets_dir`, меняет HTML каждой
страницы, поэтому эти значения входят в инкрементальный ключ содержимого: следующая сборка
рендерит каждую страницу вместо переиспользования HTML в старой форме.

### SEO-файлы

Три возможности, без новых зависимостей (`docs/spec.md`, раздел 24):

- `page_file` у роута пишет страницу в этот файл в корне `output_dir` вместо
  `<каталог>/index.html`, поэтому 404 и лента — такие же страницы:

  ```yaml
  - path: /not-found
    page_file: 404.html
    blocks:
      - { name: body, template: page }

  - path: /feed
    page_file: feed.xml
    blocks:
      - name: items
        path: "/blog[]"       # абсолютный путь с суффиксом списка
        repeat: all
        template: feed-item
        sort: date
        order: desc
        wrap: feed
  ```

  URL такой страницы — файл (`/404.html`), поэтому `page.base`, `page.index` и `page.url`
  остаются верными; имя — один сегмент в нижнем регистре (буквы, цифры, `.`, `-`, `_`),
  а две страницы с одним файлом — ошибка `Output collision`.

- `page.url` — канонический URL страницы: `base_url` из `vars`, `base_path` из конфига и URL
  страницы. Он всегда абсолютен и игнорирует `url_style`, так что одна строка в layout
  покрывает весь сайт: `<link rel="canonical" href="{{ page.url }}">`. Сайт без `base_url`
  падает с `Built-in value "page.url" requires "base_url" in vars.`

- `'sitemap' => true` пишет `sitemap.xml` в корень `output_dir` со всеми HTML-страницами в
  порядке модели, с каноническим URL каждой. Страницы пагинации тоже перечислены; страницы с
  `page_file` (артефакты, а не страницы) и упавшие в этой сборке — нет. `<lastmod>` намеренно
  отсутствует: он взялся бы из mtime, а у свежего клона mtime клона, так что один и тот же
  контент давал бы разный sitemap на каждой машине.

Демо использует все три: `/not-found` → `build/404.html`, `/feed` → `build/feed.xml`
(RSS 2.0 по записям блога) и `build/sitemap.xml` с шестнадцатью URL. Сборка без `sitemap`,
`page_file` или `page.url` ведёт себя ровно как в 0.5.

## Инкрементальная сборка

При `'incremental' => true` генератор хранит ключ содержимого каждой страницы в
`<cache_dir>/cache.json`. Ключ покрывает:

- поля каталога страницы и каждого каталога-источника блока, включая каждый элемент
  повторителя (`title.md`, fenced div'ы, …);
- для страницы коллекции — каждую запись её значения (новая запись с этим тегом пересобирает
  страницу, правка несвязанного поля — нет), а для страницы, перечисляющей значения, —
  записи каждого значения — поэтому запись, вступившая в тег, пересобирает `/tags/`, а правка
  её `body` — только страницы значений;
- шаблоны блока — `template`, `wrap`, `empty` — с их полным include-замыканием;
- `routes.yaml`: роуты, `vars`, ключи сортировки и пагинацию.

Ключ — SHA-256 по отсортированным строкам `path = sha256(content)` с путями относительно
корня контента, поэтому перенос сайта его не меняет. Страница переиспользуется, когда её ключ
совпал с кэшем **и** её выходной файл (`index.html`, `404.html`, `feed.xml`, …) всё ещё в
каталоге вывода: форк не запускается, ничего не пишется, и отчёт считает страницу в `reused`.

Правка `content/blog/hello/title.md` пересобирает эту запись и списки блога, показывающие её
заголовок; правка `templates/partials/site-nav.html` пересобирает каждую страницу, которая её
подключает.

Тот же файл хранит имена fenced div'ов каждого markdown-поля (секция `divs`), по ключу пути
файла с его размером и временем изменения. Валидация — фаза до форков, поэтому эти имена —
её кэш: неизменённый файл не разбирается заново. Секция влияет только на скорость, с которой
сообщается о битом div, но не на HTML; запись пишется только после успешного разбора, а каждая
успешная сборка вычищает записи исчезнувших файлов.

`now`, `dir.mtime` и `page.dir.mtime` дают HTML, который никакой ключ содержимого не предскажет,
поэтому страницы, рендерящие их — или сортирующие повторитель по `dir.mtime` — всегда
пересобираются и попадают в `uses now`:

```
$ php bin/forkgen build --log=info
Built 1 of 1 page(s) in 0.003 s (forks: 1, reused: 0).
skipped:
  / (uses now)
```

`--clean` удаляет каталог вывода и кэш. Страница, чей каталог исчез, теряет запись кэша, но её
HTML остаётся в выводе до `--clean` (раздел 10.4 спецификации). Сам HTML в кэше не хранится,
поэтому удалённый выходной файл пересобирается, а не восстанавливается.

Кэш локальный: он не предназначен для переноса между машинами или CI-прогонами. Значения
переменных из allowlist `env` входят в ключ (как хэши, чтобы токен не попал в кэш), поэтому
смена `env.NAME` пересобирает страницы, которые её читают; переменные вне allowlist ключ не
меняют. `--now` на кэш не влияет, а `now` никогда не попадает в закэшированную страницу.

## Сервер разработки

```bash
php bin/forkgen serve                 # собрать, раздавать на 127.0.0.1:8000, пересобирать по изменениям
php bin/forkgen serve --port=8080     # другой порт, 1-65535
```

`serve` собирает сайт, запускает `php -S 127.0.0.1:8000 -t build` и пересобирает, когда меняется
файл из `content_dir`, `templates_dir`, `assets_dir` или `routes_file`. Правка
`site/content/blog/hello/title.md` печатает изменённый путь и
`Built 5 of 12 page(s) … (reused: 7)` рядом с работающим сервером; обновите браузер, чтобы
увидеть результат. `Ctrl+C` останавливает оба процесса. Файлы конфига не наблюдаются: `serve`
держит настройки, с которыми стартовал, поэтому после правки `site/config.php` или любого
файла его цепочки `extends` сервер нужно перезапустить.

- Инкрементальная сборка принудительно включена, даже если конфиг говорит
  `"incremental": false`, поэтому кэш (`var/cache.json` по умолчанию) появляется; одна правка
  пересобирает только страницы, читающие файл.
- Упавшая сборка не останавливает сервер: ошибка печатается, а следующее изменение запускает
  новую сборку. Завершает процесс только нечитаемый конфиг при старте или занятый порт:
  `Port 8000 is already in use; pass another one with --port.`
- `--clean` — не опция `serve` (код выхода `2`) — используйте `build --clean`.
- `--port` — целое от 1 до 65535, иное — ошибка CLI; сервер слушает только `127.0.0.1`.
- Live-reload нет: обновляйте страницу вручную. Лог запросов встроенного сервера не печатается;
  он показывается, только если сервер умер неожиданно.

Наблюдатель опрашивает дерево каждые 250 мс (`docs/spec.md`, раздел 23.2): в Windows нет
inotify, а снимок небольшого сайта дешевле одной сборки. Страница, чей каталог удалён, хранит
свой `index.html` до `build --clean` — как и обычная сборка.

## Выход и отчёт сборки

```
build/
  index.html
  about/index.html
  blog/index.html
  blog/hello/index.html
  blog/hello/cover.jpg
  static/css/site.css
  404.html            # страница с page_file (раздел 24.1)
  feed.xml            # страница с page_file, собранная повторителем
  sitemap.xml         # пишется при включённом "sitemap" (раздел 24.3)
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

У записей есть уровни: сводка — `short`, `failed …` — по записи `error` на страницу,
`written:` — `report`, `skipped:` — `info`, `notices:` — `notice`; порог по умолчанию
`report` показывает всё, кроме блока `skipped:`, которому нужен `--log=info`.

Упавшая страница не останавливает сборку: отчёт называет страницу, номер и имя блока, элемент
повторителя (`item "/blog/bye"`), роль шаблона списка (`wrapper` / `empty`), цепочку include до
упавшего партиала и файл или каталог-источник. Каталоги без совпавшего роута попадают в
`skipped` вместе со страницами, которые инкрементальная сборка не рендерила (`unchanged`) или
не смогла закэшировать (`uses now`); нефатальные пробелы схемы — в `notices`. Часть `reused: N`
появляется только при включённом `incremental`.

Лог-файлы задаются в конфиге и получают явный список уровней, а не порог; каждая строка
записи несёт собственную метку времени и уровень:

```php
'log' => [
    'level' => 'report',
    'files' => ['var/log/build.log' => ['short', 'error']],
],
```

## Структура проекта

```
bin/forkgen                 точка входа CLI
bin/forkgen-gallery         точка входа CLI загрузчика галерей (раздел 34)
src/Console/Application.php build/serve/mockups/help/version, опции, коды выхода
src/Gallery/                загрузчик галерей: Plan, PlanLoader, GalleryImporter, ImageDriver,
                            GdDriver, ImagickDriver, Exif, RoutesSnippet
src/Config/                 SiteConfig (загрузка, проверка путей и ссылок), UrlStyle
src/Schema/                 routes.yaml: SchemaLoader, Schema, Route, BlockDefinition,
                            Collection
src/Content/                SiteTreeLoader, SiteTree, ContentDirectory, CollectionIndex,
                            Page, Markdown, FieldResolver, UrlConverter, CanonicalUrl,
                            Mockup
src/Render/                 TemplateRenderer, TemplateScanner, BlockRenderer, PageRenderer,
                            BlockRenderException, IncludeRenderException
src/Generate/               SiteGenerator (форки, ассеты, sitemap, кэш, --clean),
                            PageFingerprint, BuildCache, BuildReport, Sitemap,
                            MockupCompiler, MockupReport
src/Log/                    LogLevel, Logger (порог + stderr), LogFile (файловый приёмник)
src/Serve/                  DevServer (php -S + цикл пересборки), TreeWatcher (опрос снимка)
src/Support/                Path (вложенность путей через realpath), Transliteration
src/Exceptions/             ForkGenException (базовое исключение)
site/                       демо-сайт: конфиг, routes.yaml, контент, шаблоны, static
tests/                      PHPUnit-тесты и fixture-сайты (tests/Fixtures)
docs/spec.md                модель контента, схема маршрутов, коллекции, ссылки, мокапы,
                            dev-сервер, SEO и инкрементальная сборка
phpstan.neon.dist           конфигурация PHPStan уровня 8
.php-cs-fixer.dist.php      конфигурация php-cs-fixer (PER-CS 2.0)
```

## Тесты

```bash
composer test   # PHPUnit
composer stan   # PHPStan уровня 8 по src/
composer cs     # php-cs-fixer, PER-CS 2.0 (dry run)
composer demo   # сборка демо-сайта из site/
```

Тесты загрузчика галерей используют фейковый драйвер картинок; тесты настоящих драйверов
GD, Imagick и exif скипаются сами, если расширение не загружено.

## Участие

Вопросы и пул-реквесты приветствуются — см. [CONTRIBUTING.md](CONTRIBUTING.md) (порядок
работы) и [SECURITY.md](SECURITY.md) (сообщения об уязвимостях).

## Лицензия

MIT — см. [LICENSE](LICENSE).
