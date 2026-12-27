# План доведения SConcur до готовности к продакшену

Ветка: `fix/production-readiness` (от `master` `e87d0b60`, база `v0.18.2`).
Цель: закрыть все критические и средние замечания аудита готовности к продакшену
поэтапно, отдельным коммитом на каждый блок, с прохождением `make check`.

## Блок 1 — C-клей, жизненный цикл preemption и изоляция символов `.so`

- [ ] `ext/sconcur.c`: разоружать preemption и освобождать `sconcur_preemption_callback` в `PHP_RSHUTDOWN_FUNCTION` (устранение UAF между `RSHUTDOWN` и `MSHUTDOWN` / в PHP-FPM).
- [ ] `ext/src/lib.rs`: пробуждать и завершать (`join`) поток `sconcur-preempt` через `Condvar` при `preemptionDisarm()` (устранение гонки с `dlclose()`).
- [ ] `ext/sconcur.c`: добавить проверки `response == NULL` в `PHP_FUNCTION(ping)` и `PHP_FUNCTION(version)` перед `RETVAL_STRING`.
- [ ] `ext/sconcur.c`: валидировать/ограничивать преобразования `zend_long` → `int` (`quantum_ms`, `timeout_ms`, `max_results`) и брать GC-ссылку на `HashTable` в `sconcur_table_iterate()` на время итерации (защита от реэнтерабельности lazy-инициализаторов PHP 8.4).
- [ ] `ext/build.sh`: скрыть внутренние символы `sconcur.so` через linker version script (экспортировать только `get_module` и `sconcur_module_entry`), добавить `-Wl,-z,relro,-z,now` и `strip --strip-unneeded`.
- [ ] Добавить Rust-тесты для `preemptionArm`/`preemptionDisarm` (повторный цикл и чистое завершение потока) и проверить экспортируемые символы `ext/build/sconcur.so`.

## Блок 2 — Ядро PHP runtime: `State`, `Scheduler`, `WaitGroup`

- [ ] `src/State.php`, `src/Scheduler/Scheduler.php`, `src/WaitGroup.php`: перевести хранение контекста корутин с `spl_object_id(Fiber)` как ключа узла на монотонный `contextId` с подсчётом дочерних узлов (устранение межзапросной утечки контекста и бесконечного цикла при переиспользовании `Fiber` в `FiberPool`); для незарегистрированных фибр использовать `WeakMap` без утечек.
- [ ] `src/State.php`: убрать линейный скан `$fiberFlows` в `deleteFlow()` ($O(N^2)$ при завершении `WaitGroup`).
- [ ] `src/Scheduler/Scheduler.php`: в `unwindSpawned()` чистить дедлайны (`dropDeadline`), очередь переключений (`purgeSwitchedCoroutine`) и `$lastSwitchNs` перед возвратом фибры в `FiberPool`.
- [ ] `src/WaitGroup.php`: отклонять отрицательный `maxConcurrency` в конструкторе (`InvalidArgumentException` / кастомное исключение `SConcur\Exceptions\*`).
- [ ] Добавить feature-тесты на изоляцию контекста при переиспользовании `FiberPool`, отсутствие цикла предков, очистку дедлайнов в `unwindSpawned()` и валидацию `maxConcurrency`.

## Блок 3 — Укрепление HTTP-сервера (Rust + PHP)

- [ ] `ext/src/features/httpserver/server.rs`: читать тело запроса через `http_body_util::Limited` с жёстким лимитом `max_request_body` (защита от OOM на `Transfer-Encoding: chunked`), при ошибке чтения тела возвращать `400`/`408` вместо пустого `Vec::new()`.
- [ ] `ext/src/features/httpserver/server.rs`, `payloads.rs`: применить все 4 таймаута `ServePayload` (`read_header_timeout_ms`, `read_timeout_ms`, `write_timeout_ms`, `idle_timeout_ms`), ограничить чтение тела таймаутом и не блокировать слоты безлимитным чтением.
- [ ] `ext/src/features/httpserver/mod.rs`, `server.rs`: прокинуть `flow_ctx.cancelled()` в `serve_connection()`, отменять `stop_accepting` при отмене flow и принудительно прерывать оставшиеся задачи по истечении `shutdown_timeout_ms`.
- [ ] `src/Features/HttpServer/HttpServer.php`: обернуть `decodeRequest()` в `try/catch` (отвечать `400 Bad Request` вместо зависания до `504` на битом `Host`/URI), валидировать `Host`, проверять `FeatureExecutor::canAwait()` в `stream()` `finally`.
- [ ] `src/Features/HttpServer/Dto/LazyHeadersRequest.php`: материализовать `$pendingHeaders` перед `withUri()`, чтобы не перезатирать обновлённый `Host`.
- [ ] `src/Features/HttpServer/Dto/RequestBodyStream.php`: не глотать `FlowStoppedException` / `CoroutineTimeoutException` в `__toString()`.
- [ ] Добавить Rust-тесты и PHPUnit-тесты (chunked oversize `413`, битый `Host` → `400`, таймауты чтения, `LazyHeadersRequest::withUri()`).

## Блок 4 — SQL (MySQL и PostgreSQL): TLS, `pg_simple`, DSN и транзакции

- [ ] `ext/Cargo.toml`, `ext/Cargo.lock`: включить `tls-rustls-ring-webpki` для `sqlx`.
- [ ] `ext/src/features/sql/pg_simple.rs`: устранить утечку сессионных `PREPARE` на ошибках `EXECUTE`, исправить перенос строки перед `; EXECUTE` (чтобы `--`-комментарий не глотал выполнение), исправить экранирование `Binding::Bytes` и сложность `dollar_quote`.
- [ ] `ext/src/features/sql/dsn.rs`: исправить панику парсера MySQL DSN при `)` до `(`.
- [ ] `ext/src/features/sql/rows_state.rs`: привести ошибку look-ahead к единому формату `err_factory.by_text()`.
- [ ] `src/Features/Sql/Transaction.php`: проверять `FeatureExecutor::canAwait()` при очистке и не маскировать исходное исключение `commit()`/`rollback()` в `finally`.
- [ ] `src/Features/Sql/Results/RowsResult.php`: исправить `valid()` до `rewind()` и пропуск пустых промежуточных батчей.
- [ ] Добавить Rust-тесты и PHPUnit-тесты (невалидный MySQL DSN, PG `PREPARE` при ошибках и `--`-комментариях, `RowsResult`).

## Блок 5 — Клиенты и фичи: HTTP Client, Socket/WS, AMQP, Redis, MongoDB, Files

- [ ] Проброс `FlowStoppedException` перед `catch (Throwable)` в `HttpClient::sendRequest()`, `HttpClient::download()`, `SocketClient::connect()`, `WsClient::connect()`, `ResponseBodyStream::__toString()`.
- [ ] HTTP Client (`ext/src/features/httpclient/`, `src/Features/HttpClient/`):
  - `RequestParams::verify_tls` по умолчанию `true` (fail-closed);
  - ограничить размер кеша `Clients`;
  - в `download()` применять `max_response_body`, `response_header_timeout_ms`, отмену `task.context().cancelled()` и удалять недописанный файл только в режиме `Create`;
  - добавить `CancellationToken` в `ResponseState` (отмена до `lock()` в `close()`);
  - валидация числовых параметров в `HttpClientOptions`.
- [ ] WebSocket и Socket (`ext/src/features/ws*`, `socket*`, `ext/src/socket/frame.rs`, `src/Features/Socket/`):
  - обернуть отправку `Frame::close` в `write_timeout` в `wsserver` и `wsclient`;
  - учитывать `pending.closed.cancelled()` в таймированном чтении `wsclient`;
  - таймаут чтения заголовков при WS-upgrade и ограничение числа ожидающих соединений;
  - проверка `u32::try_from(payload.len())` в `socket::frame::write_frame`;
  - `AbstractConnection::close()` с проверкой `FeatureExecutor::canAwait()` и `__destruct()` для очистки на sync-пути;
  - не включать сырой URL с секретами в исключение `WsClient::connect()`.
- [ ] AMQP (`src/Features/Amqp/`, `ext/src/features/amqp/`):
  - обернуть вызов `$onError` в `try/catch` внутри `QueueConsumer::reportFailure()`, чтобы не пропускать `settle()`;
  - не включать сырой DSN с паролем в исключение `ConnectionOptions::fromDsn()`;
  - таймаут на cleanup `channel.close()` в `ext/src/features/amqp/channels.rs`;
  - вынести чтение TLS-файлов в `ext/src/features/amqp/connections.rs` на `tokio::fs`;
  - проверять `FeatureExecutor::canAwait()` в `Amqp\Connection::close()`.
- [ ] Redis, MongoDB, Files и `Flows`:
  - `ext/src/features/redis/dsn.rs`: не возвращать сырой DSN с паролем в ошибке неподдерживаемой схемы;
  - `ext/src/flows/flows.rs`: ограничить размер `Flows::pool`;
  - `ext/src/features/files/`: `.take(max_read_bytes + 1)` в `read_file`, `Budget` в `write_atomic`, криптостойкая энтропия для временных имён, `canAwait()` в `FileWriter::close()`;
  - `ext/src/features/mongodb/`: учёт таймаутов и отмены flow при коннекте/командах/закрытии курсора, лимит кеша `Clients`;
  - `src/Features/Mongodb/Payloads/BulkWritePayloadParameters.php`: закрыть 3 `TODO` (валидация и опции), `IteratorResult::valid()` до `rewind()` и пустые батчи, закрыть `markTestIncomplete()` в `MongodbFieldsOrderBulkWriteUpdateOneTest.php`;
  - добавить `#[\SensitiveParameter]` на конструкторы с DSN/паролями/токенами.
- [ ] Добавить Rust-тесты и PHPUnit-тесты по ключевым исправлениям блока.

## Блок 6 — WorkerMaster и Telemetry (`PanelServer`, `Collector`, `WorkerProcess`, `MasterControl`)

- [ ] `src/Worker/WorkerProcess.php`: ограничить объём чтения в `readAvailable()` за один тик (защита `WorkerMaster` от зависания и OOM при шумном воркере).
- [ ] `src/Worker/WorkerMaster.php`: при неожиданном исключении в `runSupervisor()` останавливать и собирать уже запущенных воркеров; создавать `runtimeDir` с правами `0o700`.
- [ ] `src/Telemetry/Collector.php`: выставлять `umask(0o177)` вокруг `stream_socket_server()` (устранение TOCTOU-окна прав unix-сокета).
- [ ] `src/Telemetry/PanelServer.php`, `src/Telemetry/Render/HtmlRenderer.php`, `src/Worker/WorkerMaster.php`:
  - добавить параметр `panelHost` (по умолчанию `127.0.0.1` для безопасного старта);
  - добавить таймаут чтения/простоя для клиентских соединений;
  - обрабатывать `$written === 0` в `onWritable()` как разрыв (устранение 100% CPU spin);
  - убрать plaintext-токен из `<meta http-equiv="refresh">` URL.
- [ ] `src/Worker/MasterControl.php`: корректно обрабатывать ошибку прав доступа при `fopen` в `isRunning()`.
- [ ] `src/Telemetry/Render/PrometheusRenderer.php`: исправить тип метрики `sconcur_group_watchdog_kills_total` с `gauge` на `counter`.
- [ ] Добавить PHPUnit-тесты для `WorkerProcess`, `PanelServer`, `Collector`, `PrometheusRenderer`.

## Блок 7 — Дистрибуция, CI, версии, документация и полный `make check`

- [ ] `bin/sconcur-load`: проверка SHA-256 контрольной суммы, проверка `Content-Length`, уникальный временный файл, проверка ОС/архитектуры/ZTS/версии PHP, чистая ошибка при отсутствии autoloader.
- [ ] `bin/sconcur-status`: убрать ведущий `\`, чистая ошибка при отсутствии autoloader.
- [ ] `.github/workflows/release.yml`: запускать проверки на `pull_request` в `master` (без публикации релиза), генерировать и публиковать `sconcur.so.sha256` вместе с `sconcur.so`.
- [ ] `composer.json`: согласовать ограничение PHP с реально собираемым ABI (`~8.4.0`).
- [ ] Синхронно поднять версию до `0.18.3` в 4 источниках (`ext/src/lib.rs`, `ext/Cargo.toml`, `src/Connection/Extension.php`, `composer.json`) и обновить lock-файлы.
- [ ] Обновить двуязычную документацию (`README.md`/`.ru.md`, `docs/http-server.md`/`.ru.md`, `docs/admin-stats.md`/`.ru.md`, `docs/coroutine-timeout.md`/`.ru.md`, `docs/coroutine-context.md`/`.ru.md`, `docs/cli.md`/`.ru.md`, `docs/mysql.md`/`.ru.md`, `docs/pgsql.md`/`.ru.md`, `docs/http-client.md`/`.ru.md`) и `.ai/README.md`.
- [ ] Прогнать полный `make check` (`cs-fixer-check`, `php-stan`, `ext-build`, `ext-test`, `ext-check`, `test`) и подтвердить прохождение всех проверок.
