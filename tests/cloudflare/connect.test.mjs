// The whole of it in a real Chrome, as an owner and their visitors meet it: connect by signing in at Cloudflare, copies,
// a test on another page, disconnect. Cloudflare is the stand-in, with an account to sign in to (account.mjs).
//
// The site's address has to be https://www.example.com (PRIMARY_SITE_URL), and ABTESTCRAFT_CLOUDFLARE_CLIENT anything.
//
//   openssl req -x509 -newkey rsa:2048 -nodes -subj /CN=www.example.com -keyout key.pem -out crt.pem
//   cat key.pem crt.pem > cert.pem; echo '{}' > rules.json; CERT=cert.pem node proxy.mjs 8080 8180 rules.json
//   BASE=https://www.example.com AT=https://127.0.0.1:8080 STAND_IN=https://127.0.0.1:8080 CHROME_BIN=google-chrome \
//     FIXTURE="php tests/cloudflare/fixture.php /path/to/site" node --test tests/cloudflare/connect.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { sleep, startChrome } from './chrome.mjs';
import { BASE, finish, fixture, newcomer, warm, warmForNew, zone } from './site.mjs';

const SETTINGS = '/admin/settings/plugins/abtestcraft', PART = "document.querySelector('[data-abtc-cloudflare]')";
const [REWRITE, CACHE, HEADERS] = ['http_request_transform', 'http_request_cache_settings', 'http_request_late_transform'];
/** The rules' names, by phase, once they're in */
const ALL = [['ABTestCraft 1:', 'ABTestCraft 3:'], ['ABTestCraft 2:'], ['ABTestCraft 4:']];
const EVERYTHING = ['zone.read', 'zone-transform-rules.write', 'cache-settings.write'], TOKEN = 'a-token-made-for-this-test-only';
/** The plugin's settings, but for the ones that connecting changes */
const PLAIN = { requireConsent: false };
let site, chrome, owner;

const DOMAIN = 'example.com';
/** The account (after a change of it), and the rules of its only domain */
const account = async ({ rules, ...change } = {}) => {
  const { account: its } = await zone({ account: { ...change, ...(rules && { domains: { [DOMAIN]: rules } }) } });
  return { ...its, rules: its.domains[DOMAIN] };
};
/** What the rules in the account are called, by phase */
const names = ({ rules }) => [REWRITE, CACHE, HEADERS].map(phase => (rules[phase] ?? []).map(rule => rule.description));
/** What was changed there: "POST <phase>" */
const changes = ({ log }) => log.filter(line => /^[A-Z]+ /.test(line) && !/\(trial\)|: \d/.test(line)).map(line => line.split(' ').slice(0, 2).join(' '));
/** The rule with the list of tested pages */
const list = async () => (await account()).rules[REWRITE].at(-1).expression;
const said = () => owner.until(`document.readyState === 'complete' && [...document.querySelectorAll('.notification')].map(n => n.innerText.trim()).join(' ')`, 90000);
const part = () => owner.js(`return ${PART}.innerText.replace(/\\s+/g, ' ')`);
const press = async name => {
  await owner.until(`[...${PART}.querySelectorAll('button')].some(b => b.textContent.trim() === ${JSON.stringify(name)})`);
  await owner.js(`const b = [...${PART}.querySelectorAll('button')].find(b => b.textContent.trim() === ${JSON.stringify(name)});
    b.scrollIntoView({ block: 'center' }); b.click();`);
};
const look = async name => {
  await owner.js(`${PART}.scrollIntoView({ block: 'center' })`);
  await owner.shot(name);
};
/** At Cloudflare: approve it, or not, and go on from our own page to the site */
async function approve(name, isApproved = true) {
  await owner.until("location.host === 'dash.cloudflare.com' && document.querySelector('#authorize')?.href");
  await owner.shot(`${name}-cloudflare`);
  await owner.js(`document.querySelector('${isApproved ? '#authorize' : '#cancel'}').click()`);
  if (!process.env.RETURN_PAGE) return;
  await owner.until("location.host === 'abtestcraft.com' && (document.querySelector('#go').href || !document.querySelector('#no').hidden)");
  await owner.shot(`${name}-return`);
  if (isApproved) await owner.js("document.querySelector('#go').click()");
}

test.before(async () => {
  // As it is after the plugin was installed: "Keep tested pages ready" is off, and Cloudflare knows nothing of it
  await finish();
  await fixture('settings', JSON.stringify(PLAIN));
  [site, chrome] = await Promise.all([fixture('setup', 'alone'), startChrome()]);
  await zone({ clear: true, account: { domains: { [DOMAIN]: {} }, most: 10, tokens: {}, log: [] } });
  owner = await chrome.visitor(BASE);
  await owner.go((await fixture('enter')).replace(BASE, ''));
});
test.after(async () => {
  chrome?.stop();
  await finish();
  // The stand-in goes by the rules it's given again, for the other tests
  await zone({ clear: true, account: { domains: {} } });
});

test('an owner who doesn\'t approve it changes nothing', async () => {
  await owner.go(SETTINGS);
  assert.match(await part(), /You sign in at Cloudflare and approve ABTestCraft.* This also switches on “Keep tested pages ready”/);
  await look('1-before');
  await press('Connect to Cloudflare');
  await approve('2-refused', false);
  const { rules, tokens, log } = await account();
  assert.deepEqual([rules, tokens, log], [{}, {}, ['asked for zone.read zone-transform-rules.write cache-settings.write']]);
  await owner.go(SETTINGS);
  assert.doesNotMatch(await part(), /Disconnect/);
});

test('they sign in, approve it, and it\'s connected', async () => {
  await account({ log: [] });
  await press('Connect to Cloudflare');
  await approve('3-approved');
  assert.match(await said(), /^Connected: ABTestCraft’s rules are in Cloudflare for example\.com\.$/);
  await look('4-connected');
  assert.equal(await owner.js('return location.pathname + location.search'), SETTINGS);
  assert.match(await part(), /www\.example\.com .*Checked .*Tested pages that can have copies: 0 of 3/, 'and pages are kept ready');

  const its = await account();
  assert.deepEqual(names(its).map(all => all.map(name => name.slice(0, 14))), ALL);
  assert.deepEqual(its.tokens, {}, 'the access is given back');
  assert.equal(its.log.at(-1), 'given back');
  assert.deepEqual(changes(its), [REWRITE, CACHE, HEADERS, REWRITE].map(phase => `POST ${phase}`));
  assert.equal(its.log.filter(line => line.endsWith('(trial)')).length, 4, 'each of them was tried first');
});

test('visitors get copies by these rules, also their first page', async () => {
  const like = await chrome.likeness(BASE, site.plain);
  await warm(site.tested, like);
  await warmForNew(site.tested, like);
  const visitor = await chrome.visitor(BASE);
  for (const kind of ['copy', 'ready', 'copy']) {
    assert.ok(await visitor.go(site.tested.path), 'its view is reported');
    assert.equal(visitor.pages.at(-1).kind, kind);
  }
  assert.ok((await visitor.cookies()).filter(c => c.name.startsWith('_abtestcraft_')).every(c => c.secure));
  await visitor.close();
});

test('a test on another page: the settings say so, and connecting again puts it on the list', async () => {
  assert.ok((await list()).includes(`"${site.below.path}"`));
  await account({ log: [] });
  const more = await fixture('setup', 'alone');
  assert.ok(!(await list()).includes(more.tested.path));
  await owner.go(SETTINGS);
  assert.match(await part(), new RegExp(`Cloudflare doesn’t know yet that these pages are tested: .*${more.tested.path}`));
  await look('5-another-test');
  await press('Connect again');
  await approve('6-again');
  assert.match(await said(), /^Connected: /);
  assert.ok((await list()).includes(more.tested.path));
  assert.doesNotMatch(await part(), /doesn’t know yet/);
  assert.deepEqual(changes(await account()), [`PATCH ${REWRITE}`], 'only the list has changed');
  await warmForNew(more.tested);
});

test('they disconnect, and Cloudflare is as it was', async () => {
  await owner.go(SETTINGS);
  await press('Disconnect');
  await owner.shot('7-disconnect');
  await press('Disconnect and remove the rules');
  await approve('8-remove');
  assert.match(await said(), /^Disconnected: within about ten minutes, every page comes from this server again\. ABTestCraft’s rules are gone from example\.com\.$/);
  await look('9-disconnected');
  const { rules, tokens } = await account();
  assert.deepEqual([names({ rules }).flat(), tokens], [[], {}]);
  const page = await newcomer().open(site.tested.path);
  assert.deepEqual([page.status, page.isCopy, page.cache], [200, false, 'DYNAMIC']);
});

test('with a token instead: what Cloudflare refuses is said, and nothing is done by halves', async () => {
  const own = { description: 'Keep it all', expression: 'true', action: 'set_cache_settings', action_parameters: { cache: true } };
  const theirs = { http_request_cache_settings: Array.from({ length: 10 }, (_, i) => ({ id: `own${i}`, ...own })) };
  const enter = async token => {
    await owner.js(`${PART}.querySelector('input[type=password]').closest('details').open = true;
      ${PART}.querySelector('input[type=password]').value = ${JSON.stringify(token)};`);
    await press('Connect');
    return owner.until(`!${PART}.querySelector('button[disabled]') && ${PART}.querySelector('[data-abtc-said]').textContent`);
  };
  await owner.go(SETTINGS);
  for (const [may, rules, why] of [
    [undefined, {}, /^Cloudflare refused this\. .* Cloudflare’s answer: Invalid access token$/],
    [['zone.read', 'cache-settings.write'], {}, /^Cloudflare refused this\. A token needs Transform Rules: Edit/],
    [['zone-transform-rules.write', 'cache-settings.write'], {}, /^Cloudflare shows no active domain for www\.example\.com/],
    [EVERYTHING, theirs, /^The domain’s plan at Cloudflare allows 10 active Cache Rules, and there’s no room for another\./],
  ]) {
    await account({ rules, tokens: may ? { [TOKEN]: may } : {}, log: [] });
    assert.match(await enter(TOKEN), why);
    const its = await account();
    assert.deepEqual([changes(its), its.rules], [[], rules]);
  }
  await look('10-refused');
  assert.doesNotMatch(await part(), /Disconnect/);

  // Now there's room for one
  await account({ rules: { [CACHE]: theirs[CACHE].slice(0, 1) } });
  await press('Connect');
  assert.match(await said(), /^Connected: /);
  assert.deepEqual(names(await account())[1], ['Keep it all', (await account()).rules[CACHE][1].description], 'after the owner\'s');
});

test('with a token in the site\'s environment, the list is renewed by itself', async () => {
  await fixture('settings', JSON.stringify({ ...PLAIN, env: { ABTESTCRAFT_CLOUDFLARE_TOKEN: TOKEN } }));
  const more = await fixture('setup', 'alone');
  await owner.go('/admin/abtestcraft/tests');
  // (Craft's queue runs while someone is in the control panel)
  for (let i = 0; i < 100 && !(await list()).includes(more.tested.path); i++) await sleep(300);
  assert.ok((await list()).includes(more.tested.path));
  await owner.go(SETTINGS);
  assert.match(await part(), /The list of tested pages at Cloudflare is renewed by itself/);
  await look('11-environment');
  await press('Disconnect');
  await press('Disconnect and remove the rules');
  assert.match(await said(), /^Disconnected: .* gone from example\.com\.$/);
  assert.deepEqual(names(await account()).flat(), ['Keep it all']);
});
