// Which requests get a copy, by the text of the site's own rules.
//
//   ./craft abtestcraft/cloudflare/rules --json > rules.json    (on a site with a running test: the third rule lists it)
//   RULES=rules.json node --test tests/cloudflare/rules.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { rules, compile } from './rules.mjs';
import { UA } from './visitor.mjs';

const own = JSON.parse(readFileSync(process.env.RULES ?? 'rules.json', 'utf8'));
const { apply } = rules(own);
/** The third rule: for which host and pages, and until when */
const { expression } = own.http_request_transform.find(rule => rule.description.startsWith('ABTestCraft 3:')) ?? {};
const HOST = /http\.host eq "([^"]+)"/.exec(expression)?.[1];
const PAGES = [.../uri\.path in \{([^}]*)\}/.exec(expression)?.[1].matchAll(/"([^"]+)"/g) ?? []].map(m => m[1]);
const ENDS = +/timestamp\.sec lt (\d+)/.exec(expression)?.[1];
const T = 'c0123456789abcdef012', OTHER = 'cfedcba9876543210fed';
const ON = '_abtestcraft_vid=0b1c; _abtestcraft_1_home=variant.ab12; _abtestcraft_on=1';

/** What a browser sends for a page: the cookies whose path covers it, longest path first */
function cookies(path, copies, rest = ON) {
  const covers = own => path === own || (path.startsWith(own) && (own.endsWith('/') || path[own.length] === '/'));
  const shape = own => (own.split('/').length - 1) + (own.endsWith('/') ? '-' : '');
  return [...Object.entries(copies).filter(([own]) => covers(own)).sort((a, b) => b[0].length - a[0].length)
    .map(([own, name]) => `_abtestcraft_copy=${shape(own)}~${name}~`), rest].filter(Boolean).join('; ');
}
const open = (path, cookie, { method = 'GET', query = '', dest = 'document', agent = UA, host = HOST, time = ENDS - 1, seed = 2 } = {}) => apply({
  method, path, query, host, time, seed,
  headers: { 'user-agent': [agent], ...(cookie === undefined ? {} : { cookie: [cookie] }), ...(dest ? { 'sec-fetch-dest': [dest] } : {}) },
});
const asked = (...args) => { const { request, settings } = open(...args); return settings ? request.query : null; };
const copy = `__abtc=${T}`;
/** What someone new gets drawn, and what the site hears about their own address */
const drawn = (options, path = PAGES[0], cookie = undefined) => {
  const { request, settings } = open(path, cookie, options);
  const theirs = request.headers['x-abtestcraft-query']?.[0];
  assert.equal(settings !== null, theirs !== undefined, 'the second rule and the fourth go together');
  return settings && [request.query, theirs];
};

test('the page a cookie is for, however deep, with or without a slash at the end', () => {
  for (const path of ['/', '/pricing', '/pricing/', '/a/b', '/a/b/', '/a/b/c/d/e/f', '/a/b/c/d/e/', '/caf%C3%A9', '/index.php/pricing', '/p.html']) {
    assert.equal(asked(path, cookies(path, { [path]: T })), copy, path);
  }
});
test('not the pages below it, which get its cookie too', () => {
  for (const [page, below] of [['/', '/pricing'], ['/', '/a/'], ['/pricing', '/pricing/team'], ['/pricing', '/pricing/'], ['/pricing/', '/pricing/team'], ['/pricing/', '/pricing/team/'], ['/a/b', '/a/b/c/d']]) {
    assert.match(cookies(below, { [page]: T }), /_abtestcraft_copy/, 'the browser sends it');
    assert.equal(asked(below, cookies(below, { [page]: T })), null, `${page} -> ${below}`);
  }
});
test('its own copy, whichever other pages have one', () => {
  const copies = { '/': OTHER, '/a': OTHER, '/a/': OTHER, '/a/b': T, '/a/b/': OTHER };
  assert.equal(asked('/a/b', cookies('/a/b', copies)), copy);
  assert.equal(asked('/a/b/c', cookies('/a/b/c', copies)), null);
  assert.equal(asked('/', cookies('/', { '/': T, '/a': OTHER })), copy);
});
test('the cookie anywhere among the others', () => {
  for (const cookie of [`_abtestcraft_copy=1~${T}~; ${ON}`, `${ON}; _abtestcraft_copy=1~${T}~`, `a=~; ${ON}; _abtestcraft_copy=1~${T}~; b=x~y~z; c=`]) {
    assert.equal(asked('/pricing', cookie), copy, cookie);
  }
});
test('nobody with a session, a login that is remembered, or no consent', () => {
  const mine = cookies('/pricing', { '/pricing': T });
  assert.equal(asked('/pricing', mine), copy);
  for (const more of ['CraftSessionId=ab12', '0a1b2c_identity=x', '_abtestcraft_consent=0']) assert.equal(asked('/pricing', `${mine}; ${more}`), null, more);
  assert.equal(asked('/pricing', `${mine}; _abtestcraft_consent=1`), copy);
  // The server takes _abtestcraft_on back when consent is withdrawn: every page's copy stops at once
  assert.equal(asked('/pricing', cookies('/pricing', { '/pricing': T }, '')), null);
});
test('only a page opened by a person, without a query string', () => {
  const mine = cookies('/pricing', { '/pricing': T });
  assert.equal(asked('/pricing', mine, { query: 'utm_source=x' }), null);
  assert.equal(asked('/pricing', mine, { method: 'POST' }), null);
  assert.equal(asked('/pricing', mine, { method: 'HEAD' }), null);
  for (const dest of ['empty', 'iframe', 'image', null]) assert.equal(asked('/pricing', mine, { dest }), null, String(dest));
});
test('everyone else as they were', () => {
  for (const cookie of [ON, `${ON}; _abtestcraft_copy=`, `${ON}; _abtestcraft_copy=1~`, `${ON}; x_abtestcraft_copy=9~${T}~`]) {
    const { request, settings } = open('/pricing', cookie);
    assert.deepEqual([request.query, settings], ['', null], cookie);
  }
});
test('a link to a copy gets nobody one', () => {
  for (const cookie of [undefined, ON, cookies('/pricing', { '/pricing': T }), cookies('/pricing', { '/pricing': OTHER })]) {
    for (const query of [copy, '__abtc=r2', '__abtc=ra2']) assert.equal(open('/pricing', cookie, { query }).settings, null, `${query}, ${cookie}`);
  }
});
test('only the name goes in the address, never another cookie', () => {
  for (const cookie of [`_abtestcraft_copy=1~~~; ${ON}`, `_abtestcraft_copy=1~~; ${ON}; secret=1`, `_abtestcraft_copy=1~${T}~ x; ${ON}`]) {
    assert.ok(!/secret|vid/.test(open('/pricing', cookie).request.query), open('/pricing', cookie).request.query);
  }
});
test('someone new gets a number for a tested page', () => {
  assert.ok(PAGES.length > 0 && ENDS > Date.now() / 1000, 'needs a running test on the site');
  for (const path of PAGES) {
    for (const seed of [0, 1, 2, 3, 4]) assert.deepEqual(drawn({ seed }, path), [`__abtc=r${seed % 4}`, '?']);
  }
  // (An empty header is no cookie)
  assert.deepEqual(drawn({}, PAGES[0], ''), ['__abtc=r2', '?']);
});
test('... whatever an ad added to its address, which the site still hears as it was', () => {
  for (const query of ['utm_source=mail', 'gclid=Cj0KC_a-b.c&gad_source=1', 'utm_campaign=red%20shoes&utm_term=', 'fbclid=a=b', 'gclid&utm_id=1', 'utm_source=a&utm_source=b']) {
    assert.deepEqual(drawn({ query }), ['__abtc=ra2', `?${query}`]);
  }
});
test('... but not if there\'s anything else in it', () => {
  for (const query of ['page=2', 'utm_source=mail&page=2', 'q=gclid=1', 'UTM_SOURCE=mail', 'utm%5Fsource=mail', 'gclid', '=', '&', '__abtc=r2', '__abtc=ra2&utm_source=mail', '&__abtc=r2', 'utm_source=mail&__abtc=r2']) {
    const { request, settings } = open(PAGES[0], undefined, { query });
    assert.deepEqual([request.query, settings], [query, null], query);
    // Then the site gets no number, or one with the visitor's own query beside it that has it, too
    assert.ok([undefined, `?${query}`].includes(request.headers['x-abtestcraft-query']?.[0]), query);
  }
});
test('nobody with a cookie', () => {
  for (const cookie of ['theme=dark', ON, '_abtestcraft_consent=1', 'CraftSessionId=ab12', 'a=']) assert.equal(drawn({}, PAGES[0], cookie), null, cookie);
});
test('on no other page, on no other host, and not after it has ended', () => {
  for (const path of ['/nowhere', `${PAGES[0]}/`, `${PAGES[0]}/below`, PAGES[0].toUpperCase()].filter(path => !PAGES.includes(path))) assert.equal(drawn({}, path), null, path);
  assert.equal(drawn({ host: `www.${HOST}` }), null);
  assert.equal(drawn({ time: ENDS }), null);
  assert.ok(ENDS < Date.now() / 1000 + 182 * 86400);
});
test('nobody who isn\'t opening the page, and no crawler', () => {
  for (const dest of ['empty', 'iframe', 'image', null]) assert.equal(drawn({ dest }), null, String(dest));
  for (const method of ['POST', 'HEAD']) assert.equal(drawn({ method }), null, method);
  for (const agent of ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Mozilla/5.0 (Linux; Android 6.0.1) Chrome/126.0 Mobile Safari/537.36 (compatible; bingbot/2.0)', 'Baiduspider', 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', 'ABTestCraft check (bot)']) {
    assert.equal(drawn({ agent }), null, agent);
  }
  // The plugin's own check, when it asks as someone new would
  assert.deepEqual(drawn({ agent: 'ABTestCraft check' }), ['__abtc=r2', '?']);
});
test('the parts of the language they use', () => {
  const r = { method: 'GET', path: '/Apps/Calendar', query: '', headers: {} };
  assert.equal(compile('http.request.uri.path wildcard "/apps/*"')(r), true);
  assert.equal(compile('not http.cookie contains "x" and http.request.method eq "GET"')(r), true);
  assert.equal(compile('http.request.method eq "POST" or http.request.method eq "GET" and http.cookie eq "x"')(r), false);
  assert.equal(compile('not http.request.headers["cookie"][0] wildcard "*"')(r), true);
  assert.equal(compile('http.request.uri.path in {"/Apps" "/Apps/Calendar"}')(r), true);
  assert.equal(compile('all(http.request.uri.args.names[*] in {"a" "b"})')({ ...r, query: 'a=1&b' }), true);
  assert.equal(compile('all(http.request.uri.args.names[*] in {"a" "b"})')({ ...r, query: 'a=1&c=b' }), false);
  assert.equal(compile('to_string(hash_in_range(0, 4, cf.random_seed))', true)({ ...r, seed: 7 }), '3');
  assert.throws(() => compile('http.request.uri.path matches "x"'));
});
