import { build } from 'esbuild'
import { createHash } from 'node:crypto'
import { mkdir, writeFile } from 'node:fs/promises'
const dir = '../src/resources/edge'
await mkdir(dir, { recursive: true })
const { outputFiles: [output] } = await build({
  entryPoints: ['src/index.ts'], format: 'esm', bundle: true, write: false, target: 'es2022',
})
if (output.text.split('__ABTC_ROUTES__').length !== 2) throw Error('Route placeholder missing')
await writeFile(dir + '/worker.mjs', output.contents)
await writeFile(dir + '/manifest.json', JSON.stringify({
  build: 'abtc1.1', compatibilityDate: '2026-12-01',
  sha256: createHash('sha256').update(output.contents).digest('hex'),
}, null, 2) + '\n')
