// The site under test, for the *.test.mjs here: its pages and settings (fixture.php), and its zone
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { get, Visitor } from './visitor.mjs';

export const BASE = (process.env.BASE ?? 'http://127.0.0.1:8080').replace(/\/$/, '');
export const isReal = process.env.REAL === '1';
const run = promisify(execFile);
const quoted = value => `'${String(value).replaceAll("'", `'\\''`)}'`;
export async function fixture(...args) {
  const { stdout } = await run('sh', ['-c', `${process.env.FIXTURE} ${args.map(quoted).join(' ')}`], { maxBuffer: 1 << 26 });
  return JSON.parse(/^fixture-result:(.*)$/m.exec(stdout)[1]);
}

const SETTINGS = { versionCache: true, requireConsent: false, enableDataLayer: true };
export const settings = more => fixture('settings', JSON.stringify({ ...SETTINGS, ...more }));
/**
 * New pages, a test each, on a site that's connected to Cloudflare. The stand-in gets the rules for them. A real zone
 * has to be told by the site itself, by the command in CONNECT: they aren't on the third rule's list yet.
 */
export async function setUp() {
  const site = await fixture('setup');
  if (!isReal) await zone({ rules: site.rules });
  else if (process.env.CONNECT) await run('sh', ['-c', process.env.CONNECT]);
  return site;
}
/** Leave the site as it was, for whatever is tested on it next */
export const finish = () => fixture('finish');

/** The stand-in's settings, and what it did */
export const zone = async change => (await get(`${BASE}/__proxy`, change && { method: 'POST', body: JSON.stringify(change) })).json();
/** No results of earlier checks, and nothing kept */
export async function fresh(change) {
  await fixture('forget');
  if (!isReal) await zone({ clear: true, ...change });
}

export const total = (counts, what) => ['control', 'variant'].reduce((sum, version) => sum + (counts[version]?.[what] ?? 0), 0);

/**
 * Have a page ready for everyone in both versions: seen by two visitors of each, a minute apart, and in three networks
 *
 * @param {object} of What the visitors are like (their headers)
 */
export async function makeReady(page, of = {}) {
  for (const minute of [0, 1]) {
    if (minute) await fixture('later', 61);
    const seen = { control: 0, variant: 0 };
    for (let i = 0; i < 60 && Math.min(...Object.values(seen)) < 3; i++) {
      const { version, mark } = await new Visitor(BASE, of).open(page.path, { isReported: false });
      if (mark) return;
      seen[version]++;
    }
  }
}

/** Open a page until its copies are there, with a visitor of each version who gets one. */
export async function warm(page, of = {}) {
  await makeReady(page, of);
  const found = {};
  for (let i = 0; i < 40 && Object.keys(found).length < 2; i++) {
    const visitor = new Visitor(BASE, of);
    const { version } = await visitor.open(page.path);
    found[version] ??= visitor;
  }
  for (const visitor of Object.values(found)) {
    for (let i = 0; i < 6 && !visitor.pointer(page.path); i++) await visitor.open(page.path);
    await visitor.open(page.path);
  }
  return found;
}

const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';
/** Someone who was never on the site, not even to answer its banner */
export const newcomer = (of = {}) => new Visitor(BASE, { consent: null, ...of });

/**
 * Have copies of a page for people who are new: it's checked, and seen on computers and phones until it's for everyone
 *
 * @param {object} of What the ones with a computer are like (their headers)
 * @param {boolean} isCheckedHere If not, the site has it checked by itself, once a visitor's browser has reported it
 */
export async function warmForNew(page, of = {}, { isCheckedHere = true } = {}) {
  if (!isReal) await zone({ draws: null });
  // (A real zone takes a few seconds until it goes by a new list everywhere)
  for (const until = Date.now() + (isReal ? 30000 : 0); isCheckedHere;) {
    const { result, forNew } = await fixture('check', page.address);
    if (result === 'passed' && forNew === 'passed') break;
    if (Date.now() >= until) throw new Error(`The check of ${page.path} says ${result}, ${forNew}`);
    await new Promise(done => setTimeout(done, 2000));
  }
  for (let round = 0; round < 6; round++) {
    const got = new Set();
    for (let i = 0; i < 24 && got.size < 4; i++) {
      const { isCopy, version } = await newcomer(i % 2 ? { userAgent: PHONE } : of).open(page.path);
      if (isCopy) got.add(version + i % 2);
    }
    if (got.size === 4) return;
    await fixture('later', 31);
  }
  throw new Error(`No copies of ${page.path} for new visitors`);
}
