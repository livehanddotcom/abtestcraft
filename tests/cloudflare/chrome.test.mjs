// The same in a real Chrome: what visitors see, and that every view counts as it does without Cloudflare.
//
//   BASE=http://127.0.0.1:8080 FIXTURE="php tests/cloudflare/fixture.php /path/to/site" CHROME_BIN=google-chrome \
//     node --test tests/cloudflare/chrome.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { startChrome, sleep } from './chrome.mjs';
import {
  BASE, finish, fixture, fresh, isReal, newcomer, setUp, settings, total, warm, warmForNew, zone,
} from './site.mjs';

/** What Chrome sends with every page: visitors who send something else can have another ready page */
let like;
let site, chrome;
test.before(async () => {
  await settings();
  [site, chrome] = await Promise.all([setUp(), startChrome()]);
  await fresh();
  like = await chrome.likeness(BASE, site.plain);
  await warm(site.tested, like);
});
test.after(async () => {
  chrome?.stop();
  await finish();
});

const ofStandIn = { skip: isReal && 'needs the stand-in' };
const versionOf = visitor => visitor.js("return document.querySelector('#page-version').textContent.split(',')[0]");
const views = async () => total(await fixture('count', site.tested.id), 'impressions');

/** Someone who has the name of their copy: they've seen the page once (or of one version, if it's given) */
async function returning(of) {
  for (let i = 0; i < 30; i++) {
    const visitor = await chrome.visitor(BASE);
    await visitor.hasCookie();
    await visitor.go(site.tested.path);
    if (of === undefined || await versionOf(visitor) === of) return visitor;
    await visitor.close();
  }
  assert.fail(`Nobody got ${of}`);
}

test('a visitor who comes back gets the copy, and can\'t tell', async () => {
  const visitor = await chrome.visitor(BASE);
  await visitor.hasCookie();
  assert.ok(await visitor.go(site.tested.path));
  const version = await versionOf(visitor);
  assert.deepEqual([visitor.pages.at(-1).cache, visitor.pages.at(-1).kind], ['DYNAMIC', 'ready']);
  for (const again of [() => visitor.go(site.tested.path), visitor.reload, () => visitor.follow(site.tested.path)]) {
    assert.ok(await again(), 'its view is reported');
    assert.ok(visitor.pages.at(-1).isCopy);
    assert.equal(visitor.pages.at(-1).cache, 'HIT');
    assert.equal(await versionOf(visitor), version);
    assert.equal(await visitor.js('return location.href'), BASE + site.tested.path);
  }
  assert.doesNotMatch(await visitor.js('return document.cookie'), /_abtestcraft_copy/);
  const cookie = (await visitor.cookies()).find(c => c.name === '_abtestcraft_copy');
  assert.deepEqual([cookie.path, cookie.httpOnly, cookie.sameSite], [site.tested.path, true, 'Lax']);
  // (The site's clock has been moved: see fixture.php)
  assert.ok(Math.abs(cookie.expires - Date.now() / 1000 - 7 * 86400) < 7200, 'for a week');
  await visitor.close();
});

test('a browser that still has the copy isn\'t sent it again, until the page changes', async () => {
  const visitor = await returning('variant');
  const title = () => visitor.js("return document.querySelector('h1').textContent");
  const before = await views(), was = await title();
  await visitor.reload();
  for (let i = 0; i < 3; i++) assert.ok(await visitor.reload(), 'its view is reported');
  assert.equal(visitor.pages.at(-1).code, 304);
  assert.equal(await title(), was);
  assert.equal(await views(), before + 4, 'and counted');

  await fixture('edit', site.tested.id);
  site.tested.titles.variant = `${was}!`;
  await visitor.reload();
  for (let i = 0; i < 3; i++) {
    await visitor.reload();
    assert.equal(await title(), site.tested.titles.variant, 'the old one once at most');
    assert.equal(visitor.pages.at(-1).code, 200);
  }
  await visitor.close();
  await warm(site.tested, like);
});

/** What the plugin's cookies are like: not how long exactly they're kept */
const cookiesOf = async visitor => (await visitor.cookies())
  .filter(c => c.name.startsWith('_abtestcraft_') && c.name !== '_abtestcraft_copy')
  .map(c => [c.name, c.path, c.secure, c.httpOnly, c.sameSite, Math.round((c.expires - Date.now() / 1000) / 86400)])
  .sort(([a], [b]) => a.localeCompare(b));
const call = `const a = document.createElement('a'); a.href = 'tel:+15550100'; a.textContent = 'Call';
  a.addEventListener('click', e => e.preventDefault()); document.body.append(a); a.click();`;

test('someone new gets their first page from Cloudflare, and can\'t tell', async () => {
  const { path, titles } = site.tested;
  await warmForNew(site.tested, like);
  // The server puts this one in the test
  const other = await chrome.visitor(BASE);
  await other.hasCookie('_ga', '1');
  await other.go(path);

  // (The stand-in can be told what to draw: a number of each version, which someone else has got before)
  for (const draws of isReal ? [null] : [1, 2]) {
    if (!isReal) await zone({ draws });
    await newcomer(like).open(path);
    const before = await fixture('count', site.tested.id);
    const visitor = await chrome.visitor(BASE);
    assert.ok(await visitor.go(path), 'their browser reports them');
    const { cache, isCopy, sent } = visitor.pages.at(-1);
    assert.deepEqual([isReal || cache === 'HIT', isCopy, sent.Cookie ?? sent.cookie], [true, true, undefined]);
    const version = await versionOf(visitor);
    assert.ok(isReal || version === { 1: 'control', 2: 'variant' }[draws]);
    assert.equal(await visitor.js("return document.querySelector('h1').textContent"), titles[version]);
    assert.equal(await visitor.js('return location.href'), BASE + path);
    assert.deepEqual(await cookiesOf(visitor), await cookiesOf(other));
    const added = async what => total(await fixture('count', site.tested.id), what) - total(before, what);
    assert.deepEqual([await added('visitors'), await added('impressions')], [1, 1]);

    // Its script again, as when they come back to the page later: it can neither see nor replace the server's cookies
    const values = async () => (await visitor.cookies()).map(c => `${c.name}=${c.value}`).sort();
    const were = await values();
    await visitor.js("(0, eval)(document.querySelector('script[data-cfasync]').textContent);");
    await sleep(300);
    assert.deepEqual(await values(), were);
    assert.deepEqual([await added('visitors'), await added('impressions')], [1, 1]);

    // The server's page once, with the name of their copy, and then that
    assert.ok(await visitor.reload());
    assert.equal(visitor.pages.at(-1).cache, 'DYNAMIC');
    assert.ok(await visitor.follow(path));
    assert.ok(visitor.pages.at(-1).isCopy);
    assert.equal(await versionOf(visitor), version);
    assert.deepEqual([await added('visitors'), await added('impressions')], [1, 3]);
    await visitor.close();
  }
  if (!isReal) await zone({ draws: null });
  await other.close();
});

test('what someone new does before the site has heard of them counts', ofStandIn, async () => {
  await warmForNew(site.tested, like);
  const before = await fixture('count', site.tested.id);
  const visitor = await chrome.visitor(BASE);
  await visitor.inEachPage(`addEventListener('load', () => setTimeout(() => { ${call} window.called = document.cookie; }, 100));`);
  await zone({ reportsTake: 900 });
  try {
    await visitor.go(site.tested.path);
  } finally {
    await zone({ reportsTake: 0 });
  }
  assert.ok(visitor.pages.at(-1).isCopy);
  assert.match(await visitor.js('return window.called'), /_abtestcraft_vid=.*_abtestcraft_on=1|_abtestcraft_on=1.*_abtestcraft_vid=/);
  await sleep(400);
  const after = await fixture('count', site.tested.id);
  assert.deepEqual(['visitors', 'impressions', 'phone'].map(what => total(after, what) - total(before, what)), [1, 1, 1]);
  await visitor.close();
});

test('someone new who opens the pages of two tests at once is one visitor, in both', ofStandIn, async () => {
  const tested = [site.tested, site.home];
  for (const page of tested) await warmForNew(page, like);
  const counted = () => Promise.all(tested.map(async ({ id }) => {
    const counts = await fixture('count', id);
    return [total(counts, 'visitors'), total(counts, 'impressions')];
  }));
  const before = await counted();
  const first = await chrome.visitor(BASE), second = await first.tab(), tabs = [first, second];
  // The second tab's page comes from Cloudflare as well. By the time its script runs, the first one's has had them join.
  await second.inEachPage('for (const end = Date.now() + 1500; Date.now() < end;);');
  assert.deepEqual(await Promise.all(tabs.map((tab, i) => tab.go(tested[i].path))), [true, true]);
  assert.deepEqual(tabs.map(tab => tab.pages.at(-1).isCopy), [true, true]);
  const ids = (await first.cookies()).filter(cookie => cookie.name === '_abtestcraft_vid');
  assert.equal(ids.length, 1);
  assert.deepEqual(await counted(), before.map(([visitors, views]) => [visitors + 1, views + 1]));
  const versions = await Promise.all(tabs.map(versionOf));
  for (const tab of tabs) assert.ok(await tab.reload());
  assert.deepEqual(await Promise.all(tabs.map(versionOf)), versions);
  assert.deepEqual((await first.cookies()).find(cookie => cookie.name === '_abtestcraft_vid').value, ids[0].value);
  assert.deepEqual(await counted(), before.map(([visitors, views]) => [visitors + 1, views + 2]));
  await first.close();
});

/** What someone new to the site does there. Returns how often they had a copy. */
async function journey(browser, { tested, goal, plain }) {
  const visitor = await browser.visitor(BASE);
  await visitor.go(tested.path);
  await visitor.reload();
  await visitor.js(call);
  await sleep(300);
  await visitor.follow(plain);
  await visitor.back();
  await visitor.follow(tested.path);
  await visitor.follow(goal);
  await visitor.back();
  await visitor.go(tested.path);
  await visitor.close();
  return visitor.pages.filter(page => page.isCopy).length;
}

for (const [name, flags] of [['with', []], ['without', ['--disable-features=BackForwardCache']]]) {
  test(`the same visits count the same, connected or not (${name} Chrome's back/forward cache)`, async () => {
    const browser = await startChrome(flags), counts = {};
    try {
      for (const state of ['connect', 'disconnect']) {
        const its = await setUp();
        await fixture(state);
        await fresh();
        // (Others see it first, so that it's ready)
        if (state === 'connect') await warm(its.tested, like);
        if (state === 'connect') await warmForNew(its.tested, like);
        const before = await fixture('count', its.tested.id);
        const copies = await Promise.all(Array.from({ length: 6 }, () => journey(browser, its)));
        assert.equal(copies.every(had => had > 2), state === 'connect', copies.join());
        const after = await fixture('count', its.tested.id);
        counts[state] = ['visitors', 'impressions', 'phone', 'page'].map(what => total(after, what) - total(before, what));
      }
    } finally {
      browser.stop();
      await fixture('connect');
    }
    assert.deepEqual(counts.connect, counts.disconnect, 'visitors, views, calls and goal pages');
    assert.deepEqual([counts.connect[0], counts.connect[2], counts.connect[3]], [6, 6, 6]);
  });
}

for (const kind of ['prefetch', 'prerender']) {
  test(`a page Chrome gets ahead of time (${kind}) counts when it's opened, once`, async () => {
    await warm(site.tested, like);
    const visitor = await returning();
    await visitor.reload();
    assert.ok(visitor.pages.at(-1).isCopy);
    const version = await versionOf(visitor);
    await visitor.go(site.plain);
    const before = await views();

    await visitor.js(`const s = document.createElement('script'); s.type = 'speculationrules';
      s.textContent = JSON.stringify({ ${kind}: [{ source: 'list', urls: [${JSON.stringify(site.tested.path)}], eagerness: 'immediate' }] });
      document.head.append(s);`);
    await sleep(1500);
    assert.equal(await views(), before, 'not yet');

    await visitor.follow(site.tested.path);
    assert.equal(await versionOf(visitor), version);
    assert.equal(await visitor.js('return performance.getEntriesByType("navigation")[0].type'), 'navigate');
    assert.equal(await views(), before + 1);
    await visitor.close();
  });
}

test('a first page that Chrome shows ahead of time counts when it\'s opened, once', async () => {
  await warmForNew(site.tested, like);
  const visitor = await chrome.visitor(BASE);
  await visitor.go(site.plain);
  const before = await fixture('count', site.tested.id);
  // As if they came from another site, whose page has Chrome do this
  await visitor.js(`document.cookie.split('; ').forEach(c => { document.cookie = c.split('=')[0] + '=;path=/;max-age=0'; });
    const s = document.createElement('script'); s.type = 'speculationrules';
    s.textContent = JSON.stringify({ prerender: [{ source: 'list', urls: [${JSON.stringify(site.tested.path)}], eagerness: 'immediate' }] });
    document.head.append(s);`);
  await sleep(1500);
  assert.doesNotMatch(await visitor.js('return document.cookie'), /_abtestcraft_(vid|on)=/, 'not in the test yet');
  assert.deepEqual(await fixture('count', site.tested.id), before);

  await visitor.follow(site.tested.path);
  await sleep(300);
  assert.match(await visitor.js('return document.cookie'), /_abtestcraft_on=1/);
  const after = await fixture('count', site.tested.id);
  assert.deepEqual(['visitors', 'impressions'].map(what => total(after, what) - total(before, what)), [1, 1]);
  await visitor.close();
});
