// A stand-in for Cloudflare, for tests: the site's own rules (rules.mjs) and a cache that does what Cloudflare's did
// when measured on a real Free zone (December 2026). Not a model of everything: only of what the copies rely on.
//
//   [CERT=<file>] [RETURN_PAGE=<folder>] node proxy.mjs <listen port> <site's port>[,<host>=<its port>…] <rules.json>
//
// POST /__proxy {"ignoreQuery": true, ...} changes the zone's settings, as an owner might, and keeps the copies.
// {"rules": {...}} gives it other rules, {"clear": true} starts over, {"later": 61} moves its clock. GET /__proxy says
// what it did. {"account": {"domains": {"example.com": {}}}} has it go by the rules in that account (account.mjs) from
// then on. With CERT, a file with a key and its certificate, it speaks HTTPS, as signing in at Cloudflare needs.
import http from 'node:http';
import https from 'node:https';
import { readFileSync } from 'node:fs';
import { randomBytes, randomInt, randomUUID } from 'node:crypto';
import zlib from 'node:zlib';
import { Account } from './account.mjs';
import { rules } from './rules.mjs';

const [listen, sites, file] = process.argv.slice(2);
const [port, ...others] = sites.split(','), ports = Object.fromEntries(others.map(one => one.split('=')));
/** The site's rules, by the number in their descriptions */
const RULES = { 1: 'rewrite', 2: 'cache', 3: 'number', 4: 'query' };
const DEFAULTS = {
  rewrite: true, cache: true, number: true, query: true,
  // The number it draws for everyone who's new, if it isn't to be a random one
  draws: null,
  // Another rule's "Cache Key: Ignore query string", wherever it is; its "Edge TTL: ignore the header, use this", after
  // the site's own rule or before it (then only for what that one isn't about)
  ignoreQuery: false, forceTtl: 0, forceTtlBefore: 0,
  // The zone's Browser Cache TTL, unless a rule says to respect the site's header
  browserTtl: 14400, respectBrowser: true,
  // The site's server can't be reached (true), or answers with this error
  isDown: false, challenge: false, isCloudflare: true,
  // The site's web server serves the pages Blitz has stored by itself (router.php)
  servesStored: false,
  // How long it takes until the site hears of a page view, in milliseconds
  reportsTake: 0,
  // Headers it adds to each request, by a rule of the owner's: a secret that the server lets nobody in without
  adds: {},
  // With 2, "Tiered Cache" is on: the place that visitors come to asks another one, and only that asks the site. (Here
  // a copy's time starts anew in each. Nothing says that Cloudflare does so, but it's the longest an old one can last.)
  tiers: +(process.env.TIERS ?? 1),
};
/** What it compresses a page with: the first of these that the visitor can read */
const ZIP = {
  zstd: zlib.zstdCompressSync,
  br: page => zlib.brotliCompressSync(page, { params: { [zlib.constants.BROTLI_PARAM_QUALITY]: 4 } }),
  gzip: zlib.gzipSync,
};
const account = new Account(), scheme = process.env.CERT ? 'https' : 'http', tunnel = randomUUID();
let zone, log, shift = 0, own = JSON.parse(readFileSync(file, 'utf8'));
/** The copies in the place that visitors come to, and in the one that it asks */
const kept = [new Map(), new Map()];
/** What it does, by the rules it goes by: its own, or one domain's */
let does;
function change({ clear, later = 0, rules: others, account: its, ...settings }) {
  if (clear) {
    [zone, log] = [{ ...DEFAULTS }, []];
    for (const copies of kept) copies.clear();
  }
  zone = { ...zone, ...settings };
  shift += later;
  Object.assign(account, its);
  own = others ?? own;
  // (The owner's have other names)
  const isOn = rule => rule.enabled !== false && (zone[RULES[/^ABTestCraft (\d):/.exec(rule.description)?.[1]]] ?? true);
  does = new Map([own, ...Object.values(account.domains)].map(set => [set, rules(Object.fromEntries(Object.entries(set)
    .map(([phase, list]) => [phase, list.map(rule => ({ ...rule, enabled: isOn(rule) }))])))]));
}
const doesFor = host => does.get(Object.keys(account.domains).length ? account.rulesFor(host) : own) ?? rules({});
change({ clear: true });

const now = () => Date.now() / 1000 + shift;
const directives = value => Object.fromEntries((value ?? '').toLowerCase().split(',').map(d => d.trim().split('=')).filter(d => d[0]).map(([k, v]) => [k, v ?? true]));

/** The site's answer to the visitor's own request (cookies and all) */
async function ask(req, url, body) {
  if (zone.reportsTake && /track(\/|%2F)page/.test(url)) await new Promise(done => setTimeout(done, zone.reportsTake));
  if (zone.isDown) return { status: zone.isDown === true ? 521 : zone.isDown, headers: {}, body: Buffer.from('Down') };
  return new Promise((done, failed) => {
    // Its visitors say themselves where they are: Craft goes by this header
    const headers = { ...req.headers, 'cf-connecting-ip': (req.headers['x-forwarded-for'] ?? '127.0.0.1').split(',')[0],
      'cf-ray': randomBytes(8).toString('hex') + '-SEA', 'cf-visitor': `{"scheme":"${scheme}"}`, 'cf-ipcountry': 'US',
      'cdn-loop': 'cloudflare; loops=1', 'x-forwarded-proto': scheme, 'accept-encoding': 'gzip, br',
      // (Through a Cloudflare Tunnel: which one)
      'cf-warp-tag-id': tunnel, ...zone.adds,
      ...(zone.servesStored ? { 'x-serve-stored': '1' } : {}) };
    const its = ports[headers.host.replace(/:\d+$/, '')] ?? port;
    const up = http.request({ host: '127.0.0.1', port: its, method: req.method, path: url, headers, agent: false }, res => {
      const parts = [];
      res.on('data', d => parts.push(d));
      res.on('end', () => done({ status: res.statusCode, headers: res.headers, body: Buffer.concat(parts) }));
    });
    up.on('error', failed);
    up.end(body);
  });
}

/** How long the owner's own rule has an answer kept, whatever the site says */
const forced = settings => zone.forceTtl || (settings === null ? zone.forceTtlBefore : 0)
  || (settings?.edge_ttl?.mode === 'override_origin' ? settings.edge_ttl.default : 0);
/** How long to keep an answer: null for not at all */
function lifetime(answer, settings) {
  if (answer.status !== 200 || answer.headers['set-cookie']) return null;
  if (forced(settings)) return { fresh: forced(settings), stale: 0, onError: Infinity };
  const own = answer.headers['cloudflare-cdn-cache-control'] ?? answer.headers['cdn-cache-control'];
  const d = directives(own ?? answer.headers['cache-control']);
  if (d['no-store'] || d.private || d['no-cache']) return null;
  const fresh = +(d['s-maxage'] ?? d['max-age'] ?? 0);
  // Unless it's told how long, it goes on with an old copy for as long as the site answers with errors
  const onError = +(d['stale-if-error'] ?? Infinity);
  return fresh > 0 ? { fresh, stale: d['s-maxage'] === undefined ? +(d['stale-while-revalidate'] ?? 0) : 0, onError } : null;
}

const waiting = [new Map(), new Map()];
/** Ask the next place, or the site, once for everyone who's waiting for the same copy */
async function fill(tier, key, req, url, settings) {
  const isOwn = !waiting[tier].has(key);
  if (isOwn) {
    const next = tier + 1 < zone.tiers ? find(tier + 1, key, req, url, settings).then(({ answer }) => answer) : ask(req, url);
    waiting[tier].set(key, next.then(answer => {
      const life = lifetime(answer, settings);
      // Cloudflare says when it got the copy, so a browser that still has it can ask whether there's a newer one
      if (life) answer.headers['last-modified'] ??= new Date(now() * 1000).toUTCString();
      const until = now() + life?.fresh;
      if (life) kept[tier].set(key, { answer, until, stale: until + life.stale, onError: until + life.onError });
      // An error leaves the old copy; an answer that says it can't be kept drops it
      else if (answer.status < 500) kept[tier].delete(key);
      return { answer, isKept: !!life };
    }).finally(() => waiting[tier].delete(key)));
  }
  return { ...(await waiting[tier].get(key)), isOwn };
}

/** A copy, or what the next place or the site says */
async function find(tier, key, req, url, settings) {
  const copy = kept[tier].get(key);
  if (copy?.until > now()) return { status: 'HIT', answer: copy.answer };
  if (copy?.stale > now()) {
    fill(tier, key, req, url, settings).catch(() => {});
    return { status: 'UPDATING', answer: copy.answer };
  }
  const got = await fill(tier, key, req, url, settings);
  // A private answer was the first visitor's: the others get their own
  const answer = got.isOwn || got.isKept ? got.answer : await ask(req, url);
  if (answer.status >= 500 && copy?.onError > now()) return { status: 'STALE', answer: copy.answer };
  return { status: got.isKept ? (copy ? 'EXPIRED' : 'MISS') : 'BYPASS', answer };
}

async function handle(req, body) {
  const [path, query = ''] = req.url.split(/\?(.*)/s);
  const headers = Object.fromEntries(Object.entries(req.headers).map(([k, v]) => [k, [].concat(v)]));
  const { request, settings } = doesFor(req.headers.host).apply({
    method: req.method, host: req.headers.host, path, query, headers,
    time: Math.floor(now()), seed: zone.draws ?? randomInt(2 ** 32),
  });
  const url = path + (request.query ? `?${request.query}` : '');
  const sent = { method: req.method, headers: Object.fromEntries(Object.entries(request.headers).map(([k, v]) => [k, v[1] ? v : v[0]])) };
  const isEligible = req.method === 'GET' && (settings?.cache || forced(settings) > 0 || zone.ignoreQuery);
  const { status, answer } = isEligible
    ? await find(0, req.headers.host + (zone.ignoreQuery ? path : url), sent, url, settings)
    : { status: 'DYNAMIC', answer: await ask(sent, url, body) };

  const out = { ...answer.headers };
  // It reads these and doesn't pass them on
  delete out['cloudflare-cdn-cache-control'];
  delete out['transfer-encoding'];
  delete out.connection;
  const isRespected = settings?.browser_ttl?.mode === 'respect_origin' && zone.respectBrowser;
  if (isEligible && status !== 'BYPASS' && !isRespected) out['cache-control'] = `private, max-age=${zone.browserTtl}`;
  if (zone.isCloudflare) Object.assign(out, { 'cf-ray': randomBytes(8).toString('hex') + '-SEA', 'cf-cache-status': status });
  const isSame = isEligible && Date.parse(req.headers['if-modified-since']) >= Date.parse(out['last-modified']);
  const code = isSame ? 304 : answer.status;
  if (isSame) delete out['content-length'];
  const isPage = !isSame && answer.body.length > 0 && /^text\/html/.test(out['content-type']) && !out['content-encoding'];
  const can = directives(req.headers['accept-encoding']), zip = isPage && Object.keys(ZIP).find(name => can[name]);
  const sentBody = zip ? ZIP[zip](answer.body) : answer.body;
  if (zip) Object.assign(out, { 'content-encoding': zip, 'content-length': sentBody.length });
  log.push({ time: now(), method: req.method, path: req.url, asked: request.query !== query ? request.query : null, status, code,
    headers: sent.headers });
  return { status: code, headers: out, body: isSame ? undefined : sentBody };
}

const answerAll = (req, res) => {
  const parts = [];
  req.on('data', d => parts.push(d));
  req.on('end', async () => {
    const body = Buffer.concat(parts);
    try {
      if (req.url === '/__proxy') {
        if (req.method === 'POST') change(JSON.parse(body.toString() || '{}'));
        const left = [...kept[0]].map(([key, { until, stale }]) => ({ key, fresh: until - now(), stale: stale - now() }));
        res.end(JSON.stringify({ zone, log, kept: left, account }));
        return;
      }
      const elsewhere = account.answer(req, body);
      if (elsewhere) {
        change({});
        res.writeHead(elsewhere.status, elsewhere.headers);
        res.end(elsewhere.body);
        return;
      }
      const isStopped = zone.challenge && /check \(bot\)/.test(req.headers['user-agent'] ?? '');
      const answer = isStopped
        ? { status: 403, headers: { 'cf-ray': 'x', 'cf-mitigated': 'challenge' }, body: Buffer.from('Just a moment...') }
        : await handle(req, body);
      res.writeHead(answer.status, answer.headers);
      res.end(answer.body);
    } catch (e) {
      res.writeHead(502);
      res.end(String(e));
    }
  });
};
const pem = process.env.CERT && readFileSync(process.env.CERT);
(pem ? https.createServer({ key: pem, cert: pem }, answerAll) : http.createServer(answerAll))
  .listen(+listen, () => console.log(`Listening on ${listen}`));
