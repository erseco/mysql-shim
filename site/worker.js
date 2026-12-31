import { PHP } from '@php-wasm/universal';
import { loadWebRuntime } from '@php-wasm/web';
import code from './query.php';

async function boot() {
  const php = new PHP(await loadWebRuntime('8.4'));
  const files = await (await fetch('./bridge.json')).json();
  for (const [name,data] of Object.entries(files)) {
    const path = '/bridge/'+name;
    const dir = path.slice(0,path.lastIndexOf('/'));
    if (!php.fileExists(dir)) php.mkdir(dir);
    php.writeFile(path,Uint8Array.from(atob(data),c=>c.charCodeAt(0)));
  }
  return php;
}
const runtime = boot();
onmessage = async ({data}) => {
  try {
    const php = await runtime;
    php.writeFile('/input.json',JSON.stringify(data));
    const response = await php.run({code});
    if (response.exitCode) throw Error(response.errors || response.text);
    postMessage(response.json);
  } catch (e) { postMessage({failure:e.message}); }
};
