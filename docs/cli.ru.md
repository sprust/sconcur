[English](cli.md) | Русский

# Консольные команды

Пакет ставит два исполняемых файла в `vendor/bin` (секция `bin` в `composer.json`):
`sconcur-load` и `sconcur-status`. Из репозитория они запускаются как `bin/<команда>`, из
приложения-потребителя — как `vendor/bin/<команда>`. У мастера воркеров своей команды
нет: он собирается на PHP, в процессе, который загрузил приложение, — см.
[мастер воркеров](worker-master.ru.md).

## sconcur-load — скачать расширение

Скачивает собранный `.so` расширения из GitHub Releases. Проект
экспериментальный, поэтому расширение не публикуется в PECL и подобных реестрах.
Перед скачиванием сверьтесь с разделом
[«Версии, на которых тестировалось»](../README.ru.md#версии-на-которых-тестировалось):
расширение собрано под конкретные версии PHP, Rust и серверов БД, и совместимость
гарантируется только с ними.

Версия не задаётся вручную — она берётся из
`Extension::REQUIRED_EXTENSION_VERSION` (версия, под которую собран PHP-пакет),
поэтому скачанный файл гарантированно проходит проверку при загрузке. Скачивается
файл релиза `https://github.com/sprust/sconcur/releases/download/v<версия>/sconcur.so`;
скользящего релиза `latest` нет, поэтому `.../releases/latest/download/...`
использовать нельзя.

Принимает локальный путь назначения (а также опциональные флаги `--skip-checksum` или `--help`/`-h`):

```sh
vendor/bin/sconcur-load ./ext             # каталог → <каталог>/sconcur.so
vendor/bin/sconcur-load ./ext/sconcur.so  # либо точный путь файла
```

- Заранее проверяет окружение: Linux, не-потокобезопасный (NTS) PHP 8.4,
  `x86_64`. Готовый бинарник также требует **glibc ≥ 2.34** (Debian 12+,
  Ubuntu 22.04+, RHEL 9+). Для других платформ, версий PHP, более старых
  дистрибутивов (Debian 11, Ubuntu 20.04) и Alpine Linux (`musl`) собирайте
  расширение локально через `ext/build.sh`.
- Если путь — существующий каталог, файл сохраняется как
  `<каталог>/sconcur.so`; иначе аргумент трактуется как полный путь файла.
- Каталог назначения должен существовать и быть доступен на запись (рядом с
  целевым файлом создаётся временный файл перед атомарным переименованием); если
  целевой файл уже существует, он также должен быть доступен на запись.
- Скачивает `sconcur.so.sha256` из того же релиза и проверяет `Content-Length` и
  SHA-256 перед атомарным переименованием уникального временного файла (флаг
  `--skip-checksum` предназначен только для старых релизов без `.sha256`). При
  ошибке, обрыве или несовпадении хеша временный файл удаляется.
- Загрузка идёт по HTTPS с явной проверкой TLS-сертификата и имени хоста;
  перенаправления GitHub на CDN выполняются автоматически, а любой статус кроме
  `200` — ошибка, файл не пишется. Права уже существующего файла сохраняются (для
  нового файла выставляются `0644`).
- Коды возврата: `0` — скачано, `1` — ошибка (неподдерживаемая платформа, нет
  аргумента, нет каталога, нет прав, неуспешный HTTP-статус, обрыв загрузки,
  несовпадение контрольной суммы). Сообщения об ошибках идут в `STDERR`.

После скачивания расширение включается флагом интерпретатора:

```sh
php -d extension=./ext/sconcur.so your-script.php
```

Либо положите его сразу в каталог расширений PHP и включите постоянно через
`.ini` — тогда флаг не нужен:

```dockerfile
RUN vendor/bin/sconcur-load "$(php-config --extension-dir)/sconcur.so" \
    && echo "extension=sconcur.so" > /usr/local/etc/php/conf.d/docker-php-ext-sconcur.ini
```

### Установка в образ до `composer install`

`bin/sconcur-load` — часть пакета и появляется только после установки
зависимостей. Чтобы положить расширение в системный каталог на более раннем этапе
сборки (ради кеширования слоёв), возьмите точную версию из `composer.lock` — он, в
отличие от `composer.json`, фиксирует разрешённую версию, а не ограничение — и
скачайте файл релиза напрямую. Копировать нужно только `composer.lock`, `vendor/` не
требуется:

```dockerfile
COPY composer.lock ./

RUN set -eux; \
    version="$(jq -r '.packages[] | select(.name=="sconcur/sconcur") | .version' composer.lock | sed 's/^v//')"; \
    base="https://github.com/sprust/sconcur/releases/download/v${version}"; \
    ext_dir="$(php-config --extension-dir)"; \
    curl -fSL --connect-timeout 10 --retry 3 -4 "${base}/sconcur.so" -o /tmp/sconcur.so; \
    curl -fSL --connect-timeout 10 --retry 3 -4 "${base}/sconcur.so.sha256" -o /tmp/sconcur.so.sha256; \
    (cd /tmp && sha256sum -c sconcur.so.sha256); \
    install -m 0644 /tmp/sconcur.so "${ext_dir}/sconcur.so"; \
    rm -f /tmp/sconcur.so /tmp/sconcur.so.sha256; \
    echo "extension=sconcur.so" > /usr/local/etc/php/conf.d/docker-php-ext-sconcur.ini
```

В `composer.lock` версия может лежать с префиксом `v` (`vX.Y.Z`), поэтому
ведущий `v` срезается и добавляется обратно в URL — иначе получится `vvX.Y.Z`. В
этом слое сборки нужны `jq` и `curl`.

## sconcur-status — проверить установку

Сообщает, загружено ли расширение `sconcur` и совпадает ли его версия с версией,
под которую собран пакет. По умолчанию печатает человекочитаемый отчёт, с `--json`
— одну машиночитаемую строку.

```sh
vendor/bin/sconcur-status
#   sconcur status
#     extension installed:  yes
#     package version:      X.Y.Z
#     extension version:    X.Y.Z
#     ready:                yes

vendor/bin/sconcur-status --json
#   {"extension_installed":true,"package_version":"X.Y.Z","extension_version":"X.Y.Z","ready":true}
```

Расширение должно быть включено для того же процесса, иначе скрипт его не увидит:
`php -d extension=./ext/sconcur.so vendor/bin/sconcur-status`.

Поля JSON: `extension_installed` — загружено ли расширение в текущем процессе;
`package_version` — версия, под которую собран пакет
(`Extension::REQUIRED_EXTENSION_VERSION`); `extension_version` — версия
загруженного расширения (`null`, если не загружено); `ready` — `true` только когда
расширение загружено и версия точно совпадает.

Код возврата — `0` при `ready=true` и `1` иначе, поэтому пайплайн может
ветвиться без парсинга вывода. На этом построен релизный CI: он пропускает
сборку дальше только при `ready` и ставит релизу тег `v<extension_version>`.

