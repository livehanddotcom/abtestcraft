// Which requests get a copy, by the text of the site's own two rules.
//
//   ./craft abtestcraft/cloudflare/rules --json > rules.json
//   RULES=rules.json node --test tests/cloudflare/rules.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { rules, compile } from './rules.mjs';

const own = JSON.parse(readFileSync(process.env.RULES ?? 'rules.json', 'utf8'));
const { apply } = rules(own);
const T = 'c0123456789abcdef012', OTHER = 'cfedcba9876543210fed';
const ON = '_abtestcraft_vid=0b1c; _abtestcraft_1_home=variant.ab12; _abtestcraft_on=1';

/** What a browser sends for a page: the cookies whose path covers it, longest path first */
function cookies(path, copies, rest = ON) {
  const covers = own => path === own || (path.startsWith(own) && (own.endsWith('/') || path[own.length] === '/'));
  const shape = own => (own.split('/').length - 1) + (own.endsWith('/') ? '-' : '');
  return [...Object.entries(copies).filter(([own]) => covers(own)).sort((a, b) => b[0].length - a[0].length)
    .map(([own, name]) => `_abtestcraft_copy=${shape(own)}~${name}~`), rest].filter(Boolean).join('; ');
}
const open = (path, cookie, { method = 'GET', query = '', dest = 'document' } = {}) => apply({
  method, path, query,
  headers: { ...(cookie ? { cookie: [cookie] } : {}), ...(dest ? { 'sec-fetch-dest': [dest] } : {}) },
});
const asked = (...args) => { const { request, settings } = open(...args); return settings ? request.query : null; };
const copy = `__abtc=${T}`;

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
  for (const cookie of [undefined, ON, `${ON}; _abtestcraft_copy=`, `${ON}; _abtestcraft_copy=1~`, `${ON}; x_abtestcraft_copy=9~${T}~`]) {
    const { request, settings } = open('/pricing', cookie);
    assert.deepEqual([request.query, settings], ['', null], cookie);
  }
});
test('a link to a copy gets nobody one', () => {
  assert.equal(open('/pricing', ON, { query: copy }).settings, null);
});
test('only the name goes in the address, never another cookie', () => {
  for (const cookie of [`_abtestcraft_copy=1~~~; ${ON}`, `_abtestcraft_copy=1~~; ${ON}; secret=1`, `_abtestcraft_copy=1~${T}~ x; ${ON}`]) {
    assert.ok(!/secret|vid/.test(open('/pricing', cookie).request.query), open('/pricing', cookie).request.query);
  }
});
test('the parts of the language they use', () => {
  const r = { method: 'GET', path: '/Apps/Calendar', query: '', headers: {} };
  assert.equal(compile('http.request.uri.path wildcard "/apps/*"')(r), true);
  assert.equal(compile('not http.cookie contains "x" and http.request.method eq "GET"')(r), true);
  assert.equal(compile('http.request.method eq "POST" or http.request.method eq "GET" and http.cookie eq "x"')(r), false);
  assert.equal(compile('not http.request.headers["cookie"][0] wildcard "*"')(r), true);
  assert.throws(() => compile('http.request.uri.path matches "x"'));
});
