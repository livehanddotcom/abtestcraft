import {field, now, verify, type Snapshot} from './protocol'

const TRANSPORT = /__abtc|__abtestcraft/i

/**
 * Transport names stay private at any depth of percent-encoding. Only valid `%XX` escapes are decoded, so a literal
 * percent sign in a file name (`20%25-off.png`) can't make decoding fail and still reaches the server.
 */
export function reserved(url: URL) {
  let path = url.pathname
  for (let depth = 0; ; depth++) {
    if (TRANSPORT.test(path)) return true
    if (!path.includes('%')) break
    const next = path.replace(/%([0-9a-f]{2})/gi, (_, hex: string) => String.fromCharCode(parseInt(hex, 16)))
    if (next === path) break
    if (depth === 8) return true
    path = next
  }
  for (const [k,v] of url.searchParams) {
    if (TRANSPORT.test(k) || TRANSPORT.test(v)) return true
  }
  return false
}

export function classify(req: Request, url: URL) {
  const h = req.headers
  const ua = h.get('User-Agent')
  const raw = h.get('Cookie')
  if (req.method !== 'GET' || req.body || url.href.includes('?') || !/^\/[\w/-]*$/.test(url.pathname) ||
      !raw || raw.length > 8192 || !raw.includes('_abtestcraft_vk=') || !ua || /bot|crawl|spider|monitor/i.test(ua) ||
      h.get('Sec-Fetch-Mode') !== 'navigate' || h.get('Sec-Fetch-Dest') !== 'document' ||
      !h.get('Accept')?.includes('text/html') || h.get('Accept')?.includes('turbo-stream')) return
  for (const [name] of h) {
    if (/^(hx-|turbo-|if-|x-abtestcraft-|purpose$|sec-purpose$|x-(sec-)?purpose$|x-moz$|range$|authorization$|x-requested-with$)/i.test(name)) return
  }
  const cookies = new Map<string,string>()
  const aliases = new Set<string>()
  for (const part of raw.split(';')) {
    const pair = part.trimStart()
    const index = pair.indexOf('=')
    const name = pair.slice(0, index)
    const alias = name.replaceAll('.', '_')
    if (index < 1 || !/^[\w.-]+$/.test(name) || aliases.has(alias) || /_identity$/.test(alias) ||
        alias === '_abtestcraft_form' || name === 'CraftSessionId') return
    aliases.add(alias)
    cookies.set(name, pair.slice(index + 1))
  }
  if (cookies.get('_abtestcraft_on') !== '1' || cookies.get('_abtestcraft_consent') === '0' ||
      !/^[\da-f]{8}(-[\da-f]{4}){3}-[\da-f]{12}$/i.test(cookies.get('_abtestcraft_vid') ?? '')) return
  return {ua, cookies, aliases}
}

export async function select(map: Snapshot, path: string, input: NonNullable<ReturnType<typeof classify>>, key: CryptoKey) {
  const {ua, cookies, aliases} = input
  const id = map.paths[path]
  const grant = cookies.get('_abtestcraft_vk')
  if (!id || !grant || grant.length > 2048 ||
      [map.cookies.session,map.cookies.identity].some(n => aliases.has(n.replaceAll('.', '_')))) throw Error('session')
  const parts = grant.split('.')
  const proof = parts.pop()!
  const [v,kid,site,expiry,...items] = parts
  const exp = Number(expiry)
  if (v !== '1' || kid !== map.kid || site !== map.site || !/^\d{10}$/.test(expiry) ||
      exp <= now() || exp > now() + map.cookies.minutes * 60 || !items.length || items.length > 32) throw Error('grant')
  const fields = [parts.join('.'),map.host,map.base,map.build,map.policy,cookies.get('_abtestcraft_vid')!,ua]
  for (const name of map.cookies.consent) fields.push(name, cookies.has(name) ? '1' + cookies.get(name) : '0')
  await verify(key, proof, ['ABTC1/grant', ...fields.map(field)])
  let previous = 0
  let label = ''
  for (const item of items) {
    const match = /^([1-9]\d*)-(control|variant[23]?)-([0-9a-f]{12})$/.exec(item)
    if (!match) throw Error('item')
    const [,tid,variant,code] = match
    const test = map.tests[tid]
    if (Number(tid) <= previous || !test || !test.labels.includes(variant) || test.code !== code ||
        cookies.get(test.cookie) !== variant + '.' + code) throw Error('assignment')
    previous = Number(tid)
    if (tid === id) label = variant
  }
  if (!label) throw Error('owner')
  return {id, label, exp}
}
