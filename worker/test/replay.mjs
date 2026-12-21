import {createServer} from 'node:http'
// pnpm exec node test/replay.mjs [site|mysql] [replay|load|browser]
// All origin I/O goes through the isolated site's stdio adapter.
import {Miniflare,convertV4MiniflareOptions} from 'miniflare'
import {spawn} from 'node:child_process'
import {createInterface} from 'node:readline'
import {randomBytes} from 'node:crypto'
import {readFileSync} from 'node:fs'
import assert from 'node:assert/strict'
import {once} from 'node:events'
import {chromium} from 'playwright-core'

const [, ,engine='site',mode='replay'] = process.argv
assert(['site','mysql'].includes(engine))
const site = '/tmp/abtc-l2/'+engine
const origin = 'http://127.0.0.1:' + (engine==='site'?'8951':'8953')
const secret = randomBytes(32).toString('base64url')
const driver = spawn('docker',['exec','-i','ddev-europa-museum-web','/tmp/nox.sh',site,
  'python3','vendor/livehand/abtestcraft/tests/ci/edge-origin.py'],{stdio:['pipe','pipe','inherit']})
const lines = createInterface({input:driver.stdout})[Symbol.asyncIterator]()
driver.stdin.write(secret+'\n')
let mf, routes, serial = Promise.resolve()
const script = readFileSync('../src/resources/edge/worker.mjs','utf8')
function rpc(cmd) {
  const result = serial.then(async()=>{
    driver.stdin.write(JSON.stringify(cmd)+'\n')
    const {done,value} = await lines.next()
    if (done) throw Error('origin adapter closed')
    return JSON.parse(value)
  })
  serial = result.catch(()=>{})
  return result
}
const fixture = fixture => rpc({fixture})
const pending = []
let scheduled = false
function http(message) {
  if (mode!=='load') return rpc(message)
  return new Promise((resolve,reject)=>{
    pending.push({message,resolve,reject})
    if (!scheduled) {
      scheduled=true
      setTimeout(async()=>{
        scheduled=false
        const group=pending.splice(0,3)
        try {
          const results=await rpc(group.map(item=>item.message))
          group.forEach((item,i)=>item.resolve(results[i]))
        } catch (e) {group.forEach(item=>item.reject(e))}
      },2)
    }
  })
}
const cdn = new Map()
const counters = {pass:0,fill:0,hit:0,map:0,post:0}
let rewrite = false
async function upstream(req) {
  const url = new URL(req.url)
  assert.equal(url.origin,origin)
  const fill = url.searchParams.has('__abtc')
  const map = url.pathname.endsWith('/edge/map')
  if (fill || map) {
    assert(!req.headers.has('cookie'))
    assert(req.headers.has('x-abtestcraft-edge'))
  }
  const stored = cdn.get(url.href)
  if (fill && stored && stored.until > Date.now()) {
    counters.hit++
    const res = stored.response.clone()
    res.headers.set('cf-cache-status','HIT')
    return res
  }
  counters[fill?'fill':map?'map':req.method==='POST'?'post':'pass']++
  const result = await http({method:req.method,path:url.pathname+url.search,headers:[...req.headers],
    body:Buffer.from(await req.arrayBuffer()).toString('base64'),rewrite})
  const response = new Response([204,304].includes(result.status)||req.method==='HEAD'?null:Buffer.from(result.body,'base64'),
    {status:result.status,headers:result.headers})
  if (fill && response.ok) {
    assert(!response.headers.has('Set-Cookie'))
    cdn.set(url.href,{until:Date.now()+120000,response:response.clone()})
  }
  return response
}

async function reset() {
  if (mf) await mf.dispose()
  cdn.clear()
  mf = new Miniflare(convertV4MiniflareOptions({
    modules:true,host:'127.0.0.1',cf:false,compatibilityDate:'2026-12-01',
    script:script.replace('__ABTC_ROUTES__',JSON.stringify(routes)),
    bindings:{ABTC_EDGE_SECRET:secret},outboundService:upstream,
  }))
  await mf.ready
}
const ua = 'Mozilla/5.0 Chrome/126.0'
async function visit(jar,path='/campaign',form=null,worker=true) {
  const headers = {'Cookie':Object.entries(jar).map(([k,v])=>k+'='+v).join('; '),
    'User-Agent':ua,Accept:'text/html','Sec-Fetch-Mode':'navigate','Sec-Fetch-Dest':'document'}
  const init = {headers}
  if (form) {
    headers['Content-Type']='application/x-www-form-urlencoded'
    init.method='POST'
    init.body=new URLSearchParams(form).toString()
  }
  const res = worker?await mf.dispatchFetch(origin+path,init):await upstream(new Request(origin+path,init))
  const text = await res.text()
  assert.equal(res.status,200,path)
  if (!form) assert.match(res.headers.get('cache-control'),/private/)
  assert(!res.headers.has('X-ABTestCraft-Proof'))
  for (const line of res.headers.getSetCookie()) {
    const [name,value] = line.split(';')[0].split('=')
    if (value && !/;\s*max-age=0(?:;|$)/i.test(line)) jar[name]=value
    else delete jar[name]
  }
  if (form) assert.equal(JSON.parse(text).success,true)
  return text
}

const page = '/actions/abtestcraft/track/page'
const marker = 'data-abtc-edge="1"'
const delta = (before,after) => Object.fromEntries(Object.entries(after).map(([key,value])=>
  [key,typeof value==='number'?value-(before[key]||0):delta(before[key]||{},value)]))
async function replay(layer,forced=false) {
  await rpc({layer})
  const baseline = await fixture('stats')
  const byGoal = await fixture('breakdown')
  const on = layer===2 && !forced
  for (const label of ['control','variant']) {
    await fixture(label)
    await reset()
    const jar = {}
    let plain
    for (let i=0;i<4;i++) {
      if (forced) delete jar._abtestcraft_vk
      rewrite=i%2===1
      const passes = counters.pass
      const html = await visit(jar)
      assert(html.includes('"variant":"'+label+'"'))
      assert(html.includes('<h1>Spring campaign'+(label==='control'?'':' B')+'</h1>'))
      const edge = on && i>0
      assert.equal(html.includes(marker),edge,'delivery '+i+' '+JSON.stringify(counters))
      assert.equal(counters.pass-passes,edge?0:1)
      if (!i) plain=html
      assert(html.replace(' '+marker,'')===plain)
      await visit(jar,page,{url:origin+'/campaign',...(edge?{edgeView:'1'}:{})})
    }
    for (const conversionType of ['phone','phone','form','download','custom']) {
      await visit(jar,'/actions/abtestcraft/track/convert',{testHandle:'campaignLayout',conversionType})
    }
    await visit(jar,page,{url:origin+'/about'})
    if (on) {
      const before = await fixture('stats')
      const html = await visit(jar)
      assert(html.includes(marker), JSON.stringify({label,counters,cookies:Object.keys(jar),elapsed:process.uptime()}))
      assert.deepEqual(await fixture('stats'),before)
      console.log('reconciled dropped beacon',label,1)
    }
    // Same fifth PHP visit and test end in each cohort. The deliberate missing report above is extra.
    const changed = {...jar,_abtestcraft_consent:'0'}
    const passes = counters.pass
    assert(!(await visit(changed)).includes(marker))
    assert.equal(counters.pass,passes+1)
    await fixture('end')
    await reset()
    assert(!(await visit(jar)).includes(marker))
  }
  const counts = delta(baseline,await fixture('stats'))
  const breakdown = delta(byGoal,await fixture('breakdown'))
  console.log('layer',layer,forced?'forced-pass':'',counts)
  return {counts,breakdown:Object.fromEntries(Object.entries(breakdown).filter(([,v])=>v))}
}

async function browser() {
  await rpc({layer:2})
  await fixture('variant')
  await reset()
  const browser = await chromium.launch({executablePath:'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    headless:true,args:['--disable-background-networking','--disable-component-update']})
  const views = []
  const server = createServer(async(req,res)=>{
    try {
      const url = new URL(req.url,origin)
      const beacon = req.method==='POST' && (url.pathname===page ||
        url.pathname==='/index.php' && url.searchParams.get('p')?.endsWith(page.slice(1)))
      if (url.origin!==origin || !(url.pathname==='/campaign' || beacon)) return res.writeHead(404).end()
      const chunks=[]
      for await (const chunk of req) chunks.push(chunk)
      const body=beacon?Buffer.concat(chunks):undefined
      const result = await mf.dispatchFetch(url.href,{method:req.method,headers:req.headers,body})
      const headers=Object.fromEntries(result.headers)
      for (const name of ['transfer-encoding','content-length','connection','content-encoding']) delete headers[name]
      headers['set-cookie']=result.headers.getSetCookie()
      res.writeHead(result.status,headers)
      res.end(Buffer.from(await result.arrayBuffer()))
      if (beacon) views.push(body.includes(Buffer.from('name="edgeView"')))
      else console.log('navigation',req.headers['sec-fetch-mode'],req.headers['sec-fetch-dest'],result.headers.get('x-abtestcraft-edge-status'))
    } catch {res.writeHead(502).end()}
  })
  try {
    server.listen(+new URL(origin).port,'127.0.0.1')
    await once(server,'listening')
    const tab = await browser.newPage({serviceWorkers:'block',userAgent:ua})
    await tab.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():route.abort())
    const start = await fixture('stats')
    for (let i=0;i<3;i++) {
      await tab.goto(origin+'/campaign')
      await tab.waitForTimeout(1000)
      assert.equal(await tab.locator('[data-abtc-edge]').count(),i===0?0:1)
      assert.equal(await tab.locator('h1').first().innerText(),'Spring campaign B')
    }
    assert.deepEqual(views,[false,true,true])
    const result=delta(start,await fixture('stats'))
    assert.equal(result.variant.impressions,3)
    console.log('Chromium ordinary/fill/hit',views,'impressions',result.variant.impressions)
  } finally {server.close(); await browser.close()}
}

async function changes() {
  // A map can outlive the switch or its Blitz prerequisite. Only the visitor counts.
  for (const layer of [1,0]) {
    await rpc({layer:2})
    await fixture('variant')
    await reset()
    const member = {}
    await visit(member)
    assert((await visit(member)).includes(marker))
    await rpc({layer})
    cdn.clear()
    const before = await fixture('stats')
    const fills = counters.fill
    assert(!(await visit(member)).includes(marker))
    assert.equal(counters.fill, fills+1)
    const counts = delta(before,await fixture('stats'))
    assert.equal(counts.variant.impressions,1)
    assert.equal(counts.control.impressions,0)
    assert.equal(counts.variant.rows + counts.control.rows,0)
  }
  await rpc({layer:2,consent:true})
  await fixture('variant')
  await reset()
  const jar = {_abtestcraft_consent:'1'}
  await visit(jar)
  assert((await visit(jar)).includes(marker))
  assert(!(await visit(jar,'/about/team')).includes(marker))
  assert.equal(jar._abtestcraft_vk.split('.').length,7)
  assert((await visit(jar,'/about/team')).includes(marker))
  assert((await visit(jar)).includes(marker))
  for (const [name,value] of [['_abtestcraft_consent','0'],['CraftSessionId',''],['_abtestcraft_form','1']]) {
    const before=counters.pass
    const other={...jar,[name]:value}
    assert(!(await visit(other)).includes(marker))
    assert.equal(counters.pass,before+1)
    if (name==='_abtestcraft_consent') assert(!other._abtestcraft_vid && !other._abtestcraft_vk)
  }
  await fixture('disabled')
  // Cold storage with the previous map must fail at the origin.
  cdn.clear()
  const rejected=await visit({...jar})
  console.log('stale map',rejected.includes(marker),rejected.match(/<h1>[^<]*<\/h1>/)?.[0],counters)
  assert(!rejected.includes(marker) && rejected.includes('<h1>Spring campaign</h1>'))
  await reset()
  const updated=await visit({...jar})
  assert(!updated.includes(marker) && updated.includes('<h1>Spring campaign</h1>'))
  console.log('multi-membership, consent withdrawal, session, form, stale cold and disabled version passed')
}

async function load() {
  await fixture('control')
  for (const path of ['/campaign','/about/team']) {
    for (const layer of [1,2,2,1,1,2]) {
      await rpc({layer})
      await reset()
      const jar={}
      const warm=await visit(jar,path)
      for (let i=0;i<20;i++) await visit(jar,path)
      const start={...counters}
      const times=[]
      const sample=async()=>{
        const t=performance.now()
        const body=await visit({...jar},path)
        times.push(performance.now()-t)
        assert(body.replace(' '+marker,'')===warm)
      }
      for (let i=0;i<300;i++) await sample()
      times.sort((a,b)=>a-b)
      const mean=times.reduce((s,x)=>s+x,0)/times.length
      const begin=performance.now()
      for (let i=0;i<200;i++) await Promise.all([sample(),sample(),sample()])
      console.log(path,layer,'mean/p50/p95 ms, c3 rps',
        [mean,times[150],times[285],600000/(performance.now()-begin)].map(x=>x.toFixed(2)),delta(start,counters))
    }
  }
}

try {
  routes = JSON.parse((await lines.next()).value)
  if (mode==='load') await load()
  else if (mode==='browser') await browser()
  else if (mode==='changes') await changes()
  else {
    await fixture('goals')
    const off = await replay(0)
    for (const [layer,forced] of [[1,false],[2,true],[2,false]]) {
      const result = await replay(layer,forced)
      assert.deepEqual(result,off)
    }
    assert(counters.hit>=4 && counters.fill>=2)
    console.log(engine,'equivalence passed',counters)
  }
} finally {
  if (mf) await mf.dispose()
  if (driver.exitCode===null) {
    if (mode==='replay') await fixture('remove-goals').catch(()=>{})
    await fixture('reset').catch(()=>{})
    await fixture('clear').catch(()=>{})
    driver.stdin.end()
    await once(driver,'exit')
  }
}
