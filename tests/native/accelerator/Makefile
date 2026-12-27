ROOT := $(abspath ../../..)
BUILD := $(ROOT)/build/native
DIST := $(ROOT)/build/native-dist
EXT := $(BUILD)/modules/mysql_sqlite_bridge.so
PHP ?= php
RUN := $(PHP) -d extension=$(EXT) -d opcache.enable_cli=0 -d memory_limit=1G
CFLAGS ?= -O2 -Wall -Wextra -Werror -Wno-unused-parameter

.PHONY: build dist test bench reference memcheck

build:
	mkdir -p $(BUILD)
	cp bridge.c scanner.c callbacks.c php_mysql_sqlite_bridge.h config.m4 $(BUILD)
	cd $(BUILD) && phpize && ./configure --enable-mysql-sqlite-bridge CFLAGS="$(CFLAGS)" $(CONFIGURE_FLAGS)
	$(MAKE) -C $(BUILD)

dist:
	cd $(ROOT) && sh bin/build-dist.sh "$(DIST)"
	php enable.php "$(DIST)"

test: build dist
	php $(ROOT)/tests/smoke.php "$(DIST)"
	$(RUN) differential.php $(TRACES)
	$(RUN) errors.php
	$(RUN) verify.php "$(DIST)"
	php -d extension=$(EXT) -d opcache.enable_cli=1 verify.php "$(DIST)"
	mkdir -p $(ROOT)/build/under-test
	cp -R $(DIST)/src $(ROOT)/build/under-test/
	if test -f $(ROOT)/translator/load.php; then cp -R $(DIST)/translator $(ROOT)/build/under-test/; fi
	cd $(ROOT) && $(DEBUGGER) $(RUN) vendor/bin/phpunit --bootstrap tests/native/accelerator/bootstrap.php

bench:
	$(RUN) bench.php "$(EXT)"

reference:
	cd $(ROOT) && sh tests/native/accelerator/reference.sh "$(EXT)"

memcheck:
	for test in errors.php verify.php differential.php; do \
		set --; if test "$$test" = verify.php; then set -- "$(DIST)"; fi; \
		USE_ZEND_ALLOC=0 ZEND_DONT_UNLOAD_MODULES=1 valgrind --leak-check=full \
			--errors-for-leak-kinds=definite --error-exitcode=42 \
			$(RUN) -d pcre.jit=0 $$test "$$@" || exit 1; \
	done
