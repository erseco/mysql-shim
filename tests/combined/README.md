# The whole series on the three Playgrounds

This folder checks one tree of the library, with all its changes together, inside the Moodle, Omeka S and
FacturaScripts Playgrounds, and times it against the release. It is not part of the package, and `composer test`
does not need it: what the applications showed is kept as small scenarios in `../differential/cases/`, which run
offline with every change. Run this by hand, before a release or after a change of the engine that the scenarios
may not see. It downloads the applications and about 200 plugins, and takes hours.

| Path | What it is |
| --- | --- |
| `reconstruct.sh` | Checks that the branches of the series are one stack, and prints the commit, the checksum of the PHP files and the tree of each |
| `levels.php` | What each branch adds: how many of the recorded statements the library of each one answers unlike the servers |
| `moodle/`, `omeka/`, `facturascripts/` | For each application: how an arm is built and served, its core flows, its plugins with the version, the source and the SHA-256 of each archive, one round of timing |
| `rounds.mjs` | Paired rounds of two arms, in the order AB, BA, BA, AB |
| `sql-round.mjs` | One run of `../workload/bench.php` in the form that `rounds.mjs` takes, in PHP or in PHP-WASM |
| `handover.php` | A session that begins on the release and goes on with the tree under test, on the same file, against the tree alone |
| `memory.mjs` | The memory of 300 requests and 20 large exports, one after another in the same PHP-WASM instance |
| `report.mjs`, `report.test.mjs` | The statistics of the rounds, and their test, which needs nothing installed |
| `results/` | What the last run gave, as counts, verdicts and times. No page, statement or file of a plugin is here |

An *arm* is a copy of the checkout of a Playground, at a pinned commit, built with one copy of this library
through `MYSQL_SQLITE_BRIDGE_DIR`. The variable has to be set for the build **and** for the tests, which compare
the checksum of the library in the browser with that folder.

| Playground | Commit |
| --- | --- |
| `ateeducacion/moodle-playground` | `2cad6d152d9e648dc985b52337d6fea8271f84d2` |
| `ateeducacion/omeka-s-playground` | `abaea810ef0384e781cf2b8ff10ae1d391909933` |
| `erseco/facturascripts-playground` | `ed29eb174a115fe2a8be4dabe9996c69ed55accb` |

## The tree under test

```sh
sh tests/combined/reconstruct.sh
```

It fetches the branches and fails when one does not contain the one before it. Results name the checksum of the
PHP files and not a commit, because a commit that only changes documents or tests does not change the library:

```sh
find . -type f -name '*.php' | grep -E '^\./(autoload\.php|mysqli\.php|src/|translator/)' \
  | LC_ALL=C sort | xargs shasum -a 256 | shasum -a 256
```

What each branch adds, in statements of `../differential/cases/` (10 seconds, no server):

```sh
php tests/combined/levels.php origin/main origin/fix/varchar-narrowing origin/feat/spatial-predicates …
```

## The checks of the library

```sh
composer install && composer test && composer lint && composer analyse
php tests/differential/baseline.php
node tests/differential/wasm.mjs 8.1 && node tests/differential/wasm.mjs 8.5
sh tests/consumer/run.sh
```

## The applications

Each script tells its steps at its beginning. `WORK` is an empty folder outside of the checkout, with the pristine
clones in `WORK/hosts/`; `BASE` and `TREE` are checkouts of the library, the release and the one under test.

```sh
# Moodle: suites, DML and DDL tests of Moodle, plugins, core flows
ROOT=$WORK sh tests/combined/moodle/run-arm.sh candidate "$TREE" 8186 build suites phpunit identity plugins core baseline
# Omeka S: suites, core flows, the maps of Mapping, modules
sh tests/combined/omeka/run-arm.sh "$WORK" candidate 8286 "$TREE"
# FacturaScripts: "serve" stays in the foreground, so it needs a terminal of its own
WORK=$WORK ARM=candidate PORT=8386 BRIDGE_DIR=$TREE bash tests/combined/facturascripts/arm.sh build unit
WORK=$WORK ARM=candidate PORT=8386 bash tests/combined/facturascripts/arm.sh suite core plugins sql facts summary
```

The same with `b0` and `$BASE` gives the baseline. Everything listens on 127.0.0.1, the data are invented, and the
plugins that talk to a service outside are run without it. A small part, when there is no time for the rest: the
steps `build` and `core` of one application.

A subset that needs no Playground: the statements that an application sent in a session, on a server and on the
library, with `../workload/replay.php`.

## Timing

`rounds.mjs` runs one arm and then the other, never both, and writes every attempt, also the ones that are left
out, with the reason. What a result means was decided before measuring: 5 % for time and memory and 2 % for
storage, with the whole interval on that side.

```sh
node tests/combined/rounds.mjs --script tests/combined/omeka/perf-round.mjs --b0 "$WORK/arms/b0/omeka-s-playground" \
  --c "$WORK/arms/candidate/omeka-s-playground" --rounds 32 --out omeka-chromium.jsonl
node tests/combined/rounds.mjs --script tests/combined/sql-round.mjs --b0 "$BASE_COPY" --c "$TREE_COPY" \
  --browser php --rounds 32 --out sql-php.jsonl
node tests/combined/report.mjs --markdown omeka-chromium.jsonl sql-php.jsonl
```

`BASE_COPY` and `TREE_COPY` are what `sh bin/build-dist.sh <folder>` writes in each checkout. Use a machine that
does nothing else: a round that starts with a load above 4 is left out.
