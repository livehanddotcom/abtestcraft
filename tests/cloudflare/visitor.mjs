// A visitor's browser, as far as copies go: its cookies (by path, in the order browsers send them), what it sends when
// a page is opened, and what the page's own scripts do. Many at once, where Chrome would take minutes.
import http from 'node:http';
import https from 'node:https';
import vm from 'node:vm';
import zlib from 'node:zlib';

/** Where every name leads, if the site's own is only one for a test: AT=https://127.0.0.1:8080, with any certificate */
export const AT = process.env.AT ? new URL(process.env.AT) : null;

/** Cloudflare compresses a page for whoever says that they can read it, as Chrome does */
const READ = { br: zlib.brotliDecompressSync, gzip: zlib.gunzipSync, zstd: zlib.zstdDecompressSync };

/** Like fetch(), but the headers are only what's given: fetch() says that it's a script's (`Sec-Fetch-Mode: cors`) */
export async function get(url, options = {}) {
  const { host, pathname, search } = new URL(url), at = AT ?? new URL(url), request = new Request(url, options);
  const body = Buffer.from(await request.arrayBuffer()), headers = { ...Object.fromEntries(request.headers), host };
  if (body.length) headers['content-length'] = body.length;
  return new Promise((done, failed) => {
    (at.protocol === 'https:' ? https : http).request({
      host: at.hostname, port: at.port, method: request.method, path: pathname + search, headers, rejectUnauthorized: !AT,
    }, response => {
      const parts = [], { statusCode: status, rawHeaders: raw } = response;
      const all = raw.flatMap((name, i) => (i % 2 ? [] : [[name, raw[i + 1]]]));
      response.on('data', part => parts.push(part));
      response.on('end', () => {
        const whole = Buffer.concat(parts), read = whole.length && READ[response.headers['content-encoding']];
        try {
          done(new Response([204, 304].includes(status) ? null : read ? read(whole) : whole, { status, headers: all }));
        } catch (e) {
          failed(e);
        }
      });
    }).on('error', failed).end(body);
  });
}

export const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

let people = 0;
/** Each somewhere else: a ready page is for everyone once it was seen in three networks */
export const newPlace = () => { people++; return `${20 + (people % 180)}.${Math.floor(people / 180) % 250}.3.9`; };

export class Visitor {
  jar = new Map();
  created = 0;
  constructor(base, { consent = true, userAgent = UA, ip = newPlace(), headers = {} } = {}) {
    this.base = base.replace(/\/$/, '');
    this.headers = { 'user-agent': userAgent, ...headers, 'x-forwarded-for': ip };
    if (consent !== null) this.set('_abtestcraft_consent', consent ? '1' : '0');
  }
  set(name, value, { path = '/', httpOnly = false } = {}) {
    const key = `${name};${path}`;
    this.jar.set(key, { name, value, path, httpOnly, created: this.jar.get(key)?.created ?? this.created++ });
  }
  /** The cookies for an address: longest path first, then oldest first */
  cookies(path) {
    return [...this.jar.values()]
      .filter(c => path === c.path || (path.startsWith(c.path) && (c.path.endsWith('/') || path[c.path.length] === '/')))
      .sort((a, b) => b.path.length - a.path.length || a.created - b.created);
  }
  /** What document.cookie would have */
  get(name, path = '/') {
    return this.cookies(path).find(c => c.name === name)?.value;
  }
  /** Which copy they get of a page, if any */
  pointer(path) {
    return this.jar.get(`_abtestcraft_copy;${path}`)?.value;
  }
  /** A cookie as a response sets it, or a script in document.cookie: that can't replace one it can't see */
  keep(line, { isScript = false } = {}) {
    const [pair, ...attributes] = line.split(/;\s*/);
    const [name, value] = [pair.slice(0, pair.indexOf('=')), pair.slice(pair.indexOf('=') + 1)];
    const of = Object.fromEntries(attributes.map(a => a.split(/=(.*)/s)).map(([k, v]) => [k.toLowerCase(), v ?? true]));
    const path = of.path?.startsWith?.('/') ? of.path : '/';
    if (isScript && this.jar.get(`${name};${path}`)?.httpOnly) return;
    const isGone = (of['max-age'] !== undefined && +of['max-age'] <= 0) || (of['max-age'] === undefined && of.expires && Date.parse(of.expires) <= Date.now());
    if (isGone) this.jar.delete(`${name};${path}`);
    else this.set(name, value, { path, httpOnly: of.httponly === true });
  }
  async ask(path, { method = 'GET', headers = {}, body } = {}) {
    const cookie = this.cookies(path.split('?')[0]).map(c => `${c.name}=${c.value}`).join('; ');
    const started = performance.now();
    const response = await get(this.base + path, {
      method, body, headers: { ...this.headers, ...(cookie ? { cookie } : {}), ...headers },
    });
    const text = await response.text();
    const setCookies = response.headers.getSetCookie();
    setCookies.forEach(line => this.keep(line));
    return { response, text, ms: performance.now() - started, setCookies };
  }
  /** Open a page, and let its scripts report it unless told not to */
  async open(path, { dest = 'document', headers = {}, isReported = true } = {}) {
    const sent = { accept: this.headers.accept ?? 'text/html,application/xhtml+xml', ...(dest ? { 'sec-fetch-dest': dest, 'sec-fetch-mode': 'navigate' } : {}), ...headers };
    const { response, text, ms, setCookies } = await this.ask(path, { headers: sent });
    const page = {
      path, status: response.status, headers: response.headers, html: text, ms, setCookies,
      // (The one for people who are new to the site)
      joins: /<script data-cfasync="false">((?:(?!<\/script>)[^])*A\._joining=(?:(?!<\/script>)[^])*)<\/script>/.exec(text)?.[1],
      cache: response.headers.get('cf-cache-status'),
      /** What the plugin says it is: `ready`, `copy`, or undefined for one made for this visitor */
      kind: response.headers.get('x-abtestcraft-page') ?? undefined,
      title: /<h1[^>]*>([^<]*)<\/h1>/.exec(text)?.[1],
      version: /id="page-version">(none|control|variant)/.exec(text)?.[1],
    };
    const script = /<script([^>]*)>\(function\(\)\{\nvar A=window\.ABTestCraft/.exec(text)?.[1];
    page.mark = / data-abtc-mark="([^"]*)"/.exec(script ?? '')?.[1];
    page.isCopy = page.kind === 'copy' && KEPT.includes(page.cache);
    page.endpoint = JSON.parse(/fetch\(("[^"]*"),\{method:'POST'/.exec(text)?.[1] ?? 'null');
    if (isReported && page.joins) page.answer = await this.join(page);
    if (isReported && script !== undefined) page.answer ??= await this.report(page);
    return page;
  }
  /** Run the script that puts someone new in the test (JoinScript), as it's written. Null if it sent nothing. */
  async join(page) {
    const visitor = this;
    let answer = null;
    const document = {
      get cookie() { return visitor.cookies(page.path.split('?')[0]).filter(c => !c.httpOnly).map(c => `${c.name}=${c.value}`).join('; '); },
      set cookie(line) { visitor.keep(line, { isScript: true }); },
    };
    const own = new URL(this.base + page.path);
    const fetch = (address, options) => {
      const to = new URL(address, own);
      if (to.origin !== own.origin) throw new Error(`It reports to ${to.origin}`);
      answer = this.ask(to.pathname + to.search, { ...options, headers: { 'sec-fetch-dest': 'empty', accept: '*/*' } })
        .then(({ response, text }) => ({ status: response.status, json: async () => JSON.parse(text) }));
      return answer;
    };
    const window = { fetch, crypto };
    vm.runInNewContext(page.joins, { window, document, fetch, crypto, FormData, location: own });
    const sent = await answer;
    return sent && { status: sent.status, ...await sent.json() };
  }
  /** What the script sends, when it does (PageVisitService::getBeaconScript()) */
  async report(page, { isView = true } = {}) {
    if (!page.endpoint || this.get('_abtestcraft_on', page.path) !== '1') return null;
    const body = new FormData();
    body.append('url', this.base + page.path);
    if (page.mark) body.append('mark', page.mark);
    if (page.mark && isView) body.append('view', '1');
    const { response, text } = await this.ask(page.endpoint, { method: 'POST', body, headers: { 'sec-fetch-dest': 'empty', accept: '*/*' } });
    return { status: response.status, ...JSON.parse(text) };
  }
}

/** cf-cache-status of an answer Cloudflare has kept, or keeps from now on */
export const KEPT = ['HIT', 'UPDATING', 'EXPIRED', 'MISS', 'STALE', 'REVALIDATED'];

/** Do something for each of many, a few at a time */
export async function each(items, work, atOnce = 6) {
  const results = [], left = [...items.entries()];
  await Promise.all(Array.from({ length: atOnce }, async () => {
    for (let next; (next = left.shift());) results[next[0]] = await work(next[1], next[0]);
  }));
  return results;
}
