import { PHP } from "@php-wasm/universal";

// The Node and browser tests reopen the same MEMFS file in independent requests.
// A browser reload restores only the committed SQLite file into a fresh runtime.
export async function exercise(load, options, files, saved = null) {
  const { version, native, manifestUrl, rounds, visits } = options;
  let runtime;
  const emscriptenOptions = {
    processId: 1,
    preRun: [(module) => { runtime = module; }],
  };
  // Profile non-streaming compilation separately. Normal timings keep the stock loader.
  let phases;
  if (options.profile) {
    const before = performance.now();
    const gzip = options.gzip ?? await (await fetch("/module.gz")).arrayBuffer();
    const fetched = performance.now();
    const bytes = await new Response(new Blob([gzip]).stream().pipeThrough(new DecompressionStream("gzip"))).arrayBuffer();
    const decoded = performance.now();
    const module = await WebAssembly.compile(bytes);
    phases = { fetch_ms: options.gzip ? null : fetched - before, decompress_ms: decoded - fetched, compile_ms: performance.now() - decoded };
    emscriptenOptions.instantiateWasm = (imports, accept) => {
      const start = performance.now();
      const instance = new WebAssembly.Instance(module, imports);
      phases.instantiate_ms = performance.now() - start;
      // The stock loader sets up its module reference after this hook returns.
      queueMicrotask(() => accept(instance, module));
      return instance.exports;
    };
  }
  const start = performance.now();
  const php = new PHP(await load(version, {
    extensions: manifestUrl ? [{ source: { format: "manifest", manifestUrl } }] : [],
    emscriptenOptions,
  }));
  const startup_ms = performance.now() - start;
  try {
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
    const path = "/tmp/visits.db";
    if (saved) php.writeFile(path, new Uint8Array(saved.bytes));
    const request_ms = [];
    let metadata;
    for (let i = 0; i < visits; ++i) {
      const visit = i + 1 + (saved?.visit ?? 0);
      const before = performance.now();
      const result = await php.run({
        code: `<?php $native = ${native}; $visit = ${visit}; $rounds = ${i ? 0 : rounds}; require '/copy/fixture.php';`,
      });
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
      data: { ...metadata, startup_ms, request_ms, linear_bytes, phases },
      snapshot: { bytes: Array.from(php.readFileAsBuffer(path)), visit: (saved?.visit ?? 0) + visits },
    };
  } finally {
    php.exit();
  }
}
