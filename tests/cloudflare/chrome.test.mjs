// The same in a real Chrome: what visitors see, and that every view counts as it does without Cloudflare.
//
//   BASE=http://127.0.0.1:8080 FIXTURE="php tests/cloudflare/fixture.php /path/to/site" CHROME_BIN=google-chrome \
//     node --test tests/cloudflare/chrome.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { startChrome, sleep } from './chrome.mjs';
import { BASE, finish, fixture, fresh, setUp, settings, total, warm } from './site.mjs';

/** What Chrome sends with every page: visitors who send something else can have another ready page */
let like;
let site, chrome;
test.before(async () => {
  await settings();
  [site, chrome] = await Promise.all([setUp(), startChrome()]);
  await fresh();
  const visitor = await chrome.visitor(BASE);
  await visitor.go(site.plain);
  const own = /^(:.*|connection|cookie|host|x-forwarded-for)$/i;
  like = { headers: Object.fromEntries(Object.entries(visitor.pages[0].sent).filter(([name]) => !own.test(name))
    .map(([name, value]) => [name.toLowerCase(), value])) };
  like.userAgent = like.headers['user-agent'];
  await visitor.close();
  await warm(site.tested, like);
});
test.after(async () => {
  chrome?.stop();
  await finish();
});

const versionOf = visitor => visitor.js("return document.querySelector('#page-version').textContent.split(',')[0]");
const views = async () => total(await fixture('count', site.tested.id), 'impressions');

/** Someone who has the name of their copy: they've seen the page once (or of one version, if it's given) */
async function returning(of) {
  for (let i = 0; i < 30; i++) {
    const visitor = await chrome.visitor(BASE);
    await visitor.go(site.tested.path);
    if (of === undefined || await versionOf(visitor) === of) return visitor;
    await visitor.close();
  }
  assert.fail(`Nobody got ${of}`);
}

test('a visitor who comes back gets the copy, and can\'t tell', async () => {
  const visitor = await chrome.visitor(BASE);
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
  await visitor.reload();
  for (let i = 0; i < 3; i++) {
    await visitor.reload();
    assert.equal(await title(), `${was}!`, 'the old one once at most');
    assert.equal(visitor.pages.at(-1).code, 200);
  }
  await visitor.close();
  await warm(site.tested, like);
});

/** What a visitor does on the site. Returns how often they had a copy. */
async function journey(browser, { tested, goal, plain }) {
  const visitor = await browser.visitor(BASE);
  await visitor.go(tested.path);
  await visitor.reload();
  await visitor.js(`const a = document.createElement('a'); a.href = 'tel:+15550100'; a.textContent = 'Call';
    a.addEventListener('click', e => setTimeout(() => {})); document.body.append(a); a.click();`);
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
        const before = await fixture('count', its.tested.id);
        const copies = await Promise.all(Array.from({ length: 6 }, () => journey(browser, its)));
        assert.equal(copies.every(had => had > 1), state === 'connect', copies.join());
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
