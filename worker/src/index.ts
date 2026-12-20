import {signingKey, type Route, type Env} from './protocol'
import {classify, reserved, select} from './policy'
import {getMap} from './map'
import {fetchCopy, renew, privateResponse} from './delivery'
import {now} from './protocol'
import {check} from './check'

declare const __ABTC_ROUTES__: Route[]
const routes = __ABTC_ROUTES__.slice().sort((a,b) => b.base.length - a.base.length)

async function pass(request: Request, debug = false) {
  const headers = new Headers(request.headers)
  for (const name of [...headers.keys()]) if (/^x-abtestcraft-/i.test(name)) headers.delete(name)
  const upstream = await fetch(new Request(request, {headers, redirect: 'manual'}), {cache: 'no-store'})
  const response = privateResponse(upstream.body, upstream)
  for (const name of ['X-ABTestCraft-Proof','X-ABTestCraft-Minted']) response.headers.delete(name)
  if (debug) {
    response.headers.set('X-ABTestCraft-Edge-Status', 'pass')
    response.headers.set('X-ABTestCraft-Edge-Reason', 'policy')
  }
  return response
}

export default {
  async fetch(request: Request, env: Env, ctx: ExecutionContext) {
    const url = new URL(request.url)
    const route = routes.find(r => r.host === url.host && url.pathname.startsWith(r.base))
    if (route && url.pathname === route.base + '_abtc-edge-check') return check(request, route, env)
    if (reserved(url)) return privateResponse(null, {status: 404})
    if (!route || url.protocol !== 'https:' && url.hostname !== '127.0.0.1' ||
        url.pathname.startsWith(route.cp) || url.pathname.startsWith(route.action)) return pass(request)
    let debug = false
    try {
      const input = classify(request,url)
      if (input) {
        ctx.passThroughOnException()
        const key = await signingKey(env)
        const map = await getMap(url.origin, route, key)
        debug = map.dev === true
        const {id,label,exp} = await select(map,url.pathname,input,key)
        const response = await fetchCopy(map,url,id,label,key)
        if (now() < exp) return renew(response,map,id,input.cookies)
      }
    } catch {
      // An uncertain optimization can only fall through to the original request once.
    }
    return pass(request,debug)
  },
} satisfies ExportedHandler<Env>
