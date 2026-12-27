# План доведения SConcur до готовности к продакшену

Ветка: `fix/production-readiness` (от `master` `e87d0b60`, база `v0.18.2`).
Цель: закрыть все критические и средние замечания аудита готовности к продакшену
поэтапно, отдельным коммитом на каждый блок, с прохождением `make check`.

## Блок 1 — C-клей, жизненный цикл preemption и изоляция символов `.so`

- [x] `ext/sconcur.c`: разоружать preemption и освобождать `sconcur_preemption_callback` в `PHP_RSHUTDOWN_FUNCTION` (устранение UAF между `RSHUTDOWN` и `MSHUTDOWN` / в PHP-FPM).
- [x] `ext/src/lib.rs`: пробуждать и завершать (`join`) поток `sconcur-preempt` через `Condvar` при `preemptionDisarm()` (устранение гонки с `dlclose()`).
- [x] `ext/sconcur.c`: добавить проверки `response == NULL` в `PHP_FUNCTION(ping)` и `PHP_FUNCTION(version)` перед `RETVAL_STRING`.
- [x] `ext/sconcur.c`: валидировать/ограничивать преобразования `zend_long` → `int` (`quantum_ms`, `timeout_ms`, `max_results`) и брать GC-ссылку на `HashTable` в `sconcur_table_iterate()` на время итерации (защита от реэнтерабельности lazy-инициализаторов PHP 8.4).
- [x] `ext/build.sh`: скрыть внутренние символы `sconcur.so` через linker version script (экспортировать только `get_module` и `sconcur_module_entry`), добавить `-Wl,-z,relro,-z,now` и `strip --strip-unneeded`.
- [x] Добавить Rust-тесты для `preemptionArm`/`preemptionDisarm` (повторный цикл и чистое завершение потока) и проверить экспортируемые символы `ext/build/sconcur.so`.

## Блок 2 — Ядро PHP runtime: `State`, `Scheduler`, `WaitGroup`

- [x] `src/State.php`, `src/Scheduler/Scheduler.php`, `src/WaitGroup.php`: перевести хранение контекста корутин с `spl_object_id(Fiber)` как ключа узла на монотонный `contextId` с подсчётом дочерних узлов (устранение межзапросной утечки контекста и бесконечного цикла при переиспользовании `Fiber` в `FiberPool`); для незарегистрированных фибр использовать `WeakMap` без утечек.
- [x] `src/State.php`: убрать линейный скан `$fiberFlows` в `deleteFlow()` ($O(N^2)$ при завершении `WaitGroup`).
- [x] `src/Scheduler/Scheduler.php`: в `unwindSpawned()` чистить дедлайны (`dropDeadline`), очередь переключений (`purgeSwitchedCoroutine`) и `$lastSwitchNs` перед возвратом фибры в `FiberPool`.
- [x] `src/WaitGroup.php`: отклонять отрицательный `maxConcurrency` в конструкторе (`InvalidArgumentException` / кастомное исключение `SConcur\Exceptions\*`).
- [x] Добавить feature-тесты на изоляцию контекста при переиспользовании `FiberPool`, отсутствие цикла предков, очистку дедлайнов в `unwindSpawned()` и валидацию `maxConcurrency`.

## Блок 3 — Укрепление HTTP-сервера (Rust + PHP)

- [x] `ext/src/features/httpserver/server.rs`: читать тело запроса через `http_body_util::Limited` с жёстким лимитом `max_request_body` (защита от OOM на `Transfer-Encoding: chunked`), при ошибке чтения тела возвращать `400`/`408` вместо пустого `Vec::new()`.
- [x] `ext/src/features/httpserver/server.rs`, `payloads.rs`: применить все 4 таймаута `ServePayload` (`read_header_timeout_ms`, `read_timeout_ms`, `write_timeout_ms`, `idle_timeout_ms`), ограничить чтение тела таймаутом и не блокировать слоты безлимитным чтением.
- [x] `ext/src/features/httpserver/mod.rs`, `server.rs`: прокинуть `flow_ctx.cancelled()` в `serve_connection()`, отменять `stop_accepting` при отмене flow и принудительно прерывать оставшиеся задачи по истечении `shutdown_timeout_ms`.
- [x] `src/Features/HttpServer/HttpServer.php`: обернуть `decodeRequest()` в `try/catch` (отвечать `400 Bad Request` вместо зависания до `504` на битом `Host`/URI), валидировать `Host`, проверять `FeatureExecutor::canAwait()` в `stream()` `finally`.
- [x] `src/Features/HttpServer/Dto/LazyHeadersRequest.php`: материализовать `$pendingHeaders` перед `withUri()`, чтобы не перезатирать обновлённый `Host`.
- [x] `src/Features/HttpServer/Dto/RequestBodyStream.php`: не глотать `FlowStoppedException` / `CoroutineTimeoutException` в `__toString()`.
- [x] Добавить Rust-тесты и PHPUnit-тесты (chunked oversize `413`, битый `Host` → `400`, таймауты чтения, `LazyHeadersRequest::withUri()`).

## Блок 4 — SQL (MySQL и PostgreSQL): TLS, `pg_simple`, DSN и транзакции

- [x] `ext/Cargo.toml`, `ext/Cargo.lock`: включить `tls-rustls-ring-webpki` для `sqlx`.
- [x] `ext/src/features/sql/pg_simple.rs`: устранить утечку сессионных `PREPARE` на ошибках `EXECUTE`, исправить перенос строки перед `; EXECUTE` (чтобы `--`-комментарий не глотал выполнение), исправить экранирование `Binding::Bytes` и сложность `dollar_quote`.
- [x] `ext/src/features/sql/dsn.rs`: исправить панику парсера MySQL DSN при `)` до `(`.
- [x] `ext/src/features/sql/rows_state.rs`: привести ошибку look-ahead к единому формату `err_factory.by_text()`.
- [x] `src/Features/Sql/Transaction.php`: проверять `FeatureExecutor::canAwait()` при очистке и не маскировать исходное исключение `commit()`/`rollback()` в `finally`.
- [x] `src/Features/Sql/Results/RowsResult.php`: исправить `valid()` до `rewind()` и пропуск пустых промежуточных батчей.
- [x] Добавить Rust-тесты и PHPUnit-тесты (невалидный MySQL DSN, PG `PREPARE` при ошибках и `--`-комментариях, `RowsResult`).

## Блок 5 — Клиенты и фичи: HTTP Client, Socket/WS, AMQP, Redis, MongoDB, Files

- [x] Проброс `FlowStoppedException` перед `catch (Throwable)` в `HttpClient::sendRequest()`, `HttpClient::download()`, `SocketClient::connect()`, `WsClient::connect()`, `ResponseBodyStream::__toString()`.
- [x] HTTP Client (`ext/src/features/httpclient/`, `src/Features/HttpClient/`):
  - `RequestParams::verify_tls` по умолчанию `true` (fail-closed);
  - ограничить размер кеша `Clients`;
  - в `download()` применять `max_response_body`, `response_header_timeout_ms`, отмену `task.context().cancelled()` и удалять недописанный файл только в режиме `Create`;
  - добавить `CancellationToken` в `ResponseState` (отмена до `lock()` в `close()`);
  - валидация числовых параметров в `HttpClientOptions`.
- [x] WebSocket и Socket (`ext/src/features/ws*`, `socket*`, `ext/src/socket/frame.rs`, `src/Features/Socket/`):
  - обернуть отправку `Frame::close` в `write_timeout` в `wsserver` и `wsclient`;
  - учитывать `pending.closed.cancelled()` в таймированном чтении `wsclient`;
  - таймаут чтения заголовков при WS-upgrade и ограничение числа ожидающих соединений;
  - проверка `u32::try_from(payload.len())` в `socket::frame::write_frame`;
  - `AbstractConnection::close()` с проверкой `FeatureExecutor::canAwait()` и `__destruct()` для очистки на sync-пути;
  - не включать сырой URL с секретами в исключение `WsClient::connect()`.
- [x] AMQP (`src/Features/Amqp/`, `ext/src/features/amqp/`):
  - обернуть вызов `$onError` в `try/catch` внутри `QueueConsumer::reportFailure()`, чтобы не пропускать `settle()`;
  - не включать сырой DSN с паролем в исключение `ConnectionOptions::fromDsn()`;
  - таймаут на cleanup `channel.close()` в `ext/src/features/amqp/channels.rs`;
  - вынести чтение TLS-файлов в `ext/src/features/amqp/connections.rs` на `tokio::fs`;
  - проверять `FeatureExecutor::canAwait()` в `Amqp\Connection::close()`.
- [x] Redis, MongoDB, Files и `Flows`:
  - `ext/src/features/redis/dsn.rs`: не возвращать сырой DSN с паролем в ошибке неподдерживаемой схемы;
  - `ext/src/flows/flows.rs`: ограничить размер `Flows::pool`;
  - `ext/src/features/files/`: `.take(max_read_bytes + 1)` в `read_file`, `Budget` в `write_atomic`, криптостойкая энтропия для временных имён, `canAwait()` в `FileWriter::close()`;
  - `ext/src/features/mongodb/`: учёт таймаутов и отмены flow при коннекте/командах/закрытии курсора, лимит кеша `Clients`;
  - `src/Features/Mongodb/Payloads/BulkWritePayloadParameters.php`: закрыть 3 `TODO` (валидация и опции), `IteratorResult::valid()` до `rewind()` и пустые батчи, закрыть `markTestIncomplete()` в `MongodbFieldsOrderBulkWriteUpdateOneTest.php`;
  - добавить `#[\SensitiveParameter]` на конструкторы с DSN/паролями/токенами.
- [x] Добавить Rust-тесты и PHPUnit-тесты по ключевым исправлениям блока.

## Блок 6 — WorkerMaster и Telemetry (`PanelServer`, `Collector`, `WorkerProcess`, `MasterControl`)

- [x] `src/Worker/WorkerProcess.php`: ограничить объём чтения в `readAvailable()` за один тик (защита `WorkerMaster` от зависания и OOM при шумном воркере).
- [x] `src/Worker/WorkerMaster.php`: при неожиданном исключении в `runSupervisor()` останавливать и собирать уже запущенных воркеров; создавать `runtimeDir` с правами `0o700`.
- [x] `src/Telemetry/Collector.php`: выставлять `umask(0o177)` вокруг `stream_socket_server()` (устранение TOCTOU-окна прав unix-сокета).
- [x] `src/Telemetry/PanelServer.php`, `src/Telemetry/Render/HtmlRenderer.php`, `src/Worker/WorkerMaster.php`:
  - добавить параметр `panelHost` (по умолчанию `127.0.0.1` для безопасного старта);
  - добавить таймаут чтения/простоя для клиентских соединений;
  - обрабатывать `$written === 0` в `onWritable()` как разрыв (устранение 100% CPU spin);
  - убрать plaintext-токен из `<meta http-equiv="refresh">` URL.
- [x] `src/Worker/MasterControl.php`: корректно обрабатывать ошибку прав доступа при `fopen` в `isRunning()`.
- [x] `src/Telemetry/Render/PrometheusRenderer.php`: исправить тип метрики `sconcur_group_watchdog_kills_total` с `gauge` на `counter`.
- [x] Добавить PHPUnit-тесты для `WorkerProcess`, `PanelServer`, `Collector`, `PrometheusRenderer`.

## Блок 7 — Дистрибуция, CI, версии, документация и полный `make check`

- [x] `bin/sconcur-load`: проверка SHA-256 контрольной суммы, проверка `Content-Length`, уникальный временный файл, проверка ОС/архитектуры/ZTS/версии PHP, чистая ошибка при отсутствии autoloader.
- [x] `bin/sconcur-status`: убрать ведущий `\`, чистая ошибка при отсутствии autoloader.
- [x] `.github/workflows/release.yml`: запускать проверки на `pull_request` в `master` (без публикации релиза), генерировать и публиковать `sconcur.so.sha256` вместе с `sconcur.so`.
- [x] `composer.json`: согласовать ограничение PHP с реально собираемым ABI (`~8.4.0`).
- [x] Синхронно поднять версию до `0.18.3` в 4 источниках (`ext/src/lib.rs`, `ext/Cargo.toml`, `src/Connection/Extension.php`, `composer.json`) и обновить lock-файлы.
- [x] Обновить двуязычную документацию (`README.md`/`.ru.md`, `docs/http-server.md`/`.ru.md`, `docs/admin-stats.md`/`.ru.md`, `docs/cli.md`/`.ru.md`) и исправить Dockerfiles (`libtool` + `mongodb/mongodb-extension:1.21.16`).
- [x] Прогнать полный `make check` (`cs-fixer-check`, `php-stan`, `ext-build`, `ext-test`, `ext-check`, `test`) и подтвердить прохождение всех проверок.

## Проход 2 — Закрытие замечаний повторного аудита

### Блок 8 — C FFI, жизненный цикл shutdown, preemption и логгер
- [x] `ext/sconcur.c`, `ext/src/lib.rs`: snapshot `HashTable` в `sconcur_object_iterate()` (`zend_array_dup`) и чтение метаданных `is_list`/`is_plain`/`class` до рекурсии `read_entries()` (устранение UAF на PHP 8.4 lazy objects).
- [x] `ext/sconcur.c`, `ext/src/core.rs`, `ext/src/logger/mod.rs`, `ext/build.sh`: остановка и `join` потока `sconcur-log` + `destroy()` в `MSHUTDOWN` (`shutdownRuntime`), флаг линковщика `-Wl,-z,nodelete`, `-fstack-protector-strong -D_FORTIFY_SOURCE=2 -Wall -Wextra -Wl,-z,noexecstack`.
- [x] `ext/include/sconcur_core.h`, `ext/sconcur.c`, `ext/src/lib.rs`: бинарно-безопасная передача длин для `ping`, `next`, `*StopAccepting`, `amqpStopConsuming`, `amqpReopenConsumer`; замена `\0` в `malloc_cstring`; защита от `length == 0` в `sconcur_value_class`.
- [x] `ext/src/lib.rs`, `ext/sconcur.c`: `BlockingWaitGuard` (RAII `Drop`), fork-безопасный `PreemptionControl` (`AtomicPtr` + `AtomicU32`), локальная копия callback + реентрантность в `sconcur_interrupt_function`, проверки `process::is_master()` в `next`/`wait*`/`preemptionArm`.
- [x] `ext/src/logger/mod.rs`: корректный `sanitize()` по `chars()` с сохранением UTF-8 и экранированием C0/C1 control chars.

### Блок 9 — SQL (PostgreSQL/MySQL) и итераторы результатов
- [x] `ext/src/features/sql/pg_simple.rs`: закрыт пробой `dollar_quote()` на суффиксах `$sc+` в конце строки + unit/feature-тесты.
- [x] `ext/src/features/sql/drivers.rs`, `transactions.rs`: `PgPreparedGuard` (detach + close при отмене/таймауте/раннем `break`), дочитывание `stream` перед `DEALLOCATE`, предрегистрация `pending_deallocate` в транзакциях и detach при сбое `COMMIT`/`ROLLBACK`/`DEALLOCATE`.
- [x] `ext/src/features/sql/dsn.rs`: поддержка `ssl-ca` и защита значений `session_variables` от SQL-инъекции.
- [x] `src/Features/Sql/Results/RowsResult.php`, `src/Features/Mongodb/Results/IteratorResult.php`, `src/Features/Redis/Results/ScanResult.php`: при ошибке `rewind()` итератор остаётся в состоянии `valid() === false`.
- [x] `src/Features/Sql/Connection.php`, `src/Features/Mongodb/Connection/Client.php`: `??` вместо `?:` для `timeoutMs`.

### Блок 10 — TCP/HTTP/WS серверы, фрейминг и пути размотки (unwind)
- [x] `ext/src/socket/frame.rs`: инкрементальное чтение крупных фреймов (`INITIAL_FRAME_CAPACITY = 64 KiB`) против 4-байтовой OOM-амплификации.
- [x] `ext/src/features/httpserver/server.rs`, `wsserver/mod.rs`, `socketserver/mod.rs`: backoff на ошибках `accept()` (`EMFILE`/`ENFILE`), лимит соединений до `accept()`, исправление порядка `active_requests`/таймаутов/слотов, `Connection: close` и `flow_ctx`-отмена в WS pre-upgrade.
- [x] `ext/src/features/httpserver/server.rs`, `mod.rs`: отправка `command.done` в `build_response`, `head.done` после валидации в `stream_response`, сохранение `request_id` при `Full` в `respond_detached`, таймаут на `requests.send()`, защита `WriteTimeoutStream` от slow-read.
- [x] `ext/src/features/wsserver/mod.rs`, `wsclient/mod.rs`: проверка схемы в `origin_allowed` для полных URL, `write_timeout` на `send_obligated` (Pong/Close), отмена `closed` при выходе `read_loop` (с grace для буферизованных сообщений).
- [x] `src/Features/FeatureExecutor.php`, `HttpServer.php`, `Scheduler.php`, `WaitGroup.php`, `SocketServer.php`, `WsServer.php`, `AbstractConnection.php`, `QueueConsumer.php`, `RetrySchedule.php`: `!static::canAwait()` в `execNoResult()`, `clearSuspending()` в `finally`, обработка исключений `$body->__toString()`, проброс `FlowStoppedException` во всех error-хуках, `close()` и `RetrySchedule`.

### Блок 11 — HTTP Client, Files, MongoDB, Scheduler и WaitGroup
- [x] `ext/src/features/httpclient/response_state.rs`, `mod.rs`: устранение дедлока отмены в `ResponseState::send()`, отмена стримингового upload по `task.context()`, устранение TOCTOU в `download()` через `create_new(true)`.
- [x] `ext/src/features/files/read_state.rs`, `content.rs`, `meta.rs`: проверка `max_line_bytes` на полных и EOF-строках внутри одного буфера; `random_u64()` в `temporary_sibling()`.
- [x] `ext/src/features/mongodb/mod.rs`, `states.rs`: per-batch таймаут на `CursorState::next()`.
- [x] `src/Scheduler/Scheduler.php`, `src/WaitGroup.php`, внутренние DTO: защита от переполнения int в `computeDeadlineNs()`, флаг `$stopped` в `WaitGroup::__destruct()`, `#[SensitiveParameter]` на внутренних payload DTO.

### Блок 12 — WorkerMaster, Telemetry, PanelServer, CLI, CI, Docker и документация
- [x] `src/Telemetry/TelemetryRuntime.php`, `Collector.php`, `Snapshot.php`, `PanelServer.php`: цикл с монотонным дедлайном и защитой от `stream_select() === false` busy-spin; `Collector::MAX_CONNECTIONS = 256` и `sweepIdleConnections()`; скалярная валидация `Snapshot`; IPv6-скобки, case-insensitive `Bearer`, security-заголовки в `PanelServer`.
- [x] `src/Worker/WorkerMaster.php`, `MasterControl.php`: цикл `reapAndLog()` после `SIGKILL` в `stopRemainingWorkers()`; запуск телеметрии до `buildPools()` и проверка `isEnabled()`; валидация `$name` в `MasterControl`.
- [x] `bin/sconcur-load`, `.github/workflows/release.yml`, `docker/*/Dockerfile`, двуязычная документация: строгий разбор аргументов, `--help`, лимит чтения `.sha256`, сохранение прав `0644`, явный `ssl` verify; `bin/**` и минимальные права в CI; `COPY --from=composer:2`; актуализация `README*` (`GLIBC_2.34`, `pcntl_fork`), `docs/websocket-server*`, `docs/http-client*`, `docs/worker-master*`, `docs/cli*`.

## Проход 3 — Финальное закрытие замечаний 3-го аудита

- [x] `.github/workflows/release.yml`: вынесена публикация релиза в отдельную job `release` со статическим `permissions: { contents: write }` (устранено невалидное выражение `${{ ... }}` в `permissions:`).
- [x] `ext/sconcur.c`: исправлено восстановление `sconcur_preempting_fiber` / `sconcur_preempting_main` для FIFO-переключения фибр (очистка только владельцем слота, без отката к `previous_fiber`).
- [x] `ext/src/features/socketserver/mod.rs`, `ext/src/socket/message_state.rs`: вызов `pending.close()` после цикла записи и `read_stopped.cancel()` в `MessageState::close()` (устранена утечка TCP FD/задачи при закрытии с `readTimeoutMs = 0`).
- [x] `ext/src/features/httpserver/server.rs`: перенос `active_requests` обратно до `slots.acquire_owned()` (исключён обрыв запросов в очереди по `idle_expired`) и явный `builder.header_read_timeout(timeouts.read_header)` (отключает дефолт 30s в hyper при `0`).
- [x] `ext/src/features/sql/transactions.rs`, `drivers.rs`, `dsn.rs`: `PgPreparedGuard` в `TransactionSession::finalize()`, отсутствие повторного `DEALLOCATE` после чисто дочитанного simple-query на early-break, запрет `#` в `session_value()`.
- [x] `ext/src/features/wsserver/mod.rs`, `src/Features/HttpServer/HttpServer.php`, `WorkerMaster.php`, `bin/sconcur-load`, `RowsResult.php`, `IteratorResult.php`: отказ на не-UTF-8 `Origin`, защищённый `$fallback->getBody()->__toString()`, `..` в `WorkerMaster::$name`, обязательная проверка `is_writable($targetDirectory)`, `$isFinished = true` при ошибке в `next()`.
- [x] `ext/src/features/httpserver/server.rs`, `docs/cli*.md`, `src/Features/Redis/Results/ScanResult.php`, `Subscription.php`: `GuardedBody` удерживает `ActiveRequestGuard` и слот `maxConcurrency` на весь срок стримингового ответа (`WriteKind::Head`), синхронизировано описание прав каталога в `docs/cli*.md`, `$isFinished`/`$finished = true` при любой ошибке в `ScanResult::pullBatch()` и `Subscription::pull()`.
