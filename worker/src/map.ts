import { BUILD, KID, LIMIT, digest, internal, now, verify, type Route, type Snapshot } from './protocol'

export function validate(data: Snapshot, route: Route) {
  const c = data.cookies
  if (data.protocol !== 1 || data.build !== BUILD || data.kid !== KID ||
      data.site !== route.site || data.host !== route.host || data.base !== route.base ||
      data.action !== route.action || data.cp !== route.cp || data.plugin !== route.plugin ||
      !Number.isInteger(data.issued) || data.validUntil !== data.issued + 60 ||
      data.issued > now() || data.validUntil <= now() || !/^[a-f0-9]{64}$/.test(data.policy) ||
      !c.session || !c.identity || !Array.isArray(c.consent) || !Number.isInteger(c.days) ||
      c.days < 1 || c.days > 365 || !Number.isInteger(c.minutes) || c.minutes < 1 || c.minutes > 120 ||
      Object.keys(data.paths).length > 2000 || Object.keys(data.tests).length > 2000) throw Error('map')
  for (const [id, owner] of Object.entries(data.tests)) {
    if (!/^[1-9]\d*$/.test(id) || !/^[0-9a-f]{12}$/.test(owner.code) ||
        !/^[0-9a-f]{32}$/.test(owner.g) || !/^[0-9a-f]+$/.test(owner.updated) ||
        !owner.cookie.startsWith('_abtestcraft_' + data.site + '_') || !/^[\w-]+$/.test(owner.cookie) ||
        !Array.isArray(owner.labels) || !owner.labels.length ||
        owner.labels.some(l => !/^(control|variant[23]?)$/.test(l))) throw Error('owner')
  }
  for (const [path,id] of Object.entries(data.paths)) {
    if (!path.startsWith(route.base) || !/^\/[a-zA-Z0-9_/-]*$/.test(path) ||
        !Object.hasOwn(data.tests,id)) throw Error('path')
  }
  return data
}

const parsed = new Map<string, {key: CryptoKey, map: Snapshot}>()
export async function getMap(origin: string, route: Route, key: CryptoKey, fresh = false) {
  const started = now()
  const address = origin + route.base + '__abtestcraft-map/' + BUILD + '/' + route.site + '/' + KID
  const current = parsed.get(address)
  if (!fresh && current?.key === key && current.map.issued <= started && current.map.validUntil > started) {
    return current.map
  }
  const cache = caches.default
  const cached = fresh ? undefined : await cache.match(address)
  let body: ArrayBuffer, nonce: string, proof: string | null
  if (cached) {
    if (Number(cached.headers.get('Content-Length')) > LIMIT) throw Error('length')
    body = await cached.arrayBuffer()
    nonce = cached.headers.get('X-Nonce') ?? ''
    proof = cached.headers.get('X-Proof')
  } else {
    const result = await internal(route, new URL(route.action + 'abtestcraft/edge/map', origin), key, false)
    body = result.body
    nonce = result.nonce
    proof = result.h.get('X-ABTestCraft-Proof')
  }
  if (body.byteLength > LIMIT) throw Error('size')
  await verify(key, proof, ['ABTC1/map-result', nonce, route.host, route.site, route.base, BUILD, KID, await digest(body)])
  const map = validate(JSON.parse(new TextDecoder('utf-8', {fatal: true}).decode(body)), route)
  map.validUntil = Math.min(map.validUntil, started + 60)
  if (!cached) {
    await cache.put(address, new Response(body, {headers: {
      'Cache-Control': 'public, max-age=' + Math.max(0, map.validUntil - now()), 'X-Nonce': nonce, 'X-Proof': proof!,
    }}))
  }
  parsed.set(address, {key, map})
  return map
}
