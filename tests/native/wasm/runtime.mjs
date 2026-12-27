import { PHP, setPhpIniEntries } from "@php-wasm/universal";

// The Node and browser tests reopen the same MEMFS file in independent requests.
// A browser reload restores only the committed SQLite file into a fresh runtime.
export async function exercise(load, options, files, saved = null) {
  const { version, native, manifests, rounds, visits } = options;
  if (options.replacement) {
    // Query a fresh copy of the exact host before attempting either replacement.
    const host = new PHP(await load(version, { extensions: [], emscriptenOptions: { processId: 2 } }));
    try {
      const result = await host.run({ code: `<?php
        if (!extension_loaded('mysqli') && !extension_loaded('pdo_mysql') && !function_exists('mysqli_connect')
            && !in_array('mysql', PDO::getAvailableDrivers(), true)) echo 'isolated';` });
      if (result.errors || result.text !== "isolated") throw new Error("Replacement requires a host without MySQL extensions");
    } finally {
      host.exit();
    }
  }
  let runtime;
  const emscriptenOptions = {
    processId: 1,
    preRun: [(module) => { runtime = module; }],
  };
  // Profile non-streaming compilation separately. Normal timings keep the stock loader.
  let phases, failure;
  if (options.profile) {
    const before = performance.now();
    const gzip = options.gzip ?? await (await fetch("/module.gz")).arrayBuffer();
    const fetched = performance.now();
    const bytes = await new Response(new Blob([gzip]).stream().pipeThrough(new DecompressionStream("gzip"))).arrayBuffer();
    const decoded = performance.now();
    const module = await WebAssembly.compile(bytes);
    phases = { fetch_ms: options.gzip ? null : fetched - before, decompress_ms: decoded - fetched, compile_ms: performance.now() - decoded };
    failure = Promise.withResolvers();
    emscriptenOptions.instantiateWasm = (imports, accept) => {
      const start = performance.now();
      // Chromium rejects synchronous instantiation of a module this large on the main thread.
      WebAssembly.instantiate(module, imports).then(instance => {
        phases.instantiate_ms = performance.now() - start;
        accept(instance, module);
      }).catch(failure.reject);
      return {};
    };
  }
  const start = performance.now();
  const pending = load(version, {
    extensions: manifests.map(manifestUrl => ({ source: { format: "manifest", manifestUrl } })),
    emscriptenOptions,
  });
  const php = new PHP(await (failure ? Promise.race([pending, failure.promise]) : pending));
  try {
    if (runtime.phpWasmAsyncMode !== options.mode) throw new Error("Unexpected PHP-WASM async mode");
    // The guest reads both settings only once, before its first request.
    if (options.sapiName) await php.setSapiName(options.sapiName);
    if (options.phpIni) await setPhpIniEntries(php, options.phpIni);
    const startup_ms = performance.now() - start;
    const linear_bytes = [runtime.HEAPU8.byteLength];
    if (phases) {
      const before = performance.now();
      const first = await php.run({ code: "<?php echo PHP_VERSION;" });
      phases.first_php_ms = performance.now() - before;
      if (!first.text.startsWith(version + ".") || first.errors) throw new Error(first.errors || first.text);
    }
    for (const [file, contents] of Object.entries(files)) {
      php.mkdirTree(file.slice(0, file.lastIndexOf("/")));
      php.writeFile(file, contents);
    }
    let driverTests;
    if (options.driver) {
      driverTests = {};
      const mysqli = options.backend === "mysqli";
      const arg = mysqli ? "/copy" : options.backend === "pdo" ? "mysql_sqlite" : "mysql";
      for (const name of mysqli ? ["check", "reference"] : ["check"]) {
        const result = await php.run({
          code: `<?php $argv = ['${name}.php', '${arg}']; require '/copy/tests/native/driver/${name}.php';`,
        });
        if (result.errors || result.exitCode !== 0) throw new Error(result.errors || result.text);
        driverTests[name] = JSON.parse(result.text);
      }
    }
    const path = "/tmp/visits.db";
    if (saved) php.writeFile(path, new Uint8Array(saved.bytes));
    // Distinct requests can fall within the same file timestamp. With OPcache
    // enabled, rewriting eval.php would reuse the previous request's opcodes.
    const scriptPath = "/copy/request.php";
    php.writeFile(scriptPath, `<?php
      [$native, $backend, $visit, $rounds] = json_decode(file_get_contents('/tmp/request.json'), true, 512, JSON_THROW_ON_ERROR);
      require '/copy/fixture.php';`);
    const request_ms = [];
    let metadata;
    for (let i = 0; i < visits; ++i) {
      const visit = i + 1 + (saved?.visit ?? 0);
      php.writeFile("/tmp/request.json", JSON.stringify([native, options.backend, visit, i ? 0 : rounds]));
      const before = performance.now();
      const result = await php.run({ scriptPath });
      request_ms.push(performance.now() - before);
      linear_bytes.push(runtime.HEAPU8.byteLength);
      if (result.errors || result.exitCode !== 0) {
        throw new Error(result.errors || result.text);
      }
      const data = JSON.parse(result.text);
      if (data.visit !== visit || !data.php.startsWith(version + ".")) {
        throw new Error("Wrong PHP runtime or stale database");
      }
      metadata ??= data;
    }
    return {
      data: { ...metadata, startup_ms, request_ms, linear_bytes, phases, driverTests },
      snapshot: { bytes: Array.from(php.readFileAsBuffer(path)), visit: (saved?.visit ?? 0) + visits },
    };
  } finally {
    php.exit();
  }
}
