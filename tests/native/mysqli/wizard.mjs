// Generate the Playground's existing installer fixture without hard-coding a WASM mount.
import { randomBytes } from 'node:crypto';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const runtime = pathToFileURL(resolve(process.argv[2], 'src/runtime') + '/');
const { buildWizardScript } = await import(new URL('wizard-script.js', runtime));
const { FS_ROOT } = await import(new URL('bootstrap-paths.js', runtime));
const source = buildWizardScript({
  install: { empresa: 'Example Lab', codpais: 'ESP', tipoidfiscal: 'CIF', cifnif: 'A00000000' },
  admin: { username: 'lab_admin', email: 'admin@example.invalid', password: randomBytes(16).toString('hex') },
});
if (!source.includes(FS_ROOT)) throw new Error('Review the upstream wizard mount point');
process.stdout.write(source.replaceAll("'" + FS_ROOT + '/', "FS_FOLDER . '/"));
