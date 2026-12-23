// The same in a real Chrome: what visitors see, and that every view counts as it does without Cloudflare.
//
//   BASE=http://127.0.0.1:8983 FIXTURE="php tests/cloudflare/fixture.php /path/to/site" CHROME_BIN=google-chrome \
//     node --test tests/cloudflare/chrome.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { startChrome, sleep } from './chrome.mjs';
import { BASE, finish, fixture, fresh, setUp, settings, total, warm } from './site.mjs';

let site, chrome;
test.before(async () => {
  await settings();
  [site, chrome] = await Promise.all([setUp(), startChrome()]);
  await warm(site.tested);
});
test.after(async () => {
  await chrome?.stop();
  await finish();
});

const versionOf = visitor => visitor.js("return document.querySelector('#page-version').textContent.split(',')[0]");
const KEPT = ['HIT', 'UPDATING', 'EXPIRED', 'MISS'];

test('a visitor who comes back gets the copy, and can\'t tell', async () => {
  const visitor = await chrome.visitor(BASE);
  assert.ok(await visitor.go(site.tested.path));
  const version = await versionOf(visitor);
  assert.equal(visitor.pages.at(-1).cache, 'DYNAMIC');
  for (const again of [() => visitor.go(site.tested.path), visitor.reload, () => visitor.follow(site.tested.path)]) {
    assert.ok(await again(), 'its view is reported');
    assert.equal(visitor.pages.at(-1).cache, 'HIT');
    assert.equal(await versionOf(visitor), version);
    assert.equal(await visitor.js('return location.href'), BASE + site.tested.path);
  }
  assert.doesNotMatch(await visitor.js('return document.cookie'), /_abtestcraft_copy/);
  const cookie = (await visitor.cookies()).find(c => c.name === '_abtestcraft_copy');
  assert.deepEqual([cookie.path, cookie.httpOnly, cookie.sameSite], [site.tested.path, true, 'Lax']);
  await visitor.close();
});

test('a browser that still has the copy isn\'t sent it again, until the page changes', async () => {
  let visitor;
  for (let i = 0; i < 30 && !visitor; i++) {
    visitor = await chrome.visitor(BASE);
    await visitor.go(site.tested.path);
    if (await versionOf(visitor) === 'variant') break;
    await visitor.close();
    visitor = null;
  }
  const title = () => visitor.js("return document.querySelector('h1').textContent");
  const views = async () => total(await fixture('count', site.tested.id), 'impressions');
  const before = await views(), was = await title();
  await visitor.reload();
  for (let i = 0; i < 3; i++) assert.ok(await visitor.reload(), 'its view is reported');
  assert.equal(visitor.pages.at(-1).code, 304);
  assert.equal(await title(), was);
  assert.equal(await views(), before + 4, 'and counted');

  await fixture('edit', site.tested.id);
  await visitor.reload();
  await visitor.reload();
  assert.equal(await title(), `${was}!`);
  assert.equal(visitor.pages.at(-1).code, 200);
  await visitor.reload();
  assert.equal(await title(), `${was}!`);
  await visitor.close();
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
  return visitor.pages.filter(page => KEPT.includes(page.cache)).length;
}

for (const [name, flags] of [['with', []], ['without', ['--disable-features=BackForwardCache']]]) {
  test(`the same visits count the same, copies on or off (${name} Chrome's back/forward cache)`, async () => {
    const browser = await startChrome(flags), counts = {};
    try {
      for (const cloudflareCopies of [true, false]) {
        await settings({ cloudflareCopies });
        const its = await setUp();
        await fresh();
        // Someone else's visit has the page checked, and is counted too
        const first = await browser.visitor(BASE);
        await first.go(its.tested.path);
        await first.close();
        const copies = await Promise.all(Array.from({ length: 6 }, () => journey(browser, its)));
        assert.equal(copies.every(had => had > 0), cloudflareCopies, copies.join());
        const counted = await fixture('count', its.tested.id);
        counts[cloudflareCopies] = ['visitors', 'impressions', 'phone', 'page'].map(what => total(counted, what));
      }
    } finally {
      browser.stop();
      await settings();
    }
    assert.deepEqual(counts.true, counts.false, 'visitors, views, calls and goal pages');
    assert.equal(counts.true[0], 7);
    assert.equal(counts.true[2], 6);
    assert.equal(counts.true[3], 6);
  });
}

for (const kind of ['prefetch', 'prerender']) {
  test(`a page Chrome gets ahead of time (${kind}) counts when it's opened, once`, async () => {
    const visitor = await chrome.visitor(BASE);
    await visitor.go(site.tested.path);
    await visitor.reload();
    const version = await versionOf(visitor);
    const views = async () => total(await fixture('count', site.tested.id), 'impressions');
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
