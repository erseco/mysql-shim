PHP_VERSIONS ?= 8.3
PHP_VERSION ?= 8.3
OPTIMIZE ?= 2
TARGETS ?= node chromium firefox webkit
BACKENDS ?= portable O2
BUILD := ../../../build/native-wasm

.PHONY: setup fixtures build-wasm test-wasm bench-wasm build-static

setup:
	npm ci --ignore-scripts --no-audit --no-fund
	node_modules/.bin/playwright install chromium firefox webkit

fixtures:
	sh ../../../bin/build-dist.sh $(BUILD)/portable
	sh ../../../bin/build-dist.sh $(BUILD)/accelerated
	php ../accelerator/enable.php $(BUILD)/accelerated

build-wasm:
	sh build.sh $(PHP_VERSIONS) $(OPTIMIZE)

build-static:
	sh static.sh control web jspi
	sh static.sh static web jspi

test-wasm: fixtures
	@set -e; for target in $(TARGETS); do \
		for backend in $(BACKENDS); do WASM_ISOLATION=1 node run.mjs $$target $$backend $(PHP_VERSION); done; \
	done
	node suite.mjs $(PHP_VERSION) scanner
	node suite.mjs $(PHP_VERSION) errors
	node suite.mjs $(PHP_VERSION) callbacks
	node suite.mjs $(PHP_VERSION) portable
	node suite.mjs $(PHP_VERSION) accelerated

bench-wasm: fixtures
	@set -e; for target in $(TARGETS); do \
		node bench.mjs $$target $(PHP_VERSION) $(BACKENDS) > $(BUILD)/bench-$$target.json; \
	done
