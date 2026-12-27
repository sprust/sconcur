FROM php:8.4.15-zts-bookworm

RUN docker-php-ext-install -j2 pcntl

COPY probe-native.a /tmp/probe-native.a
COPY probe.c /tmp/probe.c
RUN gcc -O2 -fPIC -std=gnu11 -DZEND_ENABLE_STATIC_TSRMLS_CACHE=1 \
      $(php-config --includes) -shared /tmp/probe.c /tmp/probe-native.a \
      -lpthread -ldl -lm -o /usr/local/lib/sconcur_thread_probe.so && \
    rm /tmp/probe.c /tmp/probe-native.a

COPY *.php /probe/
WORKDIR /probe
ENTRYPOINT ["php", "-n", "-d", "extension=pcntl", "-d", "extension=/usr/local/lib/sconcur_thread_probe.so"]
CMD ["/probe/run.php"]
