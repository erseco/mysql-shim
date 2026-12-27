BUILD ?= ../../../build/wasm-mysqlnd
HARNESS ?= ../wasm
PLUGIN ?= ../mysqlnd
MODULES ?= mysqlnd mysqli pdo_mysql mysqlnd_bridge
RUNTIME ?= both
MODE ?= jspi
BRIDGE ?= plugin
TEST_DIR := $(BUILD)/runner

.PHONY: stage setup fixtures dynamic static check browsers corpus

stage:
	mkdir -p "$(TEST_DIR)"
	@for file in package.json package-lock.json browser.mjs safari.mjs runtime.mjs web.mjs bench.mjs host.mjs sizes.mjs; do \
		cp "$(HARNESS)/$$file" "$(TEST_DIR)/" || exit 1; \
	done
	cp "$(PLUGIN)/Session.php" "$(PLUGIN)/check.php" "$(PLUGIN)/corpus.php" run.mjs report.mjs fixture.php "$(TEST_DIR)/"
	mkdir -p "$(TEST_DIR)/reference"
	cp ../../reference/cases.php ../../reference/scripts.php ../../reference/dates.php "$(TEST_DIR)/reference/"

setup: stage
	cd "$(TEST_DIR)" && npm ci --ignore-scripts --no-audit --no-fund

fixtures:
	sh ../../../bin/build-dist.sh "$(BUILD)/portable"
	sh ../../../bin/build-dist.sh "$(BUILD)/accelerated"
	php "$(HARNESS)/../accelerator/enable.php" "$(BUILD)/accelerated"

dynamic: stage
	sh build.sh "$(BUILD)" "$(PLUGIN)" $(MODULES)

static: stage
	sh static.sh "$(BUILD)" "$(PLUGIN)" "$(HARNESS)/../accelerator" "$(RUNTIME)" "$(MODE)" "$(BRIDGE)"

check: stage
	set -e; cd "$(TEST_DIR)"; for sapi in wasm uwsgi; do \
		MYSQLND_SAPI=$$sapi MYSQLND_CHECK=1 node run.mjs node stock; \
		MYSQLND_SAPI=$$sapi MYSQLND_CHECK=1 node run.mjs chromium dynamic-both; \
	done

browsers: stage
	set -e; cd "$(TEST_DIR)"; for target in chromium firefox webkit; do \
		for backend in portable dynamic-mysqli dynamic-pdo_mysql dynamic-both dynamic-both-pdo; do \
			WASM_ISOLATION=1 WASM_HASH_ONLY=1 node run.mjs $$target $$backend 8.3 1; \
		done; \
	done

corpus: stage
	cd "$(TEST_DIR)" && MYSQLND_CORPUS=1 node run.mjs node stock
	cd "$(TEST_DIR)" && MYSQLND_CORPUS=1 node run.mjs chromium dynamic-both
