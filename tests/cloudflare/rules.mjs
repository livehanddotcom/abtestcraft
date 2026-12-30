// Runs Cloudflare's rule language, as much of it as ABTestCraft's two rules use, so that tests use the rules' own
// text (cloudflare\Rules). Anything else in a rule is an error here. The language:
// https://developers.cloudflare.com/ruleset-engine/rules-language/

const TOKEN = /\s*(?:(\d+)|"((?:[^"\\]|\\.)*)"|([a-z][a-z0-9_.]*)|([()[\],]))/iy;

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
  // No match: the value as it is
  wildcard_replace: (value, pattern, to) => {
    const m = value.match(wildcard(pattern));
    return m ? to.replace(/\$\{(\d)\}/g, (_, n) => m[n] ?? '') : value;
  },
};
const COMPARE = {
  eq: (a, b) => a === b,
  contains: (a, b) => a.includes(b),
  wildcard: (a, b) => wildcard(b).test(a),
};

/** request: {method, path, query, headers: {lower-case name: [values]}} */
const FIELDS = {
  'http.request.method': r => r.method,
  'http.request.uri.path': r => r.path,
  'http.request.uri.query': r => r.query,
  'http.request.headers': r => r.headers,
  'http.cookie': r => (r.headers.cookie ?? []).join('; '),
};

/** @returns {(request: object) => boolean|string|undefined} */
export function compile(text) {
  if (text.length > 4096) throw new Error(`A rule can have 4096 characters, this one has ${text.length}`);
  const list = tokens(text);
  let i = 0;
  const is = word => list[i]?.word === word;
  const take = word => { if (!is(word)) throw new Error(`Expected ${word}, got ${JSON.stringify(list[i])}`); i++; };

  function value() {
    const t = list[i++];
    if (t?.string !== undefined) return () => t.string;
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
      read = r => inner(r)?.[key.string ?? key.number];
    }
    return read;
  }
  function comparison() {
    if (is('not')) { i++; const inner = comparison(); return r => !inner(r); }
    if (is('(')) { i++; const inner = or(); take(')'); return inner; }
    const left = value(), compare = COMPARE[list[i]?.word];
    if (!compare) return r => left(r) ?? false;
    i++;
    const right = value();
    // A header that isn't there matches nothing
    return r => { const v = left(r); return v !== undefined && compare(v, right(r)); };
  }
  function and() { const all = [comparison()]; while (is('and')) { i++; all.push(comparison()); } return r => all.every(f => f(r)); }
  function or() { const any = [and()]; while (is('or')) { i++; any.push(and()); } return r => any.some(f => f(r)); }

  // A rewrite's value is a function's result, not a condition
  const isValue = list[0]?.word === 'wildcard_replace';
  const result = isValue ? value() : or();
  if (i !== list.length) throw new Error(`Left over: ${JSON.stringify(list.slice(i, i + 5))}`);
  return result;
}

/** What Cloudflare does with the site's two rules, as `./craft abtestcraft/cloudflare/rules --json` prints them */
export function rules({ http_request_transform: rewrite, http_request_cache_settings: cache }) {
  const isRewritten = compile(rewrite.expression), query = compile(rewrite.action_parameters.uri.query.expression);
  const isCached = compile(cache.expression);
  return {
    /** The request as it goes on, and rule 2's settings if they're for it */
    apply(request) {
      const sent = rewrite.enabled && isRewritten(request) ? { ...request, query: query(request) } : request;
      return { request: sent, settings: cache.enabled && isCached(sent) ? cache.action_parameters : null };
    },
  };
}
