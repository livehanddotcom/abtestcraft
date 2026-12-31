// Runs Cloudflare's rule language, as much of it as ABTestCraft's rules use, so that tests use the rules' own text
// (cloudflare\Rules, cloudflare\NewVisitorRules). Anything else in a rule is an error here. The language:
// https://developers.cloudflare.com/ruleset-engine/rules-language/

const TOKEN = /\s*(?:(\d+)|"((?:[^"\\]|\\.)*)"|([a-z][a-z0-9_.]*)|([()[\]{},*]))/iy;

function tokens(text) {
  const all = [];
  TOKEN.lastIndex = 0;
  while (TOKEN.lastIndex < text.trimEnd().length) {
    const at = TOKEN.lastIndex;
    const m = TOKEN.exec(text);
    if (!m) throw new Error(`Can't read the rule at: ${text.slice(at, at + 40)}`);
    if (m[1] !== undefined) all.push({ number: +m[1] });
    else if (m[2] !== undefined) all.push({ string: m[2].replace(/\\(.)/g, '$1') });
    else all.push({ word: m[3] ?? m[4] });
  }
  return all;
}

// The whole value has to match; each * takes as little as it can; upper and lower case are the same
function wildcard(pattern) {
  if (/\*\*/.test(pattern)) throw new Error(`Two wildcards in a row: ${pattern}`);
  return new RegExp('^' + pattern.split('*').map(p => p.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('(.*?)') + '$', 'is');
}

const FUNCTIONS = {
  starts_with: (value, start) => value.startsWith(start),
  ends_with: (value, end) => value.endsWith(end),
  lower: value => value.toLowerCase(),
  concat: (...values) => values.join(''),
  to_string: String,
  // Without the second itself. (The seed is a number here.)
  hash_in_range: (from, to, seed) => from + seed % (to - from),
  // No match: the value as it is
  wildcard_replace: (value, pattern, to) => {
    const m = value.match(wildcard(pattern));
    return m ? to.replace(/\$\{(\d)\}/g, (_, n) => m[n] ?? '') : value;
  },
};
const COMPARE = {
  eq: (a, b) => a === b,
  lt: (a, b) => a < b,
  contains: (a, b) => a.includes(b),
  wildcard: (a, b) => wildcard(b).test(a),
  in: (a, b) => b.includes(a),
};

/** request: {method, host, path, query, rawQuery, headers: {lower-case name: [values]}, time, seed} */
const FIELDS = {
  'http.host': r => r.host,
  'http.request.method': r => r.method,
  'http.request.uri.path': r => r.path,
  'http.request.uri.query': r => r.query,
  // Neither decoded nor in lower case
  'http.request.uri.args.names': r => r.query.split('&').filter(Boolean).map(pair => pair.split('=')[0]),
  // As the visitor sent it, whatever a rule made of it
  'raw.http.request.uri.query': r => r.rawQuery,
  'http.request.headers': r => r.headers,
  'http.request.timestamp.sec': r => r.time,
  'http.cookie': r => (r.headers.cookie ?? []).join('; '),
  'http.user_agent': r => r.headers['user-agent']?.[0] ?? '',
  'cf.random_seed': r => r.seed,
};

/**
 * @param {boolean} isValue Whether it's what a rule sets something to, rather than when it applies
 * @returns {(request: object) => boolean|string|undefined}
 */
export function compile(text, isValue = false) {
  if (text.length > 4096) throw new Error(`A rule can have 4096 characters, this one has ${text.length}`);
  const list = tokens(text);
  let i = 0;
  const is = word => list[i]?.word === word;
  const take = word => { if (!is(word)) throw new Error(`Expected ${word}, got ${JSON.stringify(list[i])}`); i++; };

  function value() {
    const t = list[i++];
    if (t?.string !== undefined) return () => t.string;
    if (t?.number !== undefined) return () => t.number;
    if (t?.word === 'true') return () => true;
    if (t?.word === '{') {
      const members = [];
      while (!is('}')) {
        if (list[i]?.string === undefined) throw new Error(`Expected a text, got ${JSON.stringify(list[i])}`);
        members.push(list[i++].string);
      }
      take('}');
      return () => members;
    }
    if (FUNCTIONS[t?.word]) {
      const args = [];
      take('(');
      do { args.push(value()); } while (is(',') && ++i);
      take(')');
      return r => {
        const values = args.map(a => a(r));
        return values.includes(undefined) ? undefined : FUNCTIONS[t.word](...values);
      };
    }
    if (!FIELDS[t?.word]) throw new Error(`Unknown field ${JSON.stringify(t)}`);
    let read = FIELDS[t.word];
    while (is('[')) {
      const inner = read, key = list[++i];
      i++;
      take(']');
      // (`[*]` is each of them)
      if (key.word !== '*') read = r => inner(r)?.[key.string ?? key.number];
    }
    return read;
  }
  function comparison() {
    if (is('not')) { i++; const inner = comparison(); return r => !inner(r); }
    if (is('(')) { i++; const inner = or(); take(')'); return inner; }
    if (is('all')) { i++; take('('); const inner = comparison(); take(')'); return r => inner(r).every(Boolean); }
    const left = value(), compare = COMPARE[list[i]?.word];
    if (!compare) return r => left(r) ?? false;
    i++;
    const right = value();
    return r => {
      const v = left(r);
      // A header that isn't there matches nothing
      return Array.isArray(v) ? v.map(one => compare(one, right(r))) : v !== undefined && compare(v, right(r));
    };
  }
  function and() { const all = [comparison()]; while (is('and')) { i++; all.push(comparison()); } return r => all.every(f => f(r)); }
  function or() { const any = [and()]; while (is('or')) { i++; any.push(and()); } return r => any.some(f => f(r)); }

  const result = isValue ? value() : or();
  if (i !== list.length) throw new Error(`Left over: ${JSON.stringify(list.slice(i, i + 5))}`);
  return result;
}

/** What Cloudflare does with the site's rules, by phase, as `./craft abtestcraft/cloudflare/rules --json` prints them */
export function rules({ http_request_transform: rewrites = [], http_request_cache_settings: caches = [], http_request_late_transform: late = [] }) {
  const on = (list, does) => list.filter(rule => rule.enabled)
    .map(rule => ({ isFor: compile(rule.expression), ...does(rule.action_parameters) }));
  const rewrite = on(rewrites, ({ uri }) => ({ query: compile(uri.query.expression, true) }));
  const cache = on(caches, settings => ({ settings }));
  const headers = on(late, ({ headers: all }) => ({
    values: Object.entries(all).map(([name, { expression }]) => [name.toLowerCase(), compile(expression, true)]),
  }));
  return {
    /** The request as it goes on, and the settings of the cache rules that are for it, if any: the last one wins */
    apply(request) {
      let sent = { rawQuery: request.query, ...request };
      const its = rewrite.filter(({ isFor }) => isFor(sent));
      // (What a later one would see of an earlier one's work isn't known from the documentation)
      if (its.length > 1) throw new Error('Two rules rewrite the same request');
      if (its.length) sent = { ...sent, query: its[0].query(sent) };
      const theirs = cache.filter(({ isFor }) => isFor(sent));
      const settings = theirs.length ? Object.assign({}, ...theirs.map(rule => rule.settings)) : null;
      const added = headers.filter(({ isFor }) => isFor(sent))
        .flatMap(({ values }) => values.map(([name, value]) => [name, [value(sent)]]));
      return { request: { ...sent, headers: { ...sent.headers, ...Object.fromEntries(added) } }, settings };
    },
  };
}
