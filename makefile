MAKEFLAGS += --no-print-directory

DOCKER_COMPOSE = docker compose
PHP_CLI = $(DOCKER_COMPOSE) exec php
# The extension every target, benchmark and test harness loads: the Rust core.
# Absolute in the container's path shape, because it is handed to subprocesses
# that do not share this one's working directory (the server harnesses spawn
# their worker with proc_open).
#
# Overridable, so a target can be pointed at another build without a second copy
# of each recipe:
#   make bench-mongodb-aggregate SCONCUR_EXT=/path/to/sconcur.so
SCONCUR_EXT ?= /sconcur/ext/build/sconcur.so

# Exported so the targets that run a script on the host (the load benchmarks)
# pass the same choice down instead of each recipe repeating it.
export SCONCUR_EXT

# Every target that loads the extension also puts the choice into the container's
# environment: the harnesses that spawn a worker of their own read SCONCUR_EXT,
# and without it a run would load one build in the PHPUnit process and another in
# the process doing the work.
PHP_CLI_EXT = $(DOCKER_COMPOSE) exec -e SCONCUR_EXT=$(SCONCUR_EXT) php
PHP_EXT = $(PHP_CLI_EXT) php -d extension=$(SCONCUR_EXT)

# Master control inside the `servers` container: one master runs there under
# supervisor (tests/servers/worker/master.php), holding the three servers and the
# RabbitMQ consumers as a group each. A command names it by its config, through
# MasterControl (tests/servers/worker/control.php).
SERVERS_CONTROL = $(DOCKER_COMPOSE) exec servers php /sconcur/tests/servers/worker/control.php
SERVERS_CONFIG = /sconcur/config/sconcur.servers.config.json

env-copy:
	cp -i .env.example .env

build:
	$(DOCKER_COMPOSE) build

setup:
	make stop
	make build
	make up
	make composer c=i
	make ext-build

up:
	$(DOCKER_COMPOSE) up -d --wait

stop:
	$(DOCKER_COMPOSE) stop --timeout=3

down:
	$(DOCKER_COMPOSE) down --timeout=3

restart:
	make stop
	make up

# Rebuilds the extension and recreates the `servers` container.
servers-restart:
	make ext-build
	$(DOCKER_COMPOSE) up -d --build --force-recreate servers

servers-status:
	$(SERVERS_CONTROL) status $(SERVERS_CONFIG)

servers-stop:
	$(SERVERS_CONTROL) stop $(SERVERS_CONFIG)

bash-php:
	$(DOCKER_COMPOSE) exec php bash

bash-php-remote:
	$(DOCKER_COMPOSE) run -it --rm php bash

composer:
	$(PHP_CLI) composer ${c}

php-stan:
	$(PHP_CLI) ./vendor/bin/phpstan analyse \
		--memory-limit=1G

cs-fixer-check:
	$(PHP_CLI) ./vendor/bin/php-cs-fixer fix --config cs-fixer.dist.php --dry-run --diff --verbose

cs-fixer-fix:
	$(PHP_CLI) ./vendor/bin/php-cs-fixer fix --config cs-fixer.dist.php --verbose

check:
	make cs-fixer-check
	make php-stan
	make ext-build
	make ext-test
	make ext-check
	make test

status:
	$(PHP_EXT) bin/sconcur-status ${c}

bench-fork-group:
	$(PHP_EXT) tests/benchmarks/runtime/fork-group.php $(c)

# Isolated ZTS experiment: the production NTS extension is never loaded here.
THREAD_PROBE_IMAGE ?= sconcur-php-threads-probe
THREAD_PROBE_CPUS ?= 2
THREAD_PROBE_SOAK_ROUNDS ?= 1000

bench-php-threads-build:
	mkdir -p .bench-runs/php-threads-build .bench-runs/php-threads-context .bench-runs/php-threads
	$(PHP_CLI) sh -c 'cd /sconcur/ext/bench/php-threads/native && CARGO_TARGET_DIR=/sconcur/.bench-runs/php-threads-build cargo build --release --locked'
	cp ext/bench/php-threads/Dockerfile ext/bench/php-threads/probe.c ext/bench/php-threads/*.php .bench-runs/php-threads-context/
	cp .bench-runs/php-threads-build/release/libsconcur_thread_probe_native.a .bench-runs/php-threads-context/probe-native.a
	docker build -t $(THREAD_PROBE_IMAGE) .bench-runs/php-threads-context

bench-php-threads-native-test:
	$(PHP_CLI) sh -c 'cd /sconcur/ext/bench/php-threads/native && CARGO_TARGET_DIR=/sconcur/.bench-runs/php-threads-build cargo test --locked'

bench-php-threads: bench-php-threads-build
	timeout --kill-after=5 120 docker run --rm --cpus=$(THREAD_PROBE_CPUS) \
		-e PROBE_SOAK_ROUNDS=$(THREAD_PROBE_SOAK_ROUNDS) \
		-v "$(CURDIR)/.bench-runs/php-threads:/results" $(THREAD_PROBE_IMAGE)

# The suites `make test` runs. Overridable, so a run can be narrowed to one
# directory without a target of its own.
TEST_PATHS = tests

# --log-junit persists the failing test's name for the rare flaky failure that
# only fires on the first run after heavy host activity. A failed run's report is
# copied to .phpunit-failed/ (gitignored, survives restarts) with a timestamped
# name, so a one-off failure is never lost to the next run overwriting
# /tmp/sconcur-phpunit.xml. The stale report is removed up front: phpunit
# writes the XML at the end of the run, so a run that dies before that
# (a native segfault) would otherwise preserve the PREVIOUS run's report
# under a fresh timestamp — evidence pointing at the wrong test.
test:
	$(PHP_CLI) sh -c 'rm -f /tmp/sconcur-phpunit.xml'
	$(PHP_EXT) vendor/bin/phpunit \
		-d memory_limit=512M \
		--log-junit /tmp/sconcur-phpunit.xml \
		--colors=auto \
		--testdox \
		--display-incomplete \
		--display-skipped \
		--display-deprecations \
		--display-phpunit-deprecations \
		--display-errors \
		--display-notices \
		--display-warnings \
		$(TEST_PATHS) ${c} || ( \
			$(PHP_CLI) sh -c 'mkdir -p .phpunit-failed && cp /tmp/sconcur-phpunit.xml .phpunit-failed/sconcur-phpunit-$$(date +%Y%m%d-%H%M%S).xml'; \
			exit 1 \
		)

# Compiles ext/ into ext/build/sconcur.so — the extension everything here loads. Two steps in one script: cargo builds the core into a static
# archive, gcc links it with the PHP glue (ext/build.sh).
ext-build:
	$(PHP_CLI) sh -c 'cd /sconcur/ext && CARGO_TARGET_DIR=/sconcur/ext/target sh ./build.sh'

# Exercises the core through the unmodified PHP package before the suites run:
# the shared channel, the error path, flow teardown, the sync wait.
ext-check:
	$(PHP_EXT) ext/check/core-smoke.php

# The Rust core's own unit tests, for what the PHP suites can only catch
# statistically — a race whose window is a few microseconds wide shows up there
# as one failure in forty runs, and here as a red test.
#
# --lib, and the crate stays a plain staticlib: cargo compiles the unit-test
# harness straight from the sources, so nothing about the shipped build changes.
# Adding "lib" to crate-type to make this work is the wrong instinct and was
# tried — an rlib beside the staticlib costs full LTO, and ext/build/sconcur.so
# went from 21.9 MB to 39.6.
ext-test:
	$(PHP_CLI) sh -c 'cd /sconcur/ext && CARGO_TARGET_DIR=/sconcur/ext/target cargo test --lib ${c}'

# What accepting one task costs the runtime, stage by stage: the flow registry,
# the per-flow bookkeeping and the spawn, which from PHP are one crossing seen
# from outside. --release because the debug build prices a different program
# (its numbers ran 2-4x the release ones), and #[ignore] so a plain ext-test
# does not spend seconds on a measurement.
ext-bench-push:
	$(PHP_CLI) sh -c 'cd /sconcur/ext && CARGO_TARGET_DIR=/sconcur/ext/target \
		cargo test --release --lib -- --ignored --nocapture push_cost'

# --- Profiling --------------------------------------------------------------
# A separate image whose PHP binary is built with frame pointers and left
# unstripped, so a sampling profiler can name what it sees. The image the
# benchmark numbers come from is untouched: the profilers live here and here
# only, and even here excimer is installed but not enabled, so nothing loads it
# unless a target below says so.
#
# Why it exists: the two PHP-side articles worth taking apart — building the
# PSR-7 request, and the residue of the coordination cycle — could not be, because
# the stock binary makes PHP-side call graphs unreadable.
#
# Needs the development image first (`make build`), and rebuilds PHP from source,
# so the first run takes a while.
PROFILE_COMPOSE = COMPOSE_FILE=docker-compose.yml:docker-compose.profiling.yml

profile-build:
	$(PROFILE_COMPOSE) docker compose build php

# Recreates the php container from the profiling image. The backends keep
# running; only php is replaced.
profile-up:
	$(PROFILE_COMPOSE) docker compose up -d --no-deps php

# Back to the development image.
profile-down:
	docker compose up -d --no-deps php

# Runs as root inside the container: the capabilities the overlay grants are
# only effective for uid 0, and a container running as a normal user has an
# empty CapEff whatever cap_add says.
# Samples a script with perf and writes a folded stack file next to it, which
# reads directly and also feeds a flame graph.
#   make profile-perf c="tests/benchmarks/runtime/push-profile.php"
profile-perf:
	$(PROFILE_COMPOSE) docker compose exec -u root -e SCONCUR_EXT=$(SCONCUR_EXT) php \
		perf record -F 999 -g --call-graph fp -o /tmp/sconcur-perf.data -- \
		php -d extension=$(SCONCUR_EXT) ${c}
	$(PROFILE_COMPOSE) docker compose exec -u root php \
		sh -c 'perf report -i /tmp/sconcur-perf.data --stdio --no-children --percent-limit 0.5 | head -60'

# Whether this host will let perf sample at all. kernel.perf_event_paranoid is a
# host setting a container cannot change: at 2 or below the target above works,
# at 3 or more (Ubuntu ships 4) the kernel refuses whatever capabilities the
# container was given.
profile-perf-check:
	@echo "kernel.perf_event_paranoid = $$(cat /proc/sys/kernel/perf_event_paranoid)"
	@echo "  <= 2  perf works"
	@echo "  >= 3  blocked; allow it for this boot with:"
	@echo "        sudo sysctl kernel.perf_event_paranoid=1"

# Samples the PHP stack rather than the C one: which PHP function was running,
# not which engine function it was inside. The two answer different halves.
#   make profile-php c="tests/benchmarks/runtime/push-profile.php"
profile-php:
	$(PROFILE_COMPOSE) docker compose exec -e SCONCUR_EXT=$(SCONCUR_EXT) php \
		php -d extension=excimer.so -d extension=$(SCONCUR_EXT) \
		tests/benchmarks/lib/excimer-profile.php ${c}

# Proof the image is what it claims: unstripped, with frame pointers, and
# carrying both profilers.
profile-verify:
	$(PROFILE_COMPOSE) docker compose exec php sh -c '\
		echo "php binary:"; file $$(which php) | sed "s/^/  /"; \
		echo "frame pointers:"; objdump -d $$(which php) | grep -c "push   %rbp" | sed "s/^/  push %rbp sites: /"; \
		echo "profilers:"; php -d extension=excimer.so -m | grep -i excimer | sed "s/^/  /"; \
		perf --version | sed "s/^/  /"'

# Runs on the HOST (needs wrk): the L0/L1 attribution ladder — what a request
# costs before PHP is involved, and what crossing into PHP adds. Tunables via
# env, e.g.:
#   make bench-ladder ROUNDS=5 SERVERS=8 DURATION=20
bench-ladder:
	ext/bench/ladder.sh

# Resets the DB backends to a clean state before a benchmark session: drops the
# named data volumes and recreates the containers. Without it writes accumulate
# across runs (the DB data lives on disk now, not tmpfs) and the numbers drift.
bench-reset:
	$(DOCKER_COMPOSE) rm -sf mongodb mysql postgres rabbitmq
	docker volume rm -f sconcur-php_mongodb-data sconcur-php_mongodb-configdb sconcur-php_mysql-data sconcur-php_postgres-data sconcur-php_rabbitmq-data
	$(DOCKER_COMPOSE) up -d --wait mongodb mysql postgres rabbitmq

# Benchmark scripts live in tests/benchmarks/, grouped by the technology they
# measure: mongodb/, mysql/, pgsql/, http/, socket/, ws/, amqp/, db/ (whole-session
# DB runs), runtime/ (scheduler and PHP<->extension boundary) and lib/ (shared harness).
bench-all:
	make bench-sleeper
	make bench-mongodb-insertOne
	make bench-mongodb-bulkWrite
	make bench-mongodb-aggregate
	make bench-mongodb-insertMany
	make bench-mongodb-count
	make bench-mongodb-updateOne
	make bench-mongodb-findOne
	make bench-mongodb-createIndex
	make bench-mongodb-deleteOne
	make bench-mongodb-updateMany
	make bench-mongodb-command
	make bench-mysql-insert
	make bench-mysql-selectOne
	make bench-mysql-selectMany
	make bench-mysql-count
	make bench-mysql-update
	make bench-mysql-delete
	make bench-mysql-transaction
	make bench-pgsql-insert
	make bench-pgsql-selectOne
	make bench-pgsql-selectMany
	make bench-pgsql-count
	make bench-pgsql-update
	make bench-pgsql-delete
	make bench-pgsql-transaction
	make bench-http-client
	make bench-http-client-external
	make bench-http-client-download
	make bench-http-server-io
	make bench-http-server-cpu
	make bench-socket-client
	make bench-socket-throughput
	make bench-socket-server-io
	make bench-socket-server-cpu
	make bench-ws-client
	make bench-ws-throughput
	make bench-ws-server-io
	make bench-ws-server-cpu
	make bench-amqp-publish
	make bench-amqp-get
	make bench-amqp-consume
	make bench-redis-get
	make bench-redis-set
	make bench-redis-pipeline
	make bench-files-read
	make bench-files-write
	make bench-files-copy
	make bench-files-hash-file
	make bench-files-list-dir
	make bench-files-read-stream

# The file benchmarks take their size from the environment, and `docker compose exec`
# forwards nothing of the host's, so the two knobs are named here rather than left to be
# exported and silently ignored. Empty means the script's own default.
PHP_EXT_FILES = $(DOCKER_COMPOSE) exec \
	-e SCONCUR_EXT=$(SCONCUR_EXT) \
	-e SCONCUR_BENCH_FILE_BYTES=$(bytes) \
	-e SCONCUR_BENCH_DIR_ENTRIES=$(entries) \
	php php -d extension=$(SCONCUR_EXT)

# Every file benchmark turns on the size, so it is a knob:
# `make bench-files-read c="5 0" bytes=104857600`. A kilobyte says the boundary costs
# more than the work; a hundred megabytes says the opposite, and the verdict in
# docs/benchmarks.md is written from both ends rather than from one.
bench-files-read:
	$(PHP_EXT_FILES) tests/benchmarks/files/read.php ${c}

bench-files-write:
	$(PHP_EXT_FILES) tests/benchmarks/files/write.php ${c}

# The one whose verdict does not depend on the size: the bytes never cross the boundary.
bench-files-copy:
	$(PHP_EXT_FILES) tests/benchmarks/files/copy.php ${c}

bench-files-hash-file:
	$(PHP_EXT_FILES) tests/benchmarks/files/hash-file.php ${c}

# scandir + filesize + filemtime per entry against one crossing.
# `make bench-files-list-dir entries=100000`
bench-files-list-dir:
	$(PHP_EXT_FILES) tests/benchmarks/files/list-dir.php ${c}

# Batched reading against fopen/fread in a loop; prints the peak memory beside the time.
bench-files-read-stream:
	$(PHP_EXT_FILES) tests/benchmarks/files/read-stream.php ${c}

bench-amqp-publish:
	$(PHP_EXT) tests/benchmarks/amqp/publish.php ${c}

bench-amqp-get:
	$(PHP_EXT) tests/benchmarks/amqp/get.php ${c}

bench-amqp-consume:
	$(PHP_EXT) tests/benchmarks/amqp/consume.php ${c}

# Memory-leak soak for the AMQP feature: runs one scenario in a loop and prints,
# every five seconds, what is held on both sides — the PHP heap and its dangling
# tasks, and what the broker still has open. Every cycle releases whatever it
# opened, so a column that only grows is a leak. Scenarios: publish, churn,
# consume, fanout, errors, confirms, consume-async, stop, consumer, consumer-lost.
# Defaults to publish for two minutes.
#
# e.g.: make mem-leak-amqp scenario=churn seconds=600
#
# The extension side is reported through the task count and the broker's own
# connections, channels and consumers: a worker flat on its own memory can still
# leave sockets behind on the other side.
mem-leak-amqp:
	$(DOCKER_COMPOSE) exec php \
		php -d extension=$(SCONCUR_EXT) \
		tests/mem-leak/amqp-soak.php $(or $(scenario),publish) $(or $(seconds),120)

# Soak test for the Redis feature: one scenario in a loop, reporting the PHP heap,
# the dangling task count and the server's own client count every five seconds.
# Scenarios: command, pipeline, blocking, cursor, subscribe.
# e.g.: make mem-leak-redis scenario=subscribe seconds=600
#
# The client count is there for the three things this feature opens connections
# for — a blocking command, a cursor and a subscription: a worker flat on its own
# memory can still leave sockets behind on the other side.
mem-leak-redis:
	$(DOCKER_COMPOSE) exec php \
		php -d extension=$(SCONCUR_EXT) \
		tests/mem-leak/redis-soak.php $(or $(scenario),command) $(or $(seconds),120)

# Soak test for streams opened by a coroutine that never ends — a task-pool task, a
# WebSocket connection handler: one coroutine loops for the whole run, opening a stream
# each cycle and reading it to the end, so its flow is never stopped in between.
# Scenarios: mongodb, sql-query, sql-transaction, redis-scan, redis-subscribe.
# e.g.: make mem-leak-long-flow scenario=sql-transaction seconds=600
#
# The resident set size is the column to watch: whatever the extension ties to the end of
# the flow rather than the end of the stream is native memory the PHP heap never shows.
mem-leak-long-flow:
	$(DOCKER_COMPOSE) exec php \
		php -d extension=$(SCONCUR_EXT) \
		tests/mem-leak/long-flow-soak.php $(or $(scenario),mongodb) $(or $(seconds),120)

# Soak test for the Files feature: one scenario in a loop, reporting the PHP heap beside
# the process RSS — what a file stream holds is native memory, which the heap does not
# show. Scenarios: read-large, read-stream, write-stream, copy, walk, abandoned.
# `abandoned` is the one that matters: streams broken out of halfway and a writer dropped
# without a close are released by nothing but the flow ending.
# e.g.: make mem-leak-files scenario=abandoned seconds=600
mem-leak-files:
	$(DOCKER_COMPOSE) exec php \
		php -d extension=$(SCONCUR_EXT) \
		tests/mem-leak/files-soak.php $(or $(scenario),read-large) $(or $(seconds),120)

# Soak test for the worker master under failures: one master per scenario, with workers and
# requests failing over and over around steady load, reporting what the master and the
# surviving workers hold — memory, descriptors, threads, zombies, the PHP heap and the
# runtime's tasks — and a verdict per scenario. Scenarios: oom, kill, exit, fatal, spin,
# block, recycle, crash-at-start, sigterm, throw, disconnect, slowloris, bad-http, orphan,
# handler-timeout, external, preempt; all of them, four minutes each, by default (about an
# hour and ten minutes). launch= is fork or preload (the default), or both. The verdict
# reads only past warmup= seconds (60 by default), so a short run needs a shorter one.
# e.g.: make mem-leak-worker scenario=oom,exit seconds=600 launch=fork,preload
mem-leak-worker:
	$(DOCKER_COMPOSE) exec -e LAUNCH=$(or $(launch),preload) -e WARMUP_SECONDS=$(or $(warmup),60) php \
		php -d extension=$(SCONCUR_EXT) \
		tests/mem-leak/worker-soak.php $(or $(scenario),all) $(or $(seconds),240)

# What mem-leak-worker printed, saved to a file, laid out: the first read after the warm-up
# against the last and the requests lost per worker death, a line per scenario; with
# scenario=, every read of that one (zombies, the master's descriptors) to tell a SUSPECT
# from a read that caught a worker being spawned or reaped.
# e.g.: make mem-leak-worker-summary file=.bench-runs/soak.txt scenario="preload crash-at-start"
mem-leak-worker-summary:
	$(DOCKER_COMPOSE) exec php php tests/mem-leak/worker-soak-summary.php $(file) "$(scenario)"

# How a worker dies of exit() in a request, step by step: the exit scenario with its workers
# tracing exit() and their shutdown functions, and /proc polled for when each one is dead.
# Medians of each step beside the requests lost per death; run it for both launches.
# e.g.: make mem-leak-worker-exit-timing launch=preload seconds=30
mem-leak-worker-exit-timing:
	$(DOCKER_COMPOSE) exec -e LAUNCH=$(or $(launch),preload) php \
		php -d extension=$(SCONCUR_EXT) \
		tests/mem-leak/worker-exit-timing.php $(or $(seconds),30)

bench-redis-get:
	$(PHP_EXT) tests/benchmarks/redis/get.php ${c}

bench-redis-set:
	$(PHP_EXT) tests/benchmarks/redis/set.php ${c}

# A batch of commands against the same commands one at a time: the one shape where
# the boundary is paid once for the whole batch.
bench-redis-pipeline:
	$(PHP_EXT) tests/benchmarks/redis/pipeline.php ${c}

# The same GET at one value size, to find where copying the value costs more than
# the concurrency saves. Size in bytes as the third argument:
# `make bench-redis-value-size c="5 0 1048576"`.
bench-redis-value-size:
	$(PHP_EXT) tests/benchmarks/redis/value-size.php ${c}

# The async GET at one pool size; run it over 1/2/4/8 to settle the default.
# `make bench-redis-pool-size c="5 0 8"`.
bench-redis-pool-size:
	$(PHP_EXT) tests/benchmarks/redis/pool-size.php ${c}

bench-db-lifecycle:
	$(PHP_EXT) tests/benchmarks/db/lifecycle.php ${c} ${runs} ${pool}

# Re-measures all DB benchmarks for docs/benchmarks.md: several runs per bench,
# each against a cold seeded dataset, aggregated to median/min/max markdown
# rows. Tunables via env, e.g.: make bench-db-runs RUNS=2 DATASET=1000
bench-db-runs:
	tests/benchmarks/db/runs.sh

# Takes every measurement the benchmark docs quote, in one session, and writes
# the results to .bench-runs/docs/<timestamp>/ (see the script's header). No flags
# run every section in turn; some of them: make bench-docs f="--db --payload";
# the list: make bench-docs f=--list
bench-docs:
	tests/benchmarks/docs/run.py $(f)

bench-http-client-download:
	$(PHP_EXT) tests/benchmarks/http/client-download.php ${c}

bench-sleeper:
	$(PHP_EXT) tests/benchmarks/runtime/sleeper.php ${c}

# What a fan-out costs per member on both sides of the shared results buffer.
# Nothing else here reaches the far side: a server serves tens of requests at
# once, not thousands, so the backpressure path is invisible to every other
# target.
bench-fan-out:
	$(PHP_EXT) tests/benchmarks/runtime/fan-out.php

# Where the scheduler's suspend -> push -> waitAny -> resume cycle spends its
# time. The companion of the boundary profile: that one prices taking a result
# across the boundary, this one prices the PHP coordination wrapped around it.
bench-coordination:
	$(PHP_EXT) tests/benchmarks/runtime/coordination-profile.php

# Where the per-request PSR-7 construction goes, stage by stage: the decode the
# server pays for on every request, split into unpack, URI, headers and body, so
# a lazy request can be judged against what it would actually save.
bench-request:
	$(PHP_EXT) tests/benchmarks/runtime/request-profile.php

# Whether tearing a coroutine down costs more when more coroutines are alive:
# the same group of short-lived members against a growing crowd of parked
# neighbours. Two steps of that path are scans, and a scan costs what the
# process is holding.
bench-teardown:
	$(PHP_EXT) tests/benchmarks/runtime/teardown-profile.php

# The push half of the boundary, which neither of the two above prices. Pushes
# sleepers that hold for seconds, so the runtime cannot execute anything inside
# the measured window — its threads are this process's threads, and their CPU
# would otherwise land in the number.
bench-push:
	$(PHP_EXT) tests/benchmarks/runtime/push-profile.php

# What a member of a nested fan-out costs — a WaitGroup created inside a
# coroutine, the only shape whose pushes come off a coroutine's own stack (the
# path the since-removed deferred-dispatch queue used to serve). Every other
# runtime bench here is flat, which is why that path had never been measured.
bench-nested-fan-out:
	$(PHP_EXT) tests/benchmarks/runtime/nested-fan-out.php

bench-mongodb-insertOne:
	$(PHP_EXT) tests/benchmarks/mongodb/insert-one.php ${c}

bench-mongodb-bulkWrite:
	$(PHP_EXT) tests/benchmarks/mongodb/bulk-write.php ${c}

bench-mongodb-aggregate:
	$(PHP_EXT) tests/benchmarks/mongodb/aggregate.php ${c}

bench-mongodb-insertMany:
	$(PHP_EXT) tests/benchmarks/mongodb/insert-many.php ${c}

bench-mongodb-count:
	$(PHP_EXT) tests/benchmarks/mongodb/count.php ${c}

bench-mongodb-command:
	$(PHP_EXT) tests/benchmarks/mongodb/command.php ${c}

bench-mongodb-updateOne:
	$(PHP_EXT) tests/benchmarks/mongodb/update-one.php ${c}

bench-mongodb-findOne:
	$(PHP_EXT) tests/benchmarks/mongodb/find-one.php ${c}

bench-mongodb-createIndex:
	$(PHP_EXT) tests/benchmarks/mongodb/create-index.php ${c}

bench-mongodb-deleteOne:
	$(PHP_EXT) tests/benchmarks/mongodb/delete-one.php ${c}

bench-mongodb-updateMany:
	$(PHP_EXT) tests/benchmarks/mongodb/update-many.php ${c}

bench-mysql-insert:
	$(PHP_EXT) tests/benchmarks/mysql/insert.php ${c}

bench-mysql-selectOne:
	$(PHP_EXT) tests/benchmarks/mysql/select-one.php ${c}

bench-mysql-selectMany:
	$(PHP_EXT) tests/benchmarks/mysql/select-many.php ${c}

bench-mysql-count:
	$(PHP_EXT) tests/benchmarks/mysql/count.php ${c}

bench-mysql-update:
	$(PHP_EXT) tests/benchmarks/mysql/update.php ${c}

bench-mysql-delete:
	$(PHP_EXT) tests/benchmarks/mysql/delete.php ${c}

bench-mysql-transaction:
	$(PHP_EXT) tests/benchmarks/mysql/transaction.php ${c}

bench-pgsql-insert:
	$(PHP_EXT) tests/benchmarks/pgsql/insert.php ${c}

bench-pgsql-selectOne:
	$(PHP_EXT) tests/benchmarks/pgsql/select-one.php ${c}

bench-pgsql-selectMany:
	$(PHP_EXT) tests/benchmarks/pgsql/select-many.php ${c}

bench-pgsql-count:
	$(PHP_EXT) tests/benchmarks/pgsql/count.php ${c}

bench-pgsql-update:
	$(PHP_EXT) tests/benchmarks/pgsql/update.php ${c}

bench-pgsql-delete:
	$(PHP_EXT) tests/benchmarks/pgsql/delete.php ${c}

bench-pgsql-transaction:
	$(PHP_EXT) tests/benchmarks/pgsql/transaction.php ${c}

# Payload-size benches: p = payload bytes per operation (default 1024), c = calls.
# E.g.: make bench-mysql-payloadWrite p=1048576 c=50
PHP_EXT_PAYLOAD = $(DOCKER_COMPOSE) exec -e SCONCUR_BENCH_PAYLOAD_BYTES=$(p) php php -d extension=$(SCONCUR_EXT)

bench-mongodb-payloadWrite:
	$(PHP_EXT_PAYLOAD) tests/benchmarks/mongodb/payload-write.php ${c}

bench-mongodb-payloadRead:
	$(PHP_EXT_PAYLOAD) tests/benchmarks/mongodb/payload-read.php ${c}

bench-mysql-payloadWrite:
	$(PHP_EXT_PAYLOAD) tests/benchmarks/mysql/payload-write.php ${c}

bench-mysql-payloadRead:
	$(PHP_EXT_PAYLOAD) tests/benchmarks/mysql/payload-read.php ${c}

bench-pgsql-payloadWrite:
	$(PHP_EXT_PAYLOAD) tests/benchmarks/pgsql/payload-write.php ${c}

bench-pgsql-payloadRead:
	$(PHP_EXT_PAYLOAD) tests/benchmarks/pgsql/payload-read.php ${c}

bench-http-client:
	$(PHP_EXT) tests/benchmarks/http/client.php ${c}

bench-http-client-external:
	$(PHP_EXT) tests/benchmarks/http/client-external.php ${c}

bench-http-server-io:
	$(PHP_CLI) php tests/benchmarks/http/server-io.php

bench-http-server-cpu:
	$(PHP_CLI) php tests/benchmarks/http/server-cpu.php

bench-socket-client:
	$(PHP_EXT) tests/benchmarks/socket/client.php ${c}

bench-socket-throughput:
	$(PHP_CLI) php tests/benchmarks/socket/throughput.php

bench-socket-server-io:
	$(PHP_CLI) php tests/benchmarks/socket/server-io.php

bench-socket-server-cpu:
	$(PHP_CLI) php tests/benchmarks/socket/server-cpu.php

bench-ws-client:
	$(PHP_EXT) tests/benchmarks/ws/client.php ${c}

bench-ws-throughput:
	$(PHP_CLI) php tests/benchmarks/ws/throughput.php

bench-ws-server-io:
	$(PHP_CLI) php tests/benchmarks/ws/server-io.php

bench-ws-server-cpu:
	$(PHP_CLI) php tests/benchmarks/ws/server-cpu.php

# Runs on the HOST (needs wrk): one worker per core with SO_REUSEPORT inside the
# php container, forks of a worker master, wrk pinned to separate cores, hitting the
# container IP (no NAT).
# Tunables via env, e.g.: make bench-http-throughput SERVERS=16 DURATION=20
bench-http-throughput:
	tests/benchmarks/http/throughput.sh

# RoadRunner reference server (native drivers, tests/servers/roadrunner) for the
# honest / and /all comparison. Foreground; stop with Ctrl+C. Tunables:
# make rr-serve RR_HTTP_PORT=18082 RR_NUM_WORKERS=8
# The /all-sconcur route needs the extension in the workers:
# make rr-serve RR_WORKER_CMD='php -d extension=/sconcur/ext/build/sconcur.so rr-worker.php'
RR_HTTP_PORT ?= 18081
RR_NUM_WORKERS ?= 16
RR_WORKER_CMD ?=

rr-serve:
	$(DOCKER_COMPOSE) exec -e RR_HTTP_PORT=$(RR_HTTP_PORT) -e RR_NUM_WORKERS=$(RR_NUM_WORKERS) -e RR_WORKER_CMD="$(RR_WORKER_CMD)" php rr serve -c tests/servers/roadrunner/.rr.yaml

# Swoole reference server (native drivers on coroutine workers,
# tests/servers/swoole) — the second reference stack of the comparison.
# Foreground; stop with Ctrl+C. The swoole extension is built into the php image
# but not enabled globally, so it is loaded per run. Tunables:
# make swoole-serve SWOOLE_HTTP_PORT=18083 SWOOLE_NUM_WORKERS=8
SWOOLE_HTTP_PORT ?= 18082
SWOOLE_NUM_WORKERS ?= 16
SWOOLE_DB_POOL_SIZE ?= 9
SWOOLE_ALL_POOL_SIZE ?= 5

swoole-serve:
	$(DOCKER_COMPOSE) exec \
		-e SWOOLE_HTTP_PORT=$(SWOOLE_HTTP_PORT) \
		-e SWOOLE_NUM_WORKERS=$(SWOOLE_NUM_WORKERS) \
		-e SWOOLE_DB_POOL_SIZE=$(SWOOLE_DB_POOL_SIZE) \
		-e SWOOLE_ALL_POOL_SIZE=$(SWOOLE_ALL_POOL_SIZE) \
		php php -d extension=swoole.so tests/servers/swoole/swoole-server.php

# Runs on the HOST (needs wrk + the mongodb/mysql/postgres services up): load the
# /all route (fans out across EVERY async I/O feature per request) and sample
# CPU/memory of the server and backend containers + per-worker RSS (leak check).
# Tunables via env, e.g.: make bench-http-load-stats SERVERS=12 DURATION=30
bench-http-load-stats:
	tests/benchmarks/http/load-stats.sh

# Soak variant: a long, steady-load run (10 min by default) that prints the
# worker-RSS trend over time and a least-squares leak slope. Override via env,
# e.g.: make bench-http-load-soak DURATION=3600
bench-http-load-soak:
	MODE=soak tests/benchmarks/http/load-stats.sh

# What a pool of workers costs in memory by how its workers start: a php per worker,
# forks of a master, and forks of a master that loaded the application first (Pss and
# Private_Dirty from smaps_rollup). Override via env, e.g.: make bench-worker-memory WORKERS=16
bench-worker-memory:
	$(DOCKER_COMPOSE) exec -e WORKERS=$${WORKERS:-12} -e REQUESTS=$${REQUESTS:-5000} \
		-e SOAK_SECONDS=$${SOAK_SECONDS:-0} -e SAMPLE_SECONDS=$${SAMPLE_SECONDS:-60} -e OPCACHE=$${OPCACHE:-0} -e ARMS=$${ARMS:-} php \
		php -d extension=$(SCONCUR_EXT) tests/benchmarks/worker/memory.php

# The same pools under a long run on /work (SOAK_SECONDS an arm, 15 minutes by default),
# without OPcache and with it: six arms, an hour and a half.
bench-worker-memory-soak:
	for opcache in 0 1; do \
		$(MAKE) bench-worker-memory SOAK_SECONDS=$${SOAK_SECONDS:-900} OPCACHE=$$opcache || exit 1; \
	done

# Baseline variant: same harness against the bare "/" route (no I/O fan-out) —
# measures the pure HTTP + framework ceiling, the floor under the /all numbers.
# Placement defaults to group, the one the docs/benchmarks.md numbers are taken
# with: the harness's own default (1) runs ~6.5% slower on this route (the pinning
# section of docs/load-testing.md), which reads as a regression next to them.
bench-http-load-stats-empty:
	ROUTE=/ PIN_SERVERS=$${PIN_SERVERS:-group} tests/benchmarks/http/load-stats.sh

# Response-size variant: the same harness against /big/N, whose handler answers N
# bytes and does no I/O. It is what /  and /all cannot see — everything they
# measure carries a body of a few bytes, so a cost that scales with the response
# is invisible to both. That blind spot is how a response body crossed as three
# copies unnoticed until 2026-09-03;
# removing one of them was worth +16% rps here and nothing at all on "/".
# Size via BODY_BYTES, e.g.: make bench-http-load-stats-big BODY_BYTES=1048576
#
# No RoadRunner or Swoole counterpart: neither reference server has a /big route,
# so this compares SConcur against itself over time, not against another stack.
BODY_BYTES ?= 102400

bench-http-load-stats-big:
	ROUTE=/big/$(BODY_BYTES) tests/benchmarks/http/load-stats.sh

# RoadRunner counterpart of bench-http-load-stats, -soak and -empty (not of
# -big, whose route the reference servers do not have): the same harness against
# the native-driver reference stack (tests/servers/roadrunner), so the numbers
# are directly comparable. Tunables via env, e.g.: make bench-rr-load-stats
# WORKERS=12 DURATION=30
bench-rr-load-stats:
	tests/benchmarks/http/rr-load-stats.sh

# SConcur fan-out INSIDE the RoadRunner worker: the same rr pool and harness,
# but the route is /all-sconcur (the SConcur features fanned out in a WaitGroup)
# and the workers load the sconcur extension. Comparable head-to-head with
# bench-rr-load-stats at the same WORKERS count.
bench-rr-sconcur-load-stats:
	ROUTE=/all-sconcur RR_WORKER_CMD='php -d extension=/sconcur/ext/build/sconcur.so rr-worker.php' tests/benchmarks/http/rr-load-stats.sh

bench-rr-load-soak:
	MODE=soak tests/benchmarks/http/rr-load-stats.sh

bench-rr-load-stats-empty:
	ROUTE=/ tests/benchmarks/http/rr-load-stats.sh

# Swoole counterparts of the same targets: the same harness against the coroutine
# reference stack (tests/servers/swoole), so all three servers are directly
# comparable at the same worker count. Tunables via env, e.g.:
# make bench-swoole-load-stats WORKERS=12 DURATION=30
bench-swoole-load-stats:
	tests/benchmarks/http/swoole-load-stats.sh

# Swoole's own in-request fan-out: the same pool and harness, but the route is
# /all-coro (the three features in a Swoole Coroutine\WaitGroup). Head-to-head
# with bench-swoole-load-stats at the same WORKERS count, the mirror of the
# /all vs /all-sconcur pair on RoadRunner.
bench-swoole-coro-load-stats:
	ROUTE=/all-coro tests/benchmarks/http/swoole-load-stats.sh

bench-swoole-load-soak:
	MODE=soak tests/benchmarks/http/swoole-load-stats.sh

bench-swoole-load-stats-empty:
	ROUTE=/ tests/benchmarks/http/swoole-load-stats.sh

# WebSocket load test: start a ws-server pool under a worker master (SO_REUSEPORT, one
# worker per core) and drive
# it with the ws-load generator (a Rust crate, tests/benchmarks/ws/ws-load) on the
# "all" message (fans out across EVERY async I/O feature per message), sampling
# CPU/memory + per-worker RSS (leak check). Both
# the pool and the generator run in the php container (no host tooling needed).
# Tunables via env, e.g.: make bench-ws-load-stats SERVERS=12 DURATION=30
bench-ws-load-stats:
	tests/benchmarks/ws/load-stats.sh

# Soak variant: a long, steady-load run (10 min by default) that prints the
# worker-RSS trend over time and a least-squares leak slope. Override via env,
# e.g.: make bench-ws-load-soak DURATION=3600
bench-ws-load-soak:
	MODE=soak tests/benchmarks/ws/load-stats.sh

# Baseline variant: same harness against the bare "ping" message (no I/O fan-out) —
# measures the pure WebSocket + framework ceiling, the floor under the "all" numbers.
bench-ws-load-stats-empty:
	MSG=ping tests/benchmarks/ws/load-stats.sh
