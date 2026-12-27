English | [Русский](cli.ru.md)

# CLI commands

The package installs two executables into `vendor/bin` (the `bin` section of
`composer.json`): `sconcur-load` and `sconcur-status`. From the repository they run as
`bin/<command>`, from a consumer application as `vendor/bin/<command>`. The worker
master has no command of its own: it is built in PHP, in the process that loaded the
application — see [Worker master](worker-master.md).

## sconcur-load — download the extension

Downloads the built extension `.so` from GitHub Releases. The project is
experimental, so the extension is not published in PECL or other registries. Before
downloading, check [Tested versions](../README.md#tested-versions): the extension
is built against specific versions of PHP, Rust and the database servers, and
compatibility is guaranteed only with them.

The version is not set manually — it comes from
`Extension::REQUIRED_EXTENSION_VERSION` (the version the PHP package is built
against), so the downloaded file is guaranteed to pass the check on load. The asset
`https://github.com/sprust/sconcur/releases/download/v<version>/sconcur.so` is
downloaded; there is no rolling `latest` release, so `.../releases/latest/download/...`
must not be used.

Takes the local destination path (plus optional `--skip-checksum` or `--help`/`-h`):

```sh
vendor/bin/sconcur-load ./ext             # a directory → <directory>/sconcur.so
vendor/bin/sconcur-load ./ext/sconcur.so  # or an exact file path
```

- Checks the runtime environment up-front: Linux, non-thread-safe (NTS) PHP 8.4,
  `x86_64`. The prebuilt binary also requires **glibc ≥ 2.34** (Debian 12+,
  Ubuntu 22.04+, RHEL 9+). Other platforms, PHP versions, older glibc
  distributions (Debian 11, Ubuntu 20.04), or Alpine Linux (`musl`) must build
  from `ext/build.sh`.
- If the path is an existing directory, the file is saved as
  `<directory>/sconcur.so`; otherwise the argument is treated as a full file path.
- The destination directory must exist and be writable (a temporary sibling file
  is created next to the target before atomic rename); if the target file already
  exists, it must also be writable.
- Downloads `sconcur.so.sha256` from the same release and verifies both
  `Content-Length` and the SHA-256 digest before atomically renaming a unique
  temporary file into place (pass `--skip-checksum` only for older releases without
  a `.sha256` asset). On error, truncation, or hash mismatch the temporary file is
  removed.
- Downloads over HTTPS with explicit TLS peer and hostname verification; GitHub
  redirects to the CDN are followed automatically, and any status other than `200`
  is an error with no file written. Permissions of an existing target file are
  preserved (new files are written with mode `0644`).
- Return codes: `0` — downloaded, `1` — error (unsupported platform, missing
  argument, missing directory, no permission, bad HTTP status, truncated download,
  checksum mismatch). Errors go to `STDERR`.

After downloading, enable the extension with an interpreter flag:

```sh
php -d extension=./ext/sconcur.so your-script.php
```

Or put it straight into PHP's extension directory and enable it permanently via
`.ini` — then the flag is not needed:

```dockerfile
RUN vendor/bin/sconcur-load "$(php-config --extension-dir)/sconcur.so" \
    && echo "extension=sconcur.so" > /usr/local/etc/php/conf.d/docker-php-ext-sconcur.ini
```

### Installing into the image before `composer install`

`bin/sconcur-load` is part of the package and appears only after dependencies are
installed. To place the extension into a system directory at an earlier build stage
(for layer caching), take the exact version from `composer.lock` — unlike
`composer.json`, it pins the resolved version rather than a constraint — and download
the asset directly. Only `composer.lock` needs to be copied, `vendor/` is not
required:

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

In `composer.lock` the version may carry a `v` prefix (`vX.Y.Z`), so the leading
`v` is stripped and added back in the URL — otherwise it becomes `vvX.Y.Z`. `jq`
and `curl` are required in this build layer.

## sconcur-status — check the installation

Reports whether the `sconcur` extension is loaded and whether its version matches
the version the package is built against. By default it prints a human-readable
report; with `--json` — a single machine-readable line.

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

The extension must be enabled for the same process, otherwise the script cannot see
it: `php -d extension=./ext/sconcur.so vendor/bin/sconcur-status`.

JSON fields: `extension_installed` — whether the extension is loaded in the current
process; `package_version` — the version the package is built against
(`Extension::REQUIRED_EXTENSION_VERSION`); `extension_version` — the version of the
loaded extension (`null` if not loaded); `ready` — `true` only when the extension
is loaded and its version exactly matches.

The return code is `0` when `ready=true` and `1` otherwise, so a pipeline can
branch without parsing the output. The release CI is built on this: it lets the
build through only when `ready` is true, and tags the release as
`v<extension_version>`.

