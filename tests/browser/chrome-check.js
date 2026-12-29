// Real-browser check of the tracking script: a visitor in headless Chrome is assigned and counted once,
// keeps their version, has a phone click, a Page Visits goal and a form (once its thank-you message appears, shown by
// removing `hidden` or as a fixed toast; never for a failed submission) counted, comes Back without being counted
// again, and a speculation-rules prefetch of the tested page counts nobody. Pages shown in the same document, as
// Turbo Drive and htmx's boosted links do, are each counted for their own test. Counts are read from the site's
// database (fixture.php). Uses Node's own fetch and WebSocket (Node 22+), no packages.
//
//   node tests/browser/chrome-check.js <base url> <site root>
//
// CHROME_BIN    Chrome to start (headless, throwaway profile); or
// CHROME_PORT   the DevTools port of a Chrome that's already running
// BROWSER_PHP   command that runs PHP for the site (default "php")
// FIXTURE       path to fixture.php as that PHP sees it (default: next to this file)
'use strict';
const { execFileSync, spawn } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const [base, siteRoot] = process.argv.slice(2).map(a => a && a.replace(/\/+$/, ''));
if (!base || !siteRoot) {
  console.error('Usage: node chrome-check.js <base url> <site root>');
  process.exit(2);
}
const phpCmd = (process.env.BROWSER_PHP || 'php').split(' ');
const fixture = process.env.FIXTURE || path.join(__dirname, 'fixture.php');
// The fixture's result: its marked line only, as Craft may print around it
const php = (...args) => {
  const out = execFileSync(phpCmd[0], [...phpCmd.slice(1), fixture, siteRoot, ...args]).toString();
  const line = out.split('\n').find(l => l.startsWith('fixture-result:'));
  if (!line) throw new Error(`No result from fixture.php ${args.join(' ')}:\n${out}`);
  return JSON.parse(line.slice('fixture-result:'.length));
};
const sleep = ms => new Promise(r => setTimeout(r, ms));
const results = [];
const check = (name, ok, detail = '') => {
  results.push(ok);
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${!ok && detail ? `\n       ${detail}` : ''}`);
};

async function startChrome() {
  if (process.env.CHROME_PORT) return { port: +process.env.CHROME_PORT, stop: () => {} };
  const port = 9300 + Math.floor(Math.random() * 500);
  const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'abtestcraft-chrome-'));
  const chrome = spawn(process.env.CHROME_BIN || 'google-chrome', [
    '--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`, '--no-first-run',
    '--no-default-browser-check', '--no-sandbox', '--disable-gpu', 'about:blank',
  ], { stdio: ['ignore', 'ignore', 'pipe'] });
  // Chrome's own messages, shown if it doesn't start
  let stderr = '', exited = null;
  chrome.stderr.on('data', d => { stderr = (stderr + d).slice(-4000); });
  chrome.on('exit', code => { exited = code; });
  // A cold start on a CI runner can take well over 10 s
  for (let i = 0; i < 150 && exited === null; i++) {
    try { await fetch(`http://127.0.0.1:${port}/json/version`); return { port, stop: () => chrome.kill() }; } catch (e) { await sleep(200); }
  }
  chrome.kill();
  throw new Error(`Chrome did not start (${exited === null ? 'no answer in 30 s' : `exited with ${exited}`}):\n${stderr}`);
}

// A tab in its own browser context (its own cookies, like a new visitor), over the DevTools protocol
async function newVisitor(port) {
  const version = await (await fetch(`http://127.0.0.1:${port}/json/version`)).json();
  const ws = new WebSocket(version.webSocketDebuggerUrl);
  await new Promise((res, rej) => { ws.onopen = res; ws.onerror = rej; });
  let id = 0, session = null;
  const pending = new Map(), loadWaiters = [], preload = [];
  ws.onmessage = m => {
    const msg = JSON.parse(m.data);
    if (msg.method === 'Page.loadEventFired') loadWaiters.splice(0).forEach(f => f());
    if (msg.method === 'Preload.prefetchStatusUpdated') preload.push(msg.params);
    const p = pending.get(msg.id);
    if (p) { pending.delete(msg.id); msg.error ? p.rej(new Error(msg.error.message)) : p.res(msg.result); }
  };
  const send = (method, params = {}, s = session) => new Promise((res, rej) => {
    const n = ++id;
    pending.set(n, { res, rej });
    ws.send(JSON.stringify({ id: n, method, params, ...(s ? { sessionId: s } : {}) }));
  });
  const { browserContextId } = await send('Target.createBrowserContext', {}, null);
  const { targetId } = await send('Target.createTarget', { url: 'about:blank', browserContextId }, null);
  session = (await send('Target.attachToTarget', { targetId, flatten: true }, null)).sessionId;
  await send('Page.enable');
  await send('Preload.enable');
  // Headless Chrome says "HeadlessChrome", which the plugin rightly treats as a bot
  await send('Emulation.setUserAgentOverride', { userAgent: version['User-Agent'].replace('HeadlessChrome', 'Chrome') });
  const loaded = () => new Promise(res => loadWaiters.push(res));
  return {
    preload,
    async go(url) { const l = loaded(); await send('Page.navigate', { url: base + url }); await l; },
    async reload() { const l = loaded(); await send('Page.reload'); await l; },
    async back() {
      const h = await send('Page.getNavigationHistory');
      const l = loaded();
      await send('Page.navigateToHistoryEntry', { entryId: h.entries[h.currentIndex - 1].id });
      await Promise.race([l, sleep(3000)]);
    },
    // The next page in the same document, as Turbo Drive does: its content takes the place of this page's, its scripts run
    async swap(url) {
      await this.js(`return fetch(${JSON.stringify(url)}).then(function(r){return r.text();}).then(function(html){
        var next=new DOMParser().parseFromString(html,'text/html');
        history.pushState({},'',${JSON.stringify(url)});
        function run(old){var s=document.createElement('script');
          for(var i=0;i<old.attributes.length;i++){s.setAttribute(old.attributes[i].name,old.attributes[i].value);}
          s.textContent=old.textContent;old.replaceWith(s);}
        next.head.querySelectorAll('script').forEach(function(s){var c=document.importNode(s,true);document.head.append(c);run(c);});
        document.body.replaceWith(document.importNode(next.body,true));
        document.body.querySelectorAll('script').forEach(run);return 1;});`);
      await sleep(1200);
    },
    async js(code) {
      const r = await send('Runtime.evaluate', { expression: `(function(){${code}})()`, awaitPromise: true, returnByValue: true });
      return r.result.value;
    },
    async close() { await send('Target.disposeBrowserContext', { browserContextId }, null).catch(() => {}); ws.close(); },
  };
}

// Add a form to the page and submit it; it answers like an AJAX form: its thank-you message is shown by removing the
// hidden attribute ('hidden'), as a fixed-position toast ('toast'), or never ('never', a failed submission; 'already',
// one on a page that still shows an earlier message).
// Returns the counts from before the submission.
async function submitForm(v, how) {
  const before = php('count', String(submitForm.testId));
  await v.js(`var f=document.createElement('form');f.className='abtc-check';f.innerHTML='<input name="email" value="a@example.com"><button>Send</button>';
    var ok=document.createElement('p');ok.className='abtc-thanks';ok.hidden=${JSON.stringify(how)}!=='already';ok.textContent='Thanks';
    if(${JSON.stringify(how)}==='fade'){ok.hidden=false;ok.style.cssText='position:fixed;opacity:0;transition:opacity 120ms';}
    document.querySelectorAll('form.abtc-check,.abtc-thanks').forEach(function(e){e.remove();});document.body.append(f,ok);
    f.addEventListener('submit',function(e){e.preventDefault();setTimeout(function(){
      if(${JSON.stringify(how)}==='fade'){ok.style.opacity='1';}
      if(${JSON.stringify(how)}==='animate'){ok.hidden=false;ok.animate([{opacity:0},{opacity:1}],{duration:150,delay:300,fill:'backwards'});}
      if(${JSON.stringify(how)}==='hidden'){ok.hidden=false;}
      if(${JSON.stringify(how)}==='toast'){ok.remove();var t=document.createElement('div');t.className='abtc-thanks';t.style.cssText='position:fixed;right:8px;bottom:8px';t.textContent='Thanks';document.body.append(t);}
    },300);});f.querySelector('button').click();return 1;`);
  await sleep(1800);
  return before;
}

(async () => {
  const fx = php('setup');
  submitForm.testId = fx.testId;
  const counts = () => php('count', String(fx.testId));
  // A form that has to be counted: GitHub's machines can take longer than submitForm() waits. Then a moment more, as
  // it mustn't be counted twice.
  const countsOnce = async before => {
    for (let i = 0; i < 10 && (counts().form || 0) === (before.form || 0); i++) await sleep(500);
    await sleep(800);
    return counts();
  };
  const chrome = await startChrome();
  let v;
  const title = () => v.js("var h=document.getElementById('page-title');return h?h.textContent:null;");
  try {
    // A visitor: assigned and counted once, same version on reload and on coming back
    v = await newVisitor(chrome.port);
    const c0 = counts();
    await v.go(fx.tested);
    const first = await title();
    const c1 = counts();
    check('a visitor sees one of the versions', Object.values(fx.titles).includes(first), String(first));
    check('…and is counted once (visitor and impression)', c1.visitors === c0.visitors + 1 && c1.impressions === c0.impressions + 1, JSON.stringify([c0, c1]));
    await v.reload();
    const again = await title();
    await v.go(fx.plain);
    await v.go(fx.tested);
    check('…and keeps their version on reload and on coming back', again === first && (await title()) === first);
    const cookies = await v.js('return document.cookie;');
    check('…scripts see the marker cookie but not the visitor ID (HttpOnly)', /_abtestcraft_on=1/.test(cookies) && !/_abtestcraft_vid/.test(cookies), cookies);

    // A phone click (the call itself is cancelled once the tracking script has seen the click)
    const c2 = counts();
    await v.js("window.addEventListener('click',function(e){e.preventDefault();},{once:true});document.querySelector('a[href^=\"tel:\"]').click();return 1;");
    await sleep(1500);
    const c3 = counts();
    check('a phone click is counted', (c3.phone || 0) === (c2.phone || 0) + 1, JSON.stringify([c2, c3]));

    // The goal page, counted by the page-visit beacon
    await v.go(fx.goal);
    await sleep(1500);
    const c4 = counts();
    check('visiting the goal page counts the Page Visits goal', (c4.page || 0) === (c3.page || 0) + 1, JSON.stringify([c3, c4]));

    // A form goal (advanced mode): counted when the thank-you message appears, however the page shows it
    await v.go(fx.tested);
    const c4f = await submitForm(v, 'never');
    const c4g = counts();
    check('a form whose thank-you message never appears is not counted', (c4g.form || 0) === (c4f.form || 0), JSON.stringify([c4f, c4g]));
    await v.go(fx.tested);
    await submitForm(v, 'already');
    const c4i = counts();
    check('…nor one that fails while an earlier message is still shown', (c4i.form || 0) === (c4f.form || 0), JSON.stringify([c4f, c4i]));
    const c4h = await countsOnce(await submitForm(v, 'hidden'));
    check('…and is counted once its message appears (shown by removing the hidden attribute)', (c4h.form || 0) === (c4g.form || 0) + 1, JSON.stringify([c4g, c4h]));

    // Back to the tested page: no new visitor; restored from the back/forward cache means no new impression
    await v.go(fx.tested);
    await v.js('window.__abtcMark=1;return 1;');
    const c5 = counts();
    await v.go(fx.plain);
    await v.back();
    await sleep(800);
    const restored = await v.js('return window.__abtcMark===1;');
    const c6 = counts();
    check('Back to the tested page shows the same version, with no new visitor', (await title()) === first && c6.visitors === c5.visitors, JSON.stringify([c5, c6]));
    check(restored ? '…restored from the back/forward cache: no new impression' : '…reloaded by the browser: one impression for that view',
      c6.impressions === c5.impressions + (restored ? 0 : 1), JSON.stringify([c5, c6]));
    await v.close();

    // Another visitor whose form says thanks in a fixed-position toast
    v = await newVisitor(chrome.port);
    await v.go(fx.tested);
    const t0 = await submitForm(v, 'toast');
    const t1 = await countsOnce(t0);
    check('a form whose thank-you message is a fixed-position toast is counted', (t1.form || 0) === (t0.form || 0) + 1, JSON.stringify([t0, t1]));
    await v.close();

    // An existing message fades into view without being replaced or changing its text.
    v = await newVisitor(chrome.port);
    await v.go(fx.tested);
    const f0 = await submitForm(v, 'fade');
    const f1 = await countsOnce(f0);
    check('a transparent toast fading in counts once', (f1.form || 0) === (f0.form || 0) + 1, JSON.stringify([f0, f1]));
    await v.close();

    // A message a script fades in after a delay (element.animate()): no DOM change or event when it becomes visible
    v = await newVisitor(chrome.port);
    await v.go(fx.tested);
    const a0 = await submitForm(v, 'animate');
    const a1 = await countsOnce(a0);
    check('a message a script fades in after a delay counts once', (a1.form || 0) === (a0.form || 0) + 1, JSON.stringify([a0, a1]));
    await v.close();

    // Pages shown in the same document (Turbo Drive, htmx's boosted links): a click counts for the page it's on
    const second = () => php('count', String(fx.secondId));
    const phone = async () => {
      await v.js("window.addEventListener('click',function(e){e.preventDefault();},{once:true});document.querySelector('a[href^=\"tel:\"]').click();return 1;");
      await sleep(1200);
    };
    v = await newVisitor(chrome.port);
    await v.go(fx.tested);
    const s0 = second();
    await v.swap(fx.second);
    await phone();
    const s1 = second();
    check('the next tested page, shown in the same document, counts its visitor and their phone click',
      s1.visitors === s0.visitors + 1 && (s1.phone || 0) === (s0.phone || 0) + 1, JSON.stringify([s0, s1]));
    await v.close();
    v = await newVisitor(chrome.port);
    await v.go(fx.second);
    await v.swap(fx.plain);
    await phone();
    const s2 = second();
    check('…and a page after it, with no test, does not count for a goal of that page only',
      s2.visitors === s1.visitors + 1 && (s2.phone || 0) === (s1.phone || 0), JSON.stringify([s1, s2]));
    // The browser's queue for sendBeacon is full
    await v.go(fx.second);
    await v.js('navigator.sendBeacon=function(){return false;};return 1;');
    await phone();
    const s3 = second();
    check('a click sendBeacon refuses to send is sent another way', (s3.phone || 0) === (s2.phone || 0) + 1, JSON.stringify([s2, s3]));
    await v.close();

    // A new visitor on a page that prefetches the tested page: nobody counted until they open it
    v = await newVisitor(chrome.port);
    const p0 = counts();
    await v.go(fx.spec);
    await sleep(2500);
    const p1 = counts();
    const attempt = v.preload.find(s => s.prefetchUrl && s.prefetchUrl.endsWith(fx.tested) && s.status === 'Failure');
    check('a speculation-rules prefetch of the tested page is made and dropped (the plugin answers 410)',
      !!attempt && attempt.prefetchStatus === 'PrefetchFailedNon2XX', JSON.stringify(v.preload.map(s => [s.prefetchUrl, s.status, s.prefetchStatus])));
    check('…and counts nobody', p1.visitors === p0.visitors && p1.impressions === p0.impressions, JSON.stringify([p0, p1]));
    await v.js("document.getElementById('tested').click();return 1;");
    await sleep(2000);
    const p2 = counts();
    check('…then opening the page counts the visitor once', p2.visitors === p1.visitors + 1 && p2.impressions === p1.impressions + 1
      && Object.values(fx.titles).includes(await title()), JSON.stringify([p1, p2]));
    await v.close();
  } catch (e) {
    check('browser check ran', false, e.stack || String(e));
  } finally {
    chrome.stop();
    const failed = results.filter(r => !r).length;
    console.log(`${results.length - failed}/${results.length} passed`);
    process.exit(failed ? 1 : 0);
  }
})();
