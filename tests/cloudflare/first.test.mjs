// Someone's very first page from Cloudflare, the whole way: a real site, its rules, Cloudflare's cache, many visitors.
// Run it as site.test.mjs is.
import test from 'node:test';
import assert from 'node:assert/strict';
import { Visitor, each } from './visitor.mjs';
import { BASE, finish, fixture, fresh, isReal, newcomer, setUp, settings, total, warmForNew, zone } from './site.mjs';

const ofStandIn = { skip: isReal && 'needs the stand-in' };
const sleep = ms => new Promise(done => setTimeout(done, ms));
/** The numbers of each version's visitors at 50/50 */
const NUMBERS = { control: [0, 1], variant: [2, 3] };
const AD = '?utm_source=mail&utm_campaign=spring';
/** Its script says when the copy was made, in the cookie it sets (AssignmentService::cookieOf()) */
const timeless = html => html.replace(/(\.[0-9a-f]{12}\.)\d{10}"/, '$1<time>"');
let site;

test.before(async () => {
  await settings();
  site = await setUp();
  await fresh();
});
test.after(finish);

const counts = () => fixture('count', site.tested.id);
/** What was added since then, by version: visitors, views */
async function added(before) {
  const after = await counts();
  return Object.fromEntries(['control', 'variant'].map(version => [version, ['visitors', 'impressions']
    .map(what => (after[version]?.[what] ?? 0) - (before[version]?.[what] ?? 0))]));
}

test('until a page is checked, and the same for everyone, the server makes and counts it', ofStandIn, async () => {
  for (const [version, [number]] of Object.entries(NUMBERS)) {
    await zone({ draws: number });
    const before = await counts();
    const visitor = newcomer();
    const page = await visitor.open(site.tested.path, { isReported: false });
    assert.deepEqual([page.status, page.cache, page.version, page.joins], [200, 'BYPASS', version, undefined]);
    assert.equal(page.title, site.tested.titles[version]);
    assert.equal(visitor.get('_abtestcraft_on'), '1');
    assert.deepEqual((await added(before))[version], [1, 1]);
  }
  assert.deepEqual((await zone()).kept, []);
});

test('each number has its version\'s copy, and their browser puts them in the test', ofStandIn, async () => {
  await warmForNew(site.tested);
  const { path, titles } = site.tested;
  const bodies = {};
  for (const [version, numbers] of Object.entries(NUMBERS)) {
    for (const draws of numbers) {
      await zone({ draws });
      await newcomer().open(path, { isReported: false });
      const before = await counts();
      const visitor = newcomer();
      const page = await visitor.open(path, { isReported: false });
      assert.deepEqual([page.cache, page.kind, page.version, page.title], ['HIT', 'copy', version, titles[version]]);
      assert.deepEqual([page.setCookies, visitor.jar.size], [[], 0]);
      assert.equal(page.headers.get('cache-control'), 'private, no-cache');
      assert.equal(page.headers.get('cloudflare-cdn-cache-control'), null);
      assert.equal(bodies[version] ??= timeless(page.html), timeless(page.html), 'the same for both');
      assert.deepEqual(await added(before), { control: [0, 0], variant: [0, 0] }, 'the server hasn\'t heard of them');

      assert.equal((await visitor.join(page)).success, true);
      assert.deepEqual((await added(before))[version], [1, 1]);
      // From now on they're someone who comes back: their page is the server's once, and then their copy
      const id = visitor.get('_abtestcraft_vid');
      const [next, copy] = [await visitor.open(path), await visitor.open(path)];
      assert.deepEqual([next.cache, next.version, next.joins], ['DYNAMIC', version, undefined]);
      assert.ok(copy.isCopy, copy.cache);
      assert.deepEqual([copy.version, copy.joins, visitor.get('_abtestcraft_vid')], [version, undefined, id]);
      assert.deepEqual((await added(before))[version], [1, 3]);
    }
  }
  assert.notEqual(bodies.control, bodies.variant);
});

test('everyone keeps their version, and every view and visitor is counted once', async () => {
  await warmForNew(site.tested);
  const before = await counts();
  const [PEOPLE, VIEWS] = [40, 4];
  const seen = { copies: 0, control: 0, variant: 0 };
  await each(Array.from({ length: PEOPLE }), async (_, i) => {
    const visitor = newcomer();
    let version;
    for (let view = 0; view < VIEWS; view++) {
      const page = await visitor.open(site.tested.path);
      version ??= page.version;
      assert.deepEqual([page.status, page.version, page.title], [200, version, site.tested.titles[version]]);
      assert.equal(page.answer.success, true);
      seen.copies += view === 0 && page.isCopy ? 1 : 0;
    }
    seen[version]++;
    if (i % 4 === 0) await visitor.open(site.goal);
  });
  const now = await added(before);
  for (const version of ['control', 'variant']) assert.deepEqual(now[version], [seen[version], seen[version] * VIEWS], version);
  assert.equal(total(await counts(), 'page') - total(before, 'page'), PEOPLE / 4, 'goal pages reached');
  assert.equal(seen.copies, PEOPLE, 'first pages that were copies');
  assert.ok(Math.min(seen.control, seen.variant) > PEOPLE / 5, JSON.stringify(seen));
});

test('visitors from an ad get the copy once it\'s known to be the same page, and the site hears where they came from', ofStandIn, async () => {
  await warmForNew(site.tested);
  const { path } = site.tested;
  await zone({ draws: 2 });
  const plain = await newcomer().open(path, { isReported: false });
  // (The first ones of a campaign show whether it has a page of its own)
  for (const draws of [0, 2]) {
    await zone({ draws });
    await newcomer().open(path + AD);
  }
  // ... and have the page checked once more: this time it's opened with all that ads can add
  await fixture('check', site.tested.address);
  const visitor = newcomer();
  const page = await visitor.open(path + AD);
  assert.ok(page.isCopy, page.cache);
  assert.equal(timeless(page.html), timeless(plain.html));
  const { log } = await zone();
  assert.equal(log.at(-2).asked, '__abtc=ra2');
  assert.deepEqual(log.at(-2).headers['x-abtestcraft-query'], AD);
  assert.equal(visitor.get('_abtestcraft_on'), '1');
  // Another ad of the same campaign, with an ID of its own for each click, and a newsletter with one for each person
  for (const ids of ['gclid=Cj0KC_a-b.c', 'hsa_cam=21904837561&vgo_ee=GKJdS8f2kq9VbN%2BXhF3t%3D%3D%3AE7mPq1Zs']) {
    assert.equal((await newcomer().open(`${path}${AD}&${ids}`)).cache, 'HIT', ids);
  }
  // Whatever else is in an address, the page itself can use it
  for (const query of ['?page=2', `${AD}&page=2`, '?__abtc=r2', '?__abtc=ra2&utm_source=mail']) {
    const own = await newcomer().open(path + query, { isReported: false });
    assert.deepEqual([own.status, own.cache, own.joins], [200, 'DYNAMIC', undefined], query);
  }
});

test('crawlers, frames, scripts, and anyone with a cookie get their page from the server', async () => {
  await warmForNew(site.tested);
  const { path } = site.tested;
  const open = async (of, how = {}) => (await new Visitor(BASE, { consent: null, ...of }).open(path, { isReported: false, ...how }));
  for (const page of [
    await open({ userAgent: 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' }),
    await open({ consent: true }),
    await open({ consent: false }),
    await open({}, { dest: 'iframe' }),
    await open({}, { dest: 'empty' }),
    await open({}, { dest: null }),
  ]) assert.deepEqual([page.status, page.cache, page.joins], [200, 'DYNAMIC', undefined]);
});

test('a page that looks at a cookie: copies for those who are new and have none, and for nobody who comes back', async () => {
  const { path, titles } = site.tested;
  await fixture('extras', "{{ craft.app.request.rawCookies.has('banner') ? 'Hello again' }}");
  await fresh();
  try {
    await warmForNew(site.tested, {}, { isCheckedHere: false });
    const seen = new Set();
    for (let i = 0; i < 24 && seen.size < 2; i++) {
      const visitor = newcomer();
      const { isCopy, version, title, answer } = await visitor.open(path);
      assert.deepEqual([isCopy, title, answer.success], [true, titles[version], true]);
      seen.add(version);
      for (const banner of ['', '', 'closed']) {
        if (banner) visitor.set('banner', banner);
        const page = await visitor.open(path);
        assert.deepEqual([page.cache, page.version, page.html.includes('Hello again')], ['DYNAMIC', version, banner !== '']);
        assert.equal(visitor.pointer(path), undefined);
      }
    }
    assert.equal(seen.size, 2);
  } finally {
    await fixture('extras', '');
    await fresh();
  }
});

test('a secret that Cloudflare sends the site with every request sets nobody apart', ofStandIn, async () => {
  const { path } = site.tested;
  await fresh({ adds: { 'x-origin-verify': '8f3b21c9d0e1f2a3b4c5' } });
  try {
    await warmForNew(site.tested, {}, { isCheckedHere: false });
    const visitor = newcomer();
    const first = await visitor.open(path);
    assert.deepEqual([first.isCopy, first.answer.success], [true, true]);
    const [next, copy] = [await visitor.open(path), await visitor.open(path)];
    assert.deepEqual([next.cache, next.version], ['DYNAMIC', first.version]);
    assert.deepEqual([copy.isCopy, copy.version], [true, first.version]);
  } finally {
    await fresh();
  }
});

test('several at once, for a copy that isn\'t there', ofStandIn, async () => {
  await warmForNew(site.tested);
  await zone({ clear: true, draws: 3 });
  const before = await counts();
  const pages = await Promise.all(Array.from({ length: 8 }, () => newcomer().open(site.tested.path)));
  assert.equal((await zone()).kept.length, 1);
  for (const page of pages) assert.deepEqual([page.isCopy, page.version, page.answer.success], [true, 'variant', true]);
  assert.deepEqual((await added(before)).variant, [8, 8]);
});

test('after a change, an old copy for a minute, and nobody is counted who never came', ofStandIn, async () => {
  await warmForNew(site.tested);
  await zone({ clear: true, draws: 2 });
  const { path, titles } = site.tested;
  const [old, before] = [titles.variant, await counts()];
  let people = 0;
  const open = async () => { people++; return newcomer().open(path); };
  assert.equal((await open()).cache, 'MISS');
  await fixture('edit', site.tested.id);
  titles.variant = `${old}!`;
  const last = await open();
  assert.deepEqual([last.cache, last.title], ['HIT', old], 'Cloudflare isn\'t told');
  await zone({ later: 61 });
  const updating = await open();
  assert.deepEqual([updating.cache, updating.title], ['UPDATING', old]);
  await sleep(1000);
  // Cloudflare has asked for the page meanwhile, and couldn't keep what it got. It was made for nobody.
  assert.deepEqual((await zone()).kept, []);
  for (let i = 0; i < 3; i++) {
    const page = await open();
    assert.deepEqual([page.cache, page.title, page.joins !== undefined], ['BYPASS', titles.variant, true]);
  }
  assert.deepEqual(await added(before), { control: [0, 0], variant: [people, people] });
  await warmForNew(site.tested);
  await zone({ draws: 2 });
  const copy = await open();
  assert.deepEqual([copy.isCopy, copy.title], [true, titles.variant]);
});

test('with Tiered Cache on, an old copy can last twice as long, and still nobody is counted who never came', ofStandIn, async () => {
  await warmForNew(site.tested);
  await zone({ clear: true, draws: 2, tiers: 2 });
  const { path, titles } = site.tested;
  const [old, before] = [titles.variant, await counts()];
  const shown = [];
  const open = async () => {
    const page = await newcomer().open(path);
    shown.push(`${page.cache} ${page.title === old ? 'old' : 'new'}`);
    assert.ok([old, titles.variant].includes(page.title), page.title);
  };
  await open();
  await fixture('edit', site.tested.id);
  titles.variant = `${old}!`;
  // Where they come to, the old one is handed out while it asks the other place. That one does the same, once.
  for (const later of [0, 61, 0, 61, 0]) {
    await zone({ later });
    await open();
    await sleep(800);
  }
  assert.deepEqual(shown, ['MISS old', 'HIT old', 'UPDATING old', 'HIT old', 'UPDATING old', 'BYPASS new']);
  assert.deepEqual(await added(before), { control: [0, 0], variant: [shown.length, shown.length] });
  await zone({ clear: true });
});

test('a browser that asks ahead of a click gets a copy, and the next one is made for it too', ofStandIn, async () => {
  await warmForNew(site.tested);
  await zone({ clear: true, draws: 2 });
  const { path } = site.tested;
  const ahead = { headers: { 'sec-purpose': 'prefetch' }, isReported: false };
  assert.equal((await newcomer().open(path, ahead)).cache, 'MISS');
  const before = await counts();
  await zone({ later: 61 });
  const visitor = newcomer();
  const page = await visitor.open(path, ahead);
  assert.deepEqual([page.cache, page.isCopy], ['UPDATING', true]);
  await sleep(1000);
  assert.equal((await newcomer().open(path, { isReported: false })).cache, 'HIT', 'Cloudflare asked with their request');
  assert.deepEqual(await added(before), { control: [0, 0], variant: [0, 0] });
  assert.equal((await visitor.join(page)).success, true, 'they open it');
  assert.deepEqual((await added(before)).variant, [1, 1]);
});

test('two pages at once, in two tabs: one visitor, in the version of the first', ofStandIn, async () => {
  await warmForNew(site.tested);
  const before = await counts();
  const visitor = newcomer();
  await zone({ draws: 0 });
  const one = await visitor.open(site.tested.path, { isReported: false });
  await zone({ draws: 2 });
  const other = await visitor.open(site.tested.path, { isReported: false });
  assert.deepEqual([one.version, other.version], ['control', 'variant']);
  await visitor.join(one);
  assert.equal(await visitor.join(other), null, 'they\'re in the test already');
  await visitor.report(other);
  assert.deepEqual(await added(before), { control: [1, 1], variant: [0, 0] });
  assert.equal((await visitor.open(site.tested.path)).version, 'control');
});

test('the pages of two tests at once, in two tabs: one visitor, in both', ofStandIn, async () => {
  const tested = [site.tested, site.home];
  for (const page of tested) await warmForNew(page);
  const counted = async () => {
    const all = await Promise.all(tested.map(({ id }) => fixture('count', id)));
    return all.map(counts => [total(counts, 'visitors'), total(counts, 'impressions')]);
  };
  const before = await counted();
  const visitor = newcomer();
  const pages = [];
  for (const { path } of tested) pages.push(await visitor.open(path, { isReported: false }));
  assert.deepEqual(pages.map(page => page.isCopy), [true, true]);
  assert.equal((await visitor.join(pages[0])).success, true);
  const id = visitor.get('_abtestcraft_vid');
  assert.equal((await visitor.join(pages[1])).success, true);
  // "Back" shows them the copies again
  for (const page of pages) assert.equal(await visitor.join(page), null);
  assert.equal(visitor.get('_abtestcraft_vid'), id);
  assert.deepEqual(await counted(), before.map(([visitors, views]) => [visitors + 1, views + 1]));
  for (const [i, { path }] of tested.entries()) assert.equal((await visitor.open(path)).version, pages[i].version);
  assert.deepEqual(await counted(), before.map(([visitors, views]) => [visitors + 1, views + 2]));
});

test('a zone that lacks a rule, or keeps too much, is found out', ofStandIn, async () => {
  await warmForNew(site.tested);
  const wrong = { 'not-listed': { number: false }, 'query-lost': { query: false }, 'kept-for-new': { forceTtl: 3600 } };
  for (const [result, change] of Object.entries(wrong)) {
    await fresh(change);
    const checked = await fixture('check', site.tested.address);
    assert.ok(checked.forNew === result || checked.result !== 'passed', `${result}: ${checked.result}, ${checked.forNew}`);
    await zone({ draws: 2 });
    const before = await counts();
    const page = await newcomer().open(site.tested.path);
    assert.deepEqual([page.status, page.isCopy], [200, false], result);
    assert.equal(total(await counts(), 'visitors') - total(before, 'visitors'), 1, result);
  }
  await fresh();
});

test('a test that\'s paused or over: everyone gets the page itself', async () => {
  await warmForNew(site.tested);
  await fixture('pause', site.tested.id);
  if (!isReal) await zone({ later: 700 });
  const page = async () => {
    // (On the real one, the last copies are there until their minute is over)
    const until = Date.now() + (isReal ? 90000 : 0);
    for (;;) {
      const got = await newcomer().open(site.tested.path);
      if (got.version === 'none' || Date.now() >= until) return got;
      await sleep(1000);
    }
  };
  const before = await counts();
  assert.deepEqual([(await page()).version, (await page()).joins], ['none', undefined]);
  await fixture('start', site.tested.id);
  await warmForNew(site.tested);
  await fixture('end', site.tested.id);
  if (!isReal) await zone({ later: 700 });
  assert.deepEqual([(await page()).version, (await page()).joins], ['none', undefined]);
  assert.ok(total(await counts(), 'visitors') >= total(before, 'visitors'));
});

test('once it\'s disconnected, the rules that are left do nothing', async () => {
  await warmForNew(site.home);
  await fixture('disconnect');
  try {
    if (!isReal) await zone({ clear: true });
    const people = await each(Array.from({ length: 6 }), async () => {
      const visitor = newcomer();
      let page;
      for (let i = 0; i < 3; i++) page = await visitor.open(site.home.path);
      return [page.isCopy, page.joins, visitor.get('_abtestcraft_on')];
    });
    for (const one of people) assert.deepEqual(one, [false, undefined, '1']);
  } finally {
    await fixture('connect');
  }
});
