// Count same-origin encoded HTTP bodies up to cold readiness. Do not retain
// request URLs, headers, blueprint payloads, response bodies or credentials.
const traffic = { http_bytes: 0, responses: 0, header_lengths: 0, unmeasured: 0 };
const sizes = [];
const responseSize = request => {
  const url = new URL(request.url());
  if (url.origin !== new URL(baseURL).origin || url.pathname.includes("/playground/")) return;
  sizes.push((async () => {
    const response = await request.response();
    if (response?.fromServiceWorker()) return;
    if (!response) throw new Error("Missing static response");
    let bytes = (await request.sizes().catch(() => null))?.responseBodySize;
    if (!(bytes >= 0)) {
      // Some browser-initiated worker requests have no protocol byte count.
      // Use the encoded length only for a complete, successful static GET.
      const length = response.headers()["content-length"];
      if (request.method() !== "GET" || response.status() !== 200 || !/^\d+$/u.test(length ?? "")) {
        throw new Error("Missing HTTP response size");
      }
      bytes = Number(length);
      ++traffic.header_lengths;
    }
    traffic.http_bytes += bytes;
    ++traffic.responses;
  })().catch(() => { ++traffic.unmeasured; }));
};
page.context().on("requestfinished", responseSize);
