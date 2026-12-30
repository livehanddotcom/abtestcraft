// A visitor's browser, as far as copies go: its cookies (by path, in the order browsers send them), what it sends when
// a page is opened, and what the page's own page-visit script does. Many at once, where Chrome would take minutes.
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
  keep(response) {
    const lines = response.headers.getSetCookie();
    for (const line of lines) {
      const [pair, ...attributes] = line.split(/;\s*/);
      const [name, value] = [pair.slice(0, pair.indexOf('=')), pair.slice(pair.indexOf('=') + 1)];
      const of = Object.fromEntries(attributes.map(a => a.split(/=(.*)/s)).map(([k, v]) => [k.toLowerCase(), v ?? true]));
      const path = of.path?.startsWith?.('/') ? of.path : '/';
      const isGone = (of['max-age'] !== undefined && +of['max-age'] <= 0) || (of['max-age'] === undefined && of.expires && Date.parse(of.expires) <= Date.now());
      if (isGone) this.jar.delete(`${name};${path}`);
      else this.set(name, value, { path, httpOnly: of.httponly === true });
    }
    return lines;
  }
  async ask(path, { method = 'GET', headers = {}, body } = {}) {
    const cookie = this.cookies(path.split('?')[0]).map(c => `${c.name}=${c.value}`).join('; ');
    const started = performance.now();
    const response = await fetch(this.base + path, {
      method, body, redirect: 'manual',
      headers: { ...this.headers, ...(cookie ? { cookie } : {}), ...headers },
    });
    const text = await response.text();
    return { response, text, ms: performance.now() - started, setCookies: this.keep(response) };
  }
  /** Open a page, and let its script report it unless told not to */
  async open(path, { dest = 'document', headers = {}, isReported = true } = {}) {
    const sent = { accept: this.headers.accept ?? 'text/html,application/xhtml+xml', ...(dest ? { 'sec-fetch-dest': dest, 'sec-fetch-mode': 'navigate' } : {}), ...headers };
    const { response, text, ms, setCookies } = await this.ask(path, { headers: sent });
    const page = {
      path, status: response.status, headers: response.headers, html: text, ms, setCookies,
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
    if (isReported && script !== undefined) page.answer = await this.report(page);
    return page;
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
