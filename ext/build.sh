#!/usr/bin/env sh
#
# Builds the core into ext/build/sconcur.so, the extension the project loads.
#
# Two steps, where the retired Go build had one (cgo did both):
#   1. cargo builds src/ into a static archive (libsconcur_core.a);
#   2. gcc compiles the PHP glue (sconcur.c) and links it against that archive.
#
# Run inside the `php` container, which carries both toolchains and the PHP
# headers: `make ext-build`.
set -e

cd "$(dirname "$0")"

PHP_INCLUDES="-I/usr/local/include/php \
  -I/usr/local/include/php/main \
  -I/usr/local/include/php/TSRM \
  -I/usr/local/include/php/Zend \
  -I/usr/local/include/php/ext \
  -I/usr/local/include/php/ext/date/lib"

rm -f build/sconcur.so build/sconcur.o

cargo build --release

gcc -O2 -fPIC -std=gnu11 -fstack-protector-strong -D_FORTIFY_SOURCE=2 -Wall -Wextra -Wno-unused-parameter -c sconcur.c -o build/sconcur.o -Iinclude $PHP_INCLUDES

# The archive goes last: the linker resolves the glue's undefined symbols out of
# it. -ldl/-lm/-lpthread are what the Rust standard library asks for; the PHP
# symbols the glue uses are resolved at dlopen time against the running binary,
# so the shared object is deliberately left with them undefined.
#
# --version-script hides every internal C/Rust symbol so only PHP's module entry
# points are exported globally, avoiding symbol collisions under RTLD_GLOBAL.
# -z,nodelete pins the DSO against dlclose() while Tokio blocking threads finish.
gcc -shared -o build/sconcur.so \
  build/sconcur.o \
  target/release/libsconcur_core.a \
  -Wl,--version-script=sconcur.map \
  -Wl,-z,relro,-z,now \
  -Wl,-z,noexecstack \
  -Wl,-z,nodelete \
  -lpthread -ldl -lm

strip --strip-unneeded build/sconcur.so

echo "built: $(ls -la build/sconcur.so | awk '{print $5" bytes"}')"
