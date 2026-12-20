import {BUILD,KID,digest,fields,now,sign,signingKey,verify,type Route,type Env} from './protocol'
import {getMap} from './map'
import {fetchCopy,privateResponse} from './delivery'

export async function check(request: Request, site: Route, env: Env) {
  try {
    const url = new URL(request.url)
    const key = await signingKey(env)
    const match = /^1\.1\.(\d{10})\.([\w-]{22})\.([\w-]{43})$/.exec(request.headers.get('X-ABTestCraft-Edge') ?? '')
    if (!match || request.method !== 'GET' || url.search || request.headers.has('cookie') ||
        Math.abs(Number(match[1])-now()) > 300) throw Error('challenge')
    await verify(key,match[3],fields(site,url,'check',match[1],match[2]))
    const map = await getMap(url.origin,site,key,true)
    let status = 'no-pair'
    for (const [path,id] of Object.entries(map.paths)) {
      const labels = map.tests[id].labels
      if (labels.length < 2) continue
      const page = new URL(url.origin + path)
      status = 'fill-failed'
      try {
        await fetchCopy(map,page,id,labels[0],key)
        status = 'second-failed'
        await fetchCopy(map,page,id,labels[1],key)
        status = 'verified'
      } catch { /* Never acknowledge a merged response. */ }
      break
    }
    const body = JSON.stringify({build:BUILD,kid:KID,site:site.site,status,age:now()-map.issued,
      bytes:new TextEncoder().encode(JSON.stringify(map)).length,count:Object.keys(map.paths).length})
    const proof = await sign(key,['ABTC1/check-result',match[2],site.host,site.site,site.base,BUILD,KID,
      await digest(new TextEncoder().encode(body).buffer)])
    const response = privateResponse(body,{headers:{'Content-Type':'application/json','X-ABTestCraft-Proof':proof}})
    response.headers.set('Cache-Control','private, no-cache, no-store')
    return response
  } catch {
    return privateResponse(null,{status:404})
  }
}
