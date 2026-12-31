// A real Chrome for tests, over its DevTools protocol: each visitor has their own cookies. No packages (Node 22+).
import { spawn } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { connect } from 'node:tls';
import { AT, newPlace } from './visitor.mjs';

export const sleep = ms => new Promise(done => setTimeout(done, ms));

/** The key of the certificate at AT. Chrome is told to trust that one: it keeps no page from a site whose certificate it doubts */
const keyAt = () => new Promise((done, failed) => {
  const socket = connect({ host: AT.hostname, port: AT.port, rejectUnauthorized: false }, () => {
    const key = socket.getPeerX509Certificate().publicKey.export({ type: 'spki', format: 'der' });
    socket.destroy();
    done(createHash('sha256').update(key).digest('base64'));
  }).on('error', failed);
});

export async function startChrome(flags = []) {
  if (AT) flags = [...flags, `--host-resolver-rules=MAP * ${AT.host}`, `--ignore-certificate-errors-spki-list=${await keyAt()}`];
  const port = 9300 + Math.floor(Math.random() * 600);
  const child = spawn(process.env.CHROME_BIN ?? 'google-chrome', [
    '--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${mkdtempSync(join(tmpdir(), 'abtestcraft-chrome-'))}`,
    '--no-first-run', '--no-default-browser-check', '--no-sandbox', '--disable-gpu', ...flags, 'about:blank',
  ], { stdio: 'ignore' });
  let info;
  for (let i = 0; i < 150 && !info; i++) {
    info = await fetch(`http://127.0.0.1:${port}/json/version`).then(r => r.json(), () => sleep(200));
  }
  const socket = new WebSocket(info.webSocketDebuggerUrl);
  await new Promise((done, failed) => { socket.onopen = done; socket.onerror = failed; });
  const waiting = new Map(), tabs = new Map();
  let id = 0;
  socket.onmessage = ({ data }) => {
    const message = JSON.parse(data), call = waiting.get(message.id);
    waiting.delete(message.id);
    if (call) message.error ? call.failed(new Error(message.error.message)) : call.done(message.result);
    else tabs.get(message.sessionId)?.(message.method, message.params);
  };
  const send = (method, params = {}, sessionId) => new Promise((done, failed) => {
    waiting.set(++id, { done, failed });
    socket.send(JSON.stringify({ id, method, params, sessionId }));
  });
  const stop = () => { socket.close(); child.kill(); };

  const visitor = base => newVisitor(send, tabs, base, info['User-Agent'].replace('HeadlessChrome', 'Chrome'));

  return {
    stop, visitor,
    /** What it sends with a page, for the visitors in visitor.mjs who have to get the same ready pages */
    async likeness(base, path) {
      const one = await visitor(base), own = /^(:.*|connection|cookie|host|x-forwarded-for)$/i;
      await one.go(path);
      const headers = Object.fromEntries(Object.entries(one.pages[0].sent).filter(([name]) => !own.test(name))
        .map(([name, value]) => [name.toLowerCase(), value]));
      await one.close();
      return { headers, userAgent: headers['user-agent'] };
    },
  };
}

/** @param first Their first tab, if this is another one: all of them have the same cookies */
async function newVisitor(send, tabs, base, userAgent, first = null) {
  const { browserContextId, place } = first ?? { ...await send('Target.createBrowserContext'), place: newPlace() };
  const { targetId } = await send('Target.createTarget', { url: 'about:blank', browserContextId });
  const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
  const tab = (method, params) => send(method, params, sessionId);
  const isReport = url => /track(\/|%2F)page/.test(url);
  let loads = [], sentReports = 0, reports = 0;
  const pages = [], codes = new Map(), sent = new Map();
  tabs.set(sessionId, (method, params) => {
    if (method === 'Page.loadEventFired') loads.splice(0).forEach(done => done());
    if (method === 'Network.requestWillBeSent' && isReport(params.request.url)) sentReports++;
    if (method === 'Network.requestWillBeSentExtraInfo') sent.set(params.requestId, params.headers);
    // The code that was really sent: a page that hasn't changed (304) is a 200 to everything else
    if (method === 'Network.responseReceivedExtraInfo') codes.set(params.requestId, params.statusCode);
    if (method !== 'Network.responseReceived') return;
    const { url, headers: all, protocol } = params.response;
    const headers = Object.fromEntries(Object.entries(all).map(([name, value]) => [name.toLowerCase(), value]));
    const [cache, kind] = [headers['cf-cache-status'], headers['x-abtestcraft-page']];
    if (params.type === 'Document') {
      pages.push({
        url, protocol, cache, kind, isCopy: kind === 'copy',
        get code() { return codes.get(params.requestId); }, get sent() { return sent.get(params.requestId); },
      });
    }
    if (isReport(url)) reports++;
  });
  for (const part of ['Page', 'Runtime', 'Network']) await tab(`${part}.enable`);
  await tab('Emulation.setUserAgentOverride', { userAgent });
  // Each somewhere else, like the visitors in visitor.mjs
  await tab('Network.setExtraHTTPHeaders', { headers: { 'X-Forwarded-For': place } });
  const during = (act, most = 10000) => new Promise(done => { loads.push(done); act(); setTimeout(done, most); });
  const visitor = {
    /** Answers to page requests so far */
    pages,
    /** Another tab of theirs */
    tab: () => newVisitor(send, tabs, base, userAgent, { browserContextId, place }),
    /** They've answered the site's banner on another page: Cloudflare draws numbers for people without any cookie */
    hasCookie: (name = '_abtestcraft_consent', value = '1') => tab('Network.setCookie', { name, value, url: base }),
    /** Run something in every page from now on, before the page's own scripts */
    inEachPage: source => tab('Page.addScriptToEvaluateOnNewDocument', { source }),
    async js(code) {
      const { result, exceptionDetails } = await tab('Runtime.evaluate', {
        expression: `(async () => { ${code} })()`, awaitPromise: true, returnByValue: true,
      });
      if (exceptionDetails) throw new Error(exceptionDetails.exception?.description ?? exceptionDetails.text);
      return result.value;
    },
    /** Wait until some code gives something, across pages */
    async until(code, most = 30000) {
      for (const end = Date.now() + most; Date.now() < end; await sleep(150)) {
        const found = await visitor.js(`return ${code}`).catch(() => null);
        if (found) return found;
      }
      throw new Error(`Never came: ${code}, at ${await visitor.js('return location.href')}`);
    },
    /** A picture of what's on the screen, for a person to look at: into the folder SHOTS says, if any */
    async shot(name) {
      if (!process.env.SHOTS) return;
      await sleep(800);
      const { data } = await tab('Page.captureScreenshot', { format: 'png' });
      writeFileSync(join(process.env.SHOTS, `${name}.png`), Buffer.from(data, 'base64'));
    },
    /** Wait for the page's script to have reported it, or not to, for a second. The answer can take longer, on a busy computer. */
    async reported(work) {
      const [wereSent, before] = [sentReports, reports];
      await work();
      for (let i = 0; reports === before && i < (sentReports > wereSent ? 200 : 20); i++) await sleep(50);
      await sleep(100);
      return reports > before;
    },
    go: path => visitor.reported(() => during(() => tab('Page.navigate', { url: base + path }))),
    reload: () => visitor.reported(() => during(() => tab('Page.reload'))),
    async back() {
      const { entries, currentIndex } = await tab('Page.getNavigationHistory');
      // Restored from the back/forward cache, a page doesn't load again
      return visitor.reported(() => during(() => tab('Page.navigateToHistoryEntry', { entryId: entries[currentIndex - 1].id }), 1000));
    },
    /** Follow a link, as a person would */
    follow: path => visitor.reported(() => during(() => visitor.js(
      `const a = document.createElement('a'); a.href = ${JSON.stringify(path)}; document.body.append(a); setTimeout(() => a.click());`))),
    cookies: async () => (await tab('Network.getCookies', { urls: [base + new URL(await visitor.js('return location.href')).pathname] })).cookies,
    close: () => send('Target.disposeBrowserContext', { browserContextId }),
  };
  return visitor;
}
