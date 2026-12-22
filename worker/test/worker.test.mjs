import {afterAll, expect, it} from 'vitest'
import {Miniflare, convertV4MiniflareOptions} from 'miniflare'
import {randomBytes, createHmac, createHash} from 'node:crypto'
import {readFileSync} from 'node:fs'

const secret = randomBytes(32)
const mac = parts => createHmac('sha256',secret).update(parts.join('\n')).digest('base64url')
const hash = body => createHash('sha256').update(body).digest('hex')
const now = () => Math.floor(Date.now()/1000)
const route = {host:'example.test', site:'1', base:'/', plugin:'1.12', action:'/actions/', cp:'/admin/'}
const cfg = {protocol:1,build:'abtc1.1',kid:'1',...route,policy:hash('policy'),dev:true,
  cookies:{session:'customSession',identity:'customUser',consent:['consent'],days:30,minutes:30},
  paths:{'/page':'1'},tests:{1:{code:'abcdef123456',labels:['control','variant'],g:'a'.repeat(32),
    updated:'123abc',cookie:'_abtestcraft_1_spring-offer'}}}
const vid = '12345678-1234-1234-1234-123456789abc'
const ua = 'Mozilla/5.0 Chrome/126.0'
function headers(label='control', expires=now()+1500) {
  const prefix = '1.1.1.'+expires+'.1-'+label+'-abcdef123456'
  const fields = [prefix,route.host,'/',cfg.build,cfg.policy,vid,ua,'consent','1yes']
  const grant = prefix+'.'+mac(['ABTC1/grant',...fields.map(s=>Buffer.from(s).toString('base64url'))])
  return {'Sec-Fetch-Dest':'document','Sec-Fetch-Mode':'navigate',Accept:'text/html','User-Agent':ua,
    Cookie:'_abtestcraft_vid='+vid+'; _abtestcraft_on=1; consent=yes; _abtestcraft_1_spring-offer='+label+
      '.abcdef123456; _abtestcraft_vk='+grant}
}
let fault, passed = 0, fills = 0, maps = 0
const origin = async req => {
  const url = new URL(req.url)
  const sig = req.headers.get('X-ABTestCraft-Edge')
  if (!sig) {
    passed++
    const css = url.pathname.endsWith('.css')
    return new Response(req.method === 'HEAD'? null:'ordinary'+await req.text(), {headers:{
      'Cache-Control':url.pathname==='/strict'?'no-store':'public, max-age=600','Content-Type':css?'text/css':'text/html'}})
  }
  expect(req.headers.has('cookie')).toBe(false)
  const [,kid,at,nonce,proof] = sig.split('.')
  const isMap = url.pathname.startsWith('/actions/')
  const wire = url.pathname+url.search
  expect(proof).toBe(mac(['ABTC1',isMap?'map':'copy',kid,at,nonce,'GET','https','example.test','1','/',wire,
    isMap?'-':url.pathname,cfg.build]))
  if (isMap) {
    maps++
    const body = JSON.stringify({...cfg,issued:now(),validUntil:now()+60})
    return new Response(body,{headers:{'Content-Type':'application/json','X-ABTestCraft-Proof':
      mac(['ABTC1/map-result',nonce,route.host,'1','/',cfg.build,kid,hash(body)])}})
  }
  fills++
  if (url.pathname === '/first') return new Response(null,{status:404})
  const address = fault==='merged'?wire.replace('-variant-','-control-'):wire
  const body = address.includes('-variant-')?'variant':'control'
  const minted = String(now()-(fault==='stale'?121:0))
  const h = {'Content-Type':'text/html','X-ABTestCraft-Minted':minted,'X-ABTestCraft-Proof':
    mac(['ABTC1/copy-result','1',route.host,'1','/',cfg.build,'/page',address,minted,'120',hash(body)])}
  if (fault==='cookie') h['Set-Cookie']='unsafe=1'
  if (fault==='redirect') h.Location='/'
  return new Response(fault==='changed'?'modified':body,{headers:h,status:fault==='error'?404:200})
}
const script = readFileSync('../src/resources/edge/worker.mjs','utf8')
const mf = new Miniflare(convertV4MiniflareOptions({host:"127.0.0.1",cf:false,modules:true,compatibilityDate:'2026-12-01',
  script:script.replace('__ABTC_ROUTES__',JSON.stringify([route])),
  bindings:{ABTC_EDGE_SECRET:secret.toString('base64url')}, outboundService:origin}))
afterAll(async()=>await mf.dispose())
const get = (h,path='/page',init={})=>mf.dispatchFetch('https://example.test'+path,{headers:h,...init})

it('ships the tested bundle and reserves the transport',async()=>{
  expect(hash(script)).toBe(JSON.parse(readFileSync('../src/resources/edge/manifest.json')).sha256)
  for (const path of ['/page?__abtc=x','/%5f%5fabtestcraft-1','/__abtestcraft-map','/?p=__abtc']) {
    expect((await get({},path)).status).toBe(404)
  }
  expect(passed).toBe(0)
})
it.each(['control','variant'])('serves the authenticated %s copy and renews the existing assignment, visitor and readable page marker',async label=>{
  const res = await get(headers(label))
  expect(await res.text()).toBe(label)
  expect(res.headers.get('Cache-Control')).toBe('private, no-cache')
  expect(res.headers.has('X-ABTestCraft-Proof')).toBe(false)
  const renewals = res.headers.getSetCookie()
  expect(renewals.length).toBe(3)
  const marker = renewals.find(c => c.startsWith('_abtestcraft_on='))
  expect(marker).toMatch(/^_abtestcraft_on=1; Max-Age=2592000; Expires=[^;]+; Path=\/; SameSite=Lax; Secure$/)
  for (const c of renewals.filter(c=>c!==marker)) expect(c).toMatch(/Path=\/; HttpOnly; SameSite=Lax; Secure/)
  expect(maps).toBe(1)
})
it.each(['merged','changed','cookie','stale','redirect','error'])('passes once on %s',async type=>{
  fault = type
  const start = passed
  const before = fills
  try {
    const response = await get(headers('variant'))
    expect(await response.text()).toBe('ordinary')
    expect(response.headers.has('Set-Cookie')).toBe(false)
    expect(passed-start).toBe(1)
    expect(fills-before).toBe(1)
  } finally {fault=null}
})
it('requires a challenge and checks both versions for a collapsed key',async()=>{
  const path = '/_abtc-edge-check'
  expect((await get({},path)).status).toBe(404)
  try {
    for (const failure of [null,'merged']) {
      fault = failure
      expect((await runCheck()).status).toBe(failure?'second-failed':'verified')
    }
  } finally {fault=null}
})
async function runCheck() {
  const path = '/_abtc-edge-check'
  const at = String(now())
  const nonce = randomBytes(16).toString('base64url')
  const signature = mac(['ABTC1','check','1',at,nonce,'GET','https',route.host,'1','/',path,'-',cfg.build])
  const result = await get({'X-ABTestCraft-Edge':['1','1',at,nonce,signature].join('.')},path)
  const text = await result.text()
  expect(result.headers.get('X-ABTestCraft-Proof')).toBe(mac(['ABTC1/check-result',nonce,route.host,'1','/',cfg.build,'1',hash(text)]))
  return JSON.parse(text)
}
it('tries the next pair and stops on the verified address',async()=>{
  const before = fills
  const original = cfg.paths
  try {
    cfg.paths = {'/first':'1','/page':'1','/unused':'1'}
    expect(await runCheck()).toMatchObject({status:'verified',tried:['/first','/page']})
    expect(fills-before).toBe(3)
  } finally {
    cfg.paths = original
    await runCheck()
  }
})
it('skips a recorded page in Check and passes each return to the server exactly once',async()=>{
  const original = cfg.paths
  try {
    cfg.paths = {'/first':'1'}
    expect(await runCheck()).toMatchObject({status:'fill-failed',tried:['/first']})
    cfg.paths = {}
    const before = fills
    const visits = passed
    expect(await runCheck()).toMatchObject({status:'no-pair',tried:[]})
    for (let n=0;n<3;n++) expect(await (await get(headers(),'/first')).text()).toBe('ordinary')
    expect(passed-visits).toBe(3)
    expect(fills).toBe(before)
    cfg.truncated = true
    expect(await runCheck()).toMatchObject({status:'incomplete'})
  } finally {
    cfg.paths = original
    delete cfg.truncated
    await runCheck()
  }
})
it('passes every uncertain navigation and preserves a POST body',async()=>{
  const start = fills
  const base = headers()
  for (const name of ['Turbo-Frame','HX-Request','Purpose','Sec-Purpose','X-Moz','Range','Authorization',
    'If-None-Match','X-Requested-With','Sec-Fetch-Mode','Sec-Fetch-Dest','User-Agent','Accept']) {
    expect(await (await get({...base,[name]:'other'})).text()).toBe('ordinary')
  }
  for (const cookie of ['customSession=x','customUser=y','_abtestcraft_form=z','CraftSessionId=1','consent=no']) {
    expect(await (await get({...base,Cookie:base.Cookie+'; '+cookie})).text()).toBe('ordinary')
  }
  for (const [a,b] of [['yes','no'],['control','variant'],[vid,'a'+vid.slice(1)]]) {
    expect(await (await get({...base,Cookie:base.Cookie.replace(a,b)})).text()).toBe('ordinary')
  }
  for (const path of ['/page?utm_source=a','/page?abtestcraft=control','/page/p2','/page/','/admin/x','/actions/x']) {
    expect(await (await get(base,path)).text()).toBe('ordinary')
  }
  expect(await (await get(headers('control',now()-1))).text()).toBe('ordinary')
  expect(await (await get(base,'/page',{method:'POST',body:'abc'})).text()).toBe('ordinaryabc')
  expect(fills).toBe(start)
})
it('keeps the site caching of assets and an origin no-store on pages',async()=>{
  const asset = await get({Accept:'text/css','Sec-Fetch-Dest':'style',Cookie:'x=1'},'/site.css')
  expect(asset.headers.get('Cache-Control')).toBe('public, max-age=600')
  expect(asset.headers.has('CDN-Cache-Control')).toBe(false)
  const page = await get({Accept:'text/html','Sec-Fetch-Dest':'document'},'/about')
  expect(page.headers.get('Cache-Control')).toBe('private, no-cache')
  const strict = await get(headers(),'/strict')
  expect(await strict.text()).toBe('ordinary')
  expect(strict.headers.get('Cache-Control')).toBe('private, no-cache, no-store')
  expect(strict.headers.get('CDN-Cache-Control')).toBe('private, no-cache, no-store')
})
it('replaces a stored map at its deadline instead of sending the visitor to PHP',async()=>{
  // Cloudflare's cache can return the map in the second its max-age runs out (seen on staging).
  const fresh = new Miniflare(convertV4MiniflareOptions({host:"127.0.0.1",cf:false,modules:true,
    compatibilityDate:'2026-12-01',script:script.replace('__ABTC_ROUTES__',JSON.stringify([route])),
    bindings:{ABTC_EDGE_SECRET:secret.toString('base64url')}, outboundService:origin}))
  try {
    const nonce = randomBytes(16).toString('base64url')
    const body = JSON.stringify({...cfg,issued:now()-60,validUntil:now()})
    const caches = await fresh.getCaches()
    await caches.default.put('https://example.test/__abtestcraft-map/abtc1.1/1/1', new Response(body,{headers:{
      'Cache-Control':'public, max-age=60','X-Nonce':nonce,
      'X-Proof':mac(['ABTC1/map-result',nonce,route.host,'1','/',cfg.build,'1',hash(body)])}}))
    const [start, before] = [passed, maps]
    const res = await fresh.dispatchFetch('https://example.test/page',{headers:headers('variant')})
    expect(await res.text()).toBe('variant')
    expect(res.headers.get('X-ABTestCraft-Edge-Status')).not.toBe('pass')
    expect(maps-before).toBe(1)
    expect(passed-start).toBe(0)
  } finally {await fresh.dispose()}
})
