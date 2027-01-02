// The whole way: a real site, its two rules and Cloudflare's cache (proxy.mjs, or the real one), many visitors.
//
//   BASE=http://127.0.0.1:8080 FIXTURE="php tests/cloudflare/fixture.php /path/to/site" \
//     node --test tests/cloudflare/site.test.mjs
//
// BASE is the site's own address, where the stand-in listens. With REAL=1 it's behind the real Cloudflare: what needs
// the stand-in's settings is left out.
import test from 'node:test';
import assert from 'node:assert/strict';
import { Visitor, each, get } from './visitor.mjs';
import { BASE, finish, fixture, fresh, isReal, makeReady, setUp, settings, total, warm, zone } from './site.mjs';

const ofStandIn = { skip: isReal && 'needs the stand-in' };
const sleep = ms => new Promise(done => setTimeout(done, ms));
let site;

test.before(async () => {
  await settings();
  site = await setUp();
  await fresh();
});
test.after(finish);

test('the first view is the server\'s, and the page is checked before anyone gets a copy', ofStandIn, async () => {
  await makeReady(site.tested);
  await fresh();
  const visitor = new Visitor(BASE);
  const first = await visitor.open(site.tested.path, { isReported: false });
  assert.equal(first.status, 200);
  assert.equal(first.cache, 'DYNAMIC');
  assert.equal(first.kind, 'ready');
  assert.ok(first.mark, 'it says which copy they get next');
  assert.equal(visitor.pointer(site.tested.path), undefined);
  assert.equal((await zone()).log.length, 1, 'no check without a report');
  await visitor.report(first);
  assert.equal(visitor.pointer(site.tested.path), undefined, 'the first report only starts the check');
  let again;
  for (let i = 0; i < 20 && !visitor.pointer(site.tested.path); i++) {
    again = await visitor.open(site.tested.path);
    assert.equal(again.version, first.version);
  }
  assert.match(visitor.pointer(site.tested.path), /^1~c[a-f0-9]{19}~$/);
  const miss = await visitor.open(site.tested.path);
  assert.equal(miss.cache, 'MISS');
  assert.ok(miss.isCopy);
  const hit = await visitor.open(site.tested.path);
  assert.equal(hit.cache, 'HIT');
  assert.equal(hit.version, first.version);
  assert.equal(hit.title, site.tested.titles[first.version]);
});

test('nobody has a copy of a page that isn\'t ready in both versions', async () => {
  const visitors = await each(Array.from({ length: 8 }), async () => {
    const visitor = new Visitor(BASE);
    for (let i = 0; i < 3; i++) assert.equal((await visitor.open(site.below.path)).mark, undefined);
    return visitor;
  });
  assert.ok(visitors.every(visitor => !visitor.pointer(site.below.path)));
});

test('a copy has nothing of the visitor who asked for it', async () => {
  const { control } = await warm(site.tested);
  const page = await control.open(site.tested.path, { isReported: false });
  assert.ok(page.isCopy, page.cache);
  assert.deepEqual(page.setCookies, []);
  assert.equal(page.headers.get('cache-control'), 'private, no-cache');
  assert.equal(page.headers.get('cloudflare-cdn-cache-control'), null);
  assert.ok(!page.html.includes(control.get('_abtestcraft_vid')), 'their ID');
  const allowed = /^(age|alt-svc|cache-control|cf-.*|connection|content-(encoding|language|length|type)|date|host|keep-alive|last-modified|nel|report-to|server|server-timing|speculation-rules|transfer-encoding|vary|x-(powered-by|robots-tag|abtestcraft-page))$/;
  assert.deepEqual([...page.headers.keys()].filter(name => !allowed.test(name)), []);
});

test('what a page says to one visitor is no use to another', async () => {
  const { control, variant } = await warm(site.tested);
  // As if something on the way had kept their page and handed it to someone of the other version
  variant.jar.delete(`_abtestcraft_copy;${site.tested.path}`);
  const theirs = await variant.open(site.tested.path, { isReported: false });
  assert.equal(theirs.kind, 'ready');
  control.jar.delete(`_abtestcraft_copy;${site.tested.path}`);
  await control.report(theirs);
  assert.equal(control.pointer(site.tested.path), undefined);
  await variant.report(theirs);
  assert.ok(variant.pointer(site.tested.path));
});

test('what the site adds to the finished page for one visitor is never shared', ofStandIn, async () => {
  const { control: ann } = await warm(site.tested);
  const views = async () => (await fixture('count', site.tested.id)).control.impressions;
  const before = await views();
  ann.set('fixture_name', 'Ann'); // router.php: from now on the site greets them
  await zone({ clear: true });
  const theirs = await ann.open(site.tested.path);
  assert.match(theirs.html, /Hello Ann/);
  assert.ok(!theirs.isCopy, 'Cloudflare was given their page');
  assert.deepEqual((await zone()).kept, []);
  assert.equal(await views(), before + 1);
  for (let i = 0; i < 3; i++) {
    const again = await ann.open(site.tested.path);
    assert.match(again.html, /Hello Ann/);
    assert.ok(!again.isCopy);
  }
  assert.equal(await views(), before + 4);

  const { control: other } = await warm(site.tested);
  const page = await other.open(site.tested.path, { isReported: false });
  assert.ok(page.isCopy);
  assert.ok(!page.html.includes('Ann'));
});

test('everyone keeps their version, and every view and visitor is counted once', async () => {
  await warm(site.tested);
  const before = await fixture('count', site.tested.id);
  const goals = before;
  const VISITORS = 30, VIEWS = 5;
  const seen = { copies: 0, control: 0, variant: 0 };
  await each(Array.from({ length: VISITORS }), async (_, i) => {
    const visitor = new Visitor(BASE);
    let version;
    for (let view = 0; view < VIEWS; view++) {
      const page = await visitor.open(site.tested.path);
      assert.equal(page.status, 200);
      version ??= page.version;
      assert.equal(page.version, version);
      assert.equal(page.title, site.tested.titles[version]);
      assert.equal(page.answer.success, true);
      seen.copies += page.isCopy ? 1 : 0;
    }
    seen[version]++;
    if (i % 3 === 0) await visitor.open(site.goal);
  });
  const after = await fixture('count', site.tested.id);
  for (const version of ['control', 'variant']) {
    const added = what => (after[version]?.[what] ?? 0) - (before[version]?.[what] ?? 0);
    assert.equal(added('visitors'), seen[version], `${version} visitors`);
    assert.equal(added('impressions'), seen[version] * VIEWS, `${version} views`);
  }
  assert.equal(total(after, 'page') - total(goals, 'page'), VISITORS / 3, 'goal pages reached');
  // The first is the server's, and its report gives them the name of their copy: all others can be copies
  assert.ok(seen.copies >= VISITORS * (VIEWS - 1) * 0.95, `${seen.copies} copies`);
});

test('the pages below it, and the home page above them all, have their own', async () => {
  await warm(site.tested);
  await warm(site.below);
  await warm(site.home);
  await each(Array.from({ length: 12 }), async () => {
    const visitor = new Visitor(BASE);
    const versions = {};
    for (let round = 0; round < 4; round++) {
      for (const which of ['home', 'below', 'tested']) {
        const page = await visitor.open(site[which].path);
        versions[which] ??= page.version;
        assert.equal(page.title, site[which].titles[versions[which]], which);
        if (round > 1) assert.ok(page.isCopy, `${which}: ${page.cache}`);
      }
      const plain = await visitor.open(site.plain);
      assert.equal(plain.cache, 'DYNAMIC');
      assert.equal(plain.version, 'none');
    }
  });
});

test('nobody with a session, and nobody who isn\'t opening the page', async () => {
  const { variant } = await warm(site.tested);
  assert.ok((await variant.open(site.tested.path)).isCopy);
  for (const dest of ['empty', 'iframe', null]) {
    assert.ok(!(await variant.open(site.tested.path, { dest, isReported: false })).isCopy, String(dest));
  }
  assert.ok(!(await variant.open(`${site.tested.path}?utm_source=x`)).isCopy);
  assert.ok((await variant.open(site.tested.path)).isCopy);
  variant.set('CraftSessionId', 'abcdef0123456789abcdef0123456789');
  for (let i = 0; i < 2; i++) {
    const theirs = await variant.open(site.tested.path);
    assert.equal(theirs.cache, 'DYNAMIC');
    assert.equal(theirs.version, 'variant');
  }
});

test('names that aren\'t the page\'s get the ordinary page, which isn\'t kept', async () => {
  const { control, variant } = await warm(site.tested);
  const [, ofControl] = control.pointer(site.tested.path).split('~');
  const [, ofVariant] = variant.pointer(site.tested.path).split('~');
  assert.notEqual(ofControl, ofVariant);
  const { path } = site.tested;
  // The other version's name, one of nothing, and no name at all
  for (const name of [ofVariant, 'c0123456789abcdef012', 'c', '..%2F', '%00', '']) {
    control.set('_abtestcraft_copy', `1~${name}~`, { path });
    const page = await control.open(path, { isReported: false });
    assert.equal(page.status, 200, name);
    if (name === ofVariant) {
      // Theirs to ask for, as a page anyone can get, but it isn't counted for them
      assert.equal(page.version, 'variant');
      const before = await fixture('count', site.tested.id);
      await control.report(page);
      assert.deepEqual(await fixture('count', site.tested.id), before);
      assert.equal(control.pointer(path), undefined);
    } else {
      assert.ok(!page.isCopy, name);
      assert.equal(page.version, 'control', name);
      assert.match(page.headers.get('cache-control'), /private/);
      assert.equal(control.pointer(path), undefined, 'the browser is told to forget it');
    }
  }
  // In the address bar, the name does nothing
  for (const query of [`__abtc=${ofVariant}`, '__abtc[]=1', '__abtc=', `__abtc=${ofVariant}&a=1`]) {
    const stranger = new Visitor(BASE);
    const page = await stranger.open(`${path}?${query}`);
    assert.equal(page.status, 200, query);
    assert.ok(!page.isCopy, query);
    assert.ok(['DYNAMIC', 'BYPASS'].includes(page.cache), `${query}: ${page.cache}`);
  }
});

test('a visitor who withdraws consent gets no copies, on any page', async () => {
  await settings({ requireConsent: true });
  try {
    const { variant } = await warm(site.tested);
    await warm(site.home);
    for (let i = 0; i < 6 && !(await variant.open(site.home.path)).isCopy; i++);
    assert.ok((await variant.open(site.tested.path)).isCopy);
    variant.set('_abtestcraft_consent', '0');
    const page = await variant.open(site.tested.path);
    assert.ok(!page.isCopy);
    assert.equal(page.version, 'none');
    assert.equal(variant.get('_abtestcraft_on'), undefined);
    assert.equal(variant.pointer(site.tested.path), undefined);
    assert.ok(variant.pointer(site.home.path), 'the browser still has the other page\'s');
    // Their banner is asked again, and they say yes: a new visitor, whose old copy isn't handed out as if it were theirs
    assert.ok(!(await variant.open(site.home.path)).isCopy);
  } finally {
    await settings();
  }
});

/** A new page has five minutes. Once it's made again, it has until the next full or half hour, and copies ten minutes. */
async function makeItLast(page) {
  await warm(page);
  await fixture('later', 'next');
  await warm(page);
  await fresh();
  return warm(page);
}

test('after a change, a returning visitor sees the old copy once at most', ofStandIn, async () => {
  const { variant } = await makeItLast(site.tested);
  const old = await variant.open(site.tested.path);
  assert.ok(old.isCopy);
  const pointer = variant.pointer(site.tested.path);
  await fixture('edit', site.tested.id);
  site.tested.titles.variant = `${old.title}!`;
  const now = site.tested.titles.variant;
  // Someone new gets it at once
  for (let i = 0, version; i < 20 && version !== 'variant'; i++) {
    const page = await new Visitor(BASE).open(site.tested.path);
    version = page.version;
    assert.equal(page.title, site.tested.titles[version]);
  }
  // Cloudflare isn't told. It asks for the next one with this one's request, and that isn't another view.
  await zone({ later: 61 });
  const views = async () => total(await fixture('count', site.tested.id), 'impressions'), before = await views();
  const last = await variant.open(site.tested.path);
  assert.deepEqual([last.cache, last.title], ['UPDATING', old.title]);
  await sleep(1000);
  assert.equal(await views(), before + 1);
  assert.equal(variant.pointer(site.tested.path), undefined, 'its report says that it\'s over');
  for (let i = 0; i < 3; i++) assert.equal((await variant.open(site.tested.path)).title, now);
  await warm(site.tested);
  await variant.open(site.tested.path);
  assert.notEqual(variant.pointer(site.tested.path), pointer);
  const copy = await variant.open(site.tested.path);
  assert.ok(copy.isCopy);
  assert.equal(copy.title, now);
});

test('a copy is renewed every minute, by one request', ofStandIn, async () => {
  const { control } = await makeItLast(site.tested);
  await zone({ later: 61 });
  const before = (await zone()).log.length;
  const pages = await Promise.all(Array.from({ length: 5 }, () => control.open(site.tested.path, { isReported: false })));
  for (const page of pages) assert.ok(page.isCopy && ['UPDATING', 'HIT'].includes(page.cache), page.cache);
  await sleep(1500);
  assert.equal((await control.open(site.tested.path, { isReported: false })).cache, 'HIT');
  assert.equal((await zone()).log.length, before + 6);
  await zone({ later: 700 });
  assert.equal((await control.open(site.tested.path)).cache, 'EXPIRED');
});

test('while the site answers with errors, an old copy ends when it would have anyway', ofStandIn, async () => {
  const { control } = await makeItLast(site.tested);
  const open = () => control.open(site.tested.path, { isReported: false });
  try {
    await zone({ isDown: 503, later: 61 });
    assert.equal((await open()).cache, 'UPDATING');
    await zone({ later: 540 });
    assert.equal((await open()).cache, 'UPDATING');
    await zone({ later: 60 });
    assert.equal((await open()).status, 503);
  } finally {
    await zone({ isDown: false });
  }
  assert.equal((await open()).status, 200);
});

test('a zone that keeps the wrong thing is found out before anyone gets a copy', ofStandIn, async () => {
  await makeReady(site.tested);
  const wrong = {
    'not-rewritten': { rewrite: false },
    'not-kept': { cache: false },
    'mixed': { ignoreQuery: true },
    'private-kept': { forceTtl: 3600 },
    'kept-for-all': { forceTtlBefore: 3600 },
    'browser-ttl': { respectBrowser: false },
    'not-cloudflare': { isCloudflare: false },
    'challenged': { challenge: true },
    'no-answer': { isDown: true },
  };
  for (const [result, change] of Object.entries(wrong)) {
    await fresh(change);
    const checked = await fixture('check', site.tested.address);
    assert.equal(checked.result, result);
    // With what the first one left there too
    assert.equal((await fixture('check', site.tested.address)).result, result, `${result}, again`);
    if (result === 'no-answer') continue;
    const visitor = new Visitor(BASE);
    const { version, title } = await visitor.open(site.tested.path);
    // Whatever such a zone has kept of the check is the page itself
    assert.ok(Object.values(site.tested.titles).includes(title), `${result}: a visitor sees "${title}"`);
    for (let i = 0; i < 3; i++) {
      const page = await visitor.open(site.tested.path);
      assert.ok(!page.isCopy, result);
      assert.equal(page.version, version, result);
    }
    assert.equal(visitor.pointer(site.tested.path), undefined, result);
  }
  await fresh();
  assert.equal((await fixture('check', site.tested.address)).result, 'passed');
});

test('a zone that already hands out the page to everyone is told so', ofStandIn, async () => {
  // One rule that forces a lifetime and ignores the query string: the check's own requests get the page it has, too
  await fresh({ forceTtl: 3600, ignoreQuery: true });
  const asBot = () => get(site.tested.address, { headers: { 'user-agent': 'Some other bot' } });
  await asBot();
  assert.equal((await asBot()).headers.get('cf-cache-status'), 'HIT');
  assert.equal((await fixture('check', site.tested.address)).result, 'kept-for-all');
  await fresh();
});

test('a page the web server has a file of can be checked too', ofStandIn, async t => {
  const address = BASE + site.plain;
  await fresh({ servesStored: true });
  let page;
  for (let i = 0; i < 3; i++) page = await new Visitor(BASE).open(site.plain);
  if (page.headers.get('x-served-by') !== 'file') return t.skip('Blitz isn\'t there, or has stored nothing');
  assert.equal((await fixture('check', address)).result, 'passed');
  await fresh({ servesStored: true, rewrite: false });
  assert.equal((await fixture('check', address)).result, 'not-rewritten');
  await fresh();
});

test('the check is nobody\'s visit', async () => {
  await warm(site.tested);
  const before = await fixture('count', site.tested.id);
  assert.equal((await fixture('check', site.tested.address)).result, 'passed');
  assert.deepEqual(await fixture('count', site.tested.id), before);
});

test('a zone that starts mixing them up later: no more copies, and it\'s over within a minute', ofStandIn, async () => {
  await fresh();
  const { control, variant } = await warm(site.tested);
  const page = site.tested;
  const before = await fixture('count', page.id);
  // As if the owner now has a rule that keeps the page for everyone, whatever the query string
  await zone({ ignoreQuery: true });
  try {
    const views = { control: 0, variant: 0 };
    let wrong = 0;
    for (let i = 0; i < 4; i++) {
      for (const [version, visitor] of Object.entries({ control, variant })) {
        const got = await visitor.open(page.path);
        if (got.version === version) views[version]++;
        else wrong++;
      }
    }
    assert.ok(wrong >= 1, 'the zone does mix them up');
    assert.equal(control.pointer(page.path), undefined);
    assert.equal(variant.pointer(page.path), undefined);
    // What was kept has a minute, and is shown once more while Cloudflare asks for the current page
    await zone({ later: 61 });
    await control.open(page.path, { isReported: false });
    await sleep(800);
    for (let i = 0; i < 3; i++) {
      for (const [version, visitor] of Object.entries({ control, variant })) {
        const got = await visitor.open(page.path);
        assert.equal(got.version, version);
        assert.ok(!got.isCopy);
        views[version]++;
      }
    }
    // A wrong one isn't counted, for either. The one request Cloudflare made in the background can be: the server
    // answered it with the visitor's own page, and can't tell that nobody saw it.
    const after = await fixture('count', page.id);
    for (const version of ['control', 'variant']) {
      const extra = after[version].impressions - before[version].impressions - views[version];
      assert.ok(extra === 0 || (extra === 1 && version === 'control'), `${version}: ${extra} more`);
      assert.equal(after[version].visitors, before[version].visitors, version);
    }
  } finally {
    await fresh();
  }
});

test('a test that\'s paused or over: everyone gets the page itself', async () => {
  const { control, variant } = await warm(site.tested);
  await fixture('pause', site.tested.id);
  for (const visitor of [control, variant]) {
    await visitor.open(site.tested.path); // Can be the last copy
    const page = await visitor.open(site.tested.path);
    assert.equal(page.version, 'none');
    assert.equal(visitor.pointer(site.tested.path), undefined);
  }
  await fixture('start', site.tested.id);
  assert.equal((await variant.open(site.tested.path)).version, 'variant');
  await warm(site.tested);
  await variant.open(site.tested.path);
  assert.ok((await variant.open(site.tested.path)).isCopy);
  await fixture('end', site.tested.id);
  await variant.open(site.tested.path);
  assert.equal((await variant.open(site.tested.path)).version, 'none');
});

test('once it\'s disconnected, nothing is left of it', async () => {
  const { variant } = await warm(site.home);
  assert.ok((await variant.open(site.home.path)).isCopy);
  await fixture('disconnect');
  try {
    await variant.open(site.home.path); // Can be the last copy
    const page = await variant.open(site.home.path);
    assert.equal(page.kind, 'ready');
    assert.equal(page.mark, undefined);
    assert.equal(page.version, 'variant');
    assert.equal(variant.pointer(site.home.path), undefined);
  } finally {
    await fixture('connect');
  }
});
