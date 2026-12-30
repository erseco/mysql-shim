import {build} from 'esbuild';
import {readFileSync, readdirSync, writeFileSync, cpSync} from 'node:fs';
import {builtinModules} from 'node:module';

await build({
  entryPoints: ['worker.js'], bundle: true, format: 'esm', outdir: 'dist',
  platform: 'browser', target: 'es2022', external: builtinModules,
  loader: {'.wasm':'file','.dat':'file','.so':'file','.php':'text'},
  plugins: [{
    name: 'php84',
    setup(api) {
      // Only ship the requested PHP version. Expose binary URLs to esbuild.
      api.onResolve({filter: /@php-wasm\/web-\d-\d/}, args =>
        args.path.includes('web-8-4') ? undefined : {path:args.path, external:true});
      api.onLoad({filter: /php_8_4\.js$/}, ({path}) => ({
        contents: readFileSync(path,'utf8').replace(
          /const dependencyFilename = new URL\((['"][^'"]+\.wasm['"]), import\.meta\.url\)\s*\.href;?/,
          'import dependencyFilename from $1;')
      }));
    }
  }]
});
if (!readdirSync('dist').some(f=>f.endsWith('.wasm'))) throw Error('Missing PHP binary');
const files = {};
for (const dir of ['src','translator']) {
  for (const name of readdirSync('../'+dir,{recursive:true})) {
    if (name.endsWith('.php')) files[dir+'/'+name] = readFileSync('../'+dir+'/'+name,'base64');
  }
}
files['autoload.php'] = readFileSync('../autoload.php','base64');
writeFileSync('dist/bridge.json',JSON.stringify(files));
for (const name of ['index.html','social.jpg','app.js']) cpSync(name,'dist/'+name);
cpSync('../docs/performance.svg','dist/performance.svg');
cpSync('../LICENSE','dist/LICENSE');
cpSync('../THIRD-PARTY-NOTICES.txt','dist/THIRD-PARTY-NOTICES.txt');
// The notices refer to these two files of the translator.
for (const name of ['LICENSE','README.txt']) cpSync('../translator/'+name,'dist/translator/'+name);
