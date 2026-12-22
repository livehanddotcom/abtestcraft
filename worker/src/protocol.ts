export const BUILD = 'abtc1.1'
export const LIMIT = 524288
export const KID = '1'
export type Route = {host: string, base: string, site: string, plugin: string, action: string, cp: string}
export type Owner = {cookie: string, code: string, labels: string[], g: string, updated: string}
export type Snapshot = Route & {
  protocol: number, build: string, kid: string, policy: string, dev: boolean,
  issued: number, validUntil: number, truncated?: boolean, tests: Record<string, Owner>, paths: Record<string, string>,
  cookies: {consent: string[], identity: string, session: string, days: number, minutes: number}
}
export type Env = { ABTC_EDGE_SECRET: string }
const encoder = new TextEncoder()
export const now = () => Math.floor(Date.now() / 1000)
export const encode = (bytes: Uint8Array) =>
  btoa(String.fromCharCode(...bytes)).replaceAll('+', '-').replaceAll('/', '_').replace(/=+$/, '')
export const field = (value: string) => encode(encoder.encode(value))
function decode(value: string) {
  const bytes = Uint8Array.from(atob(value.replaceAll('-', '+').replaceAll('_', '/')), c => c.charCodeAt(0))
  if (bytes.length !== 32 || encode(bytes) !== value) throw Error('encoding')
  return bytes
}
let imported: {value: string, key: CryptoKey} | undefined
export async function signingKey(env: Env) {
  const value = env.ABTC_EDGE_SECRET
  if (!value || value.length !== 43) throw Error('key')
  if (imported?.value === value) return imported.key
  const key = await crypto.subtle.importKey('raw', decode(value), {name: 'HMAC', hash: 'SHA-256'}, false, ['sign', 'verify'])
  imported = {value, key}
  return key
}
export async function digest(body: ArrayBuffer) {
  const bytes = new Uint8Array(await crypto.subtle.digest('SHA-256', body))
  return Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('')
}
export async function sign(key: CryptoKey, fields: string[]) {
  return encode(new Uint8Array(await crypto.subtle.sign('HMAC', key, encoder.encode(fields.join('\n')))))
}
export async function verify(key: CryptoKey, proof: string | null, fields: string[]) {
  if (!proof || proof.length !== 43 ||
    !await crypto.subtle.verify('HMAC', key, decode(proof), encoder.encode(fields.join('\n')))) throw Error('proof')
}
export function fields(site: Route, url: URL, purpose: string, at: string, nonce: string) {
  return ['ABTC1', purpose, KID, at, nonce, 'GET', url.protocol.slice(0, -1), site.host, site.site, site.base,
    url.pathname + url.search, purpose === 'copy' ? url.pathname : '-', BUILD]
}
async function read(response: Response) {
  if (!response.body || Number(response.headers.get('content-length')) > LIMIT) throw Error('length')
  const reader = response.body.getReader()
  const chunks = []
  let length = 0
  while (true) {
    const {done, value} = await reader.read()
    if (done) break
    if ((length += value.length) > LIMIT) {
      await reader.cancel()
      throw Error('limit')
    }
    chunks.push(value)
  }
  const bytes = new Uint8Array(length)
  let offset = 0
  for (const chunk of chunks) { bytes.set(chunk, offset); offset += chunk.length }
  return bytes.buffer
}
export async function internal(site: Route, url: URL, key: CryptoKey, copy: boolean) {
  const nonce = encode(crypto.getRandomValues(new Uint8Array(16)))
  const at = String(now())
  const proof = await sign(key, fields(site, url, copy ? 'copy' : 'map', at, nonce))
  const response = await fetch(url.href, {
    method: 'GET', redirect: 'manual', signal: AbortSignal.timeout(copy ? 5000 : 1500),
    headers: {'X-ABTestCraft-Edge': ['1', KID, at, nonce, proof].join('.'),
      'Accept': copy ? 'text/html' : 'application/json', 'User-Agent': 'ABTestCraft Edge/1', 'Accept-Encoding': 'identity'},
    // Cloudflare drops a copy before its signed 120 seconds run out, so a stored copy is never one the
    // Worker must refuse (which would send that visitor to PHP).
    ...(copy ? {cf: {cacheEverything: true, cacheTtlByStatus: {'100-199': -1, '200': 115, '201-599': -1}}}
      : {cache: 'no-store' as const}),
  })
  const h = response.headers
  if (response.status !== 200 || h.has('set-cookie') || h.has('location') || h.has('content-range') ||
      h.has('cf-mitigated') || h.has('content-disposition') || h.has('www-authenticate') ||
      ![null, 'identity'].includes(h.get('content-encoding')) ||
      !h.get('content-type')?.toLowerCase().startsWith(copy ? 'text/html' : 'application/json')) throw Error('origin')
  return {body: await read(response), h, nonce}
}
