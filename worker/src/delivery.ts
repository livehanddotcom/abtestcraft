import {BUILD, KID, digest, internal, now, verify, type Snapshot} from './protocol'

export function privateResponse(body: BodyInit | null, init: ResponseInit = {}) {
  const response = new Response(body, init)
  // Keep an origin's stronger no-store (account and form pages): private alone would let browsers store them.
  const value = /no-store/i.test(response.headers.get('Cache-Control') ?? '') ? 'private, no-cache, no-store' : 'private, no-cache'
  for (const name of ['Cache-Control','CDN-Cache-Control','Cloudflare-CDN-Cache-Control']) {
    response.headers.set(name, value)
  }
  response.headers.delete('Surrogate-Control')
  return response
}

export async function fetchCopy(map: Snapshot, url: URL, id: string, label: string, key: CryptoKey) {
  const t = map.tests[id]
  const wire = url.pathname + '?__abtc=__abtestcraft-' + [id, label, t.code, 'g' + t.g, t.updated].join('-')
  const {body,h} = await internal(map, new URL(url.origin + wire), key, true)
  const minted = h.get('X-ABTestCraft-Minted') ?? ''
  if (!/^\d{10}$/.test(minted) || /cookie|authorization|\*/i.test(h.get('vary') ?? '') ||
      /nonce-/i.test(h.get('content-security-policy') ?? '')) throw Error('headers')
  await verify(key, h.get('X-ABTestCraft-Proof'), ['ABTC1/copy-result', KID, map.host, map.site, map.base,
    BUILD, url.pathname, wire, minted, '120', await digest(body)])
  if (Number(minted) > now() || now() >= Number(minted) + 120 || now() >= map.validUntil || now() < map.issued) {
    throw Error('expired')
  }
  const headers = new Headers()
  for (const [name,value] of h) {
    if (/^(content-type|content-language|content-security-policy(-report-only)?|x-(robots-tag|content-type-options|frame-options)|referrer-policy|permissions-policy|strict-transport-security|cross-origin-(opener|resource|embedder)-policy)$/i.test(name)) {
      headers.append(name, value)
    }
  }
  const response = privateResponse(body, {headers})
  if (map.dev) {
    const hit = h.get('cf-cache-status') === 'HIT'
    response.headers.set('X-ABTestCraft-Edge-Status', hit ? 'hit' : 'fill')
    response.headers.set('X-ABTestCraft-Edge-Reason', hit ? 'stored' : 'origin')
  }
  return response
}

export function renew(response: Response, map: Snapshot, id: string, cookies: Map<string,string>) {
  const age = map.cookies.days * 86400
  const expires = new Date((now() + age) * 1000).toUTCString()
  // Keep the existing readable page-beacon marker alive for as long as the visitor ID.
  for (const name of [map.tests[id].cookie, '_abtestcraft_vid', '_abtestcraft_on']) {
    const scope = name === '_abtestcraft_on' ? '' : '; HttpOnly'
    response.headers.append('Set-Cookie', name + '=' + cookies.get(name) +
      '; Max-Age=' + age + '; Expires=' + expires + '; Path=/' + scope + '; SameSite=Lax; Secure')
  }
  return response
}
