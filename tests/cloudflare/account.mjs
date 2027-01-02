// A stand-in for an account at Cloudflare, for tests: its sign-in (OAuth with PKCE, for an app without a secret) and the
// calls to its API that adding rules to a domain needs, as its documentation describes them. proxy.mjs serves it, under
// Cloudflare's own names, and goes by the rules in it.
import { createHash, randomBytes } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { rules as read } from './rules.mjs';

/** What changing a phase's rules takes */
const PHASES = {
  http_request_transform: 'zone-transform-rules.write',
  http_request_late_transform: 'zone-transform-rules.write',
  http_request_cache_settings: 'cache-settings.write',
};
/** The page of ours it returns to: our app's only registered address */
const RETURN_PAGE = 'https://abtestcraft.com/connect/cloudflare';

const answer = (status, body = '', headers = {}) => ({ status, headers, body: Buffer.from(body) });
const json = (status, body) => answer(status, JSON.stringify(body), { 'content-type': 'application/json' });
const ok = result => json(200, { success: true, errors: [], messages: [], result });
const no = (status, code, message) => json(status, { success: false, errors: [{ code, message }], messages: [], result: null });
const page = html => answer(200, `<!doctype html><title>Cloudflare</title>${html}`, { 'content-type': 'text/html; charset=utf-8' });
const quoted = text => String(text).replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll('<', '&lt;');

/** The answer with a phase's rules. An empty ruleset has no "rules" at all. */
const ruleset = (rules, phase) => {
  const set = { id: `set-${phase}`, name: 'default', kind: 'zone', phase };
  return ok(rules[phase].length ? { ...set, rules: rules[phase] } : set);
};
/** What the API calls a domain */
const idOf = domain => `zone-${domain.replaceAll('.', '-')}`;

export class Account {
  /**
   * Its domains, each with its rules by phase. A phase that isn't there has no ruleset yet. Without any there's no
   * account at all: proxy.mjs then goes by the rules it was started with.
   */
  domains = {};
  /** How many active rules a phase has room for: 10 on the Free plan */
  most = 10;
  /** What each token may do: `zone.read` and what's in PHASES */
  tokens = {};
  /** Each change ("(trial)" if it was only tried), and what the sign-in was asked for */
  log = [];
  #codes = new Map();
  #count = 0;

  /** The rules for a host: those of its domain */
  rulesFor(host) {
    const name = host.replace(/:\d+$/, '').toLowerCase();
    return Object.entries(this.domains).find(([domain]) => `.${name}`.endsWith(`.${domain}`))?.[1] ?? {};
  }

  /** An answer to a request for Cloudflare, or for our return page. Null if it's for someone else. */
  answer({ method, url, headers }, body) {
    const { hostname, pathname, searchParams } = new URL(url, `https://${headers.host}`);
    const sent = method === 'GET' ? searchParams : new URLSearchParams(body.toString());
    switch (hostname) {
      case 'api.cloudflare.com': return this.#api(method, pathname.replace('/client/v4', ''), searchParams, headers, body);
      case 'dash.cloudflare.com': return this.#signIn(method, pathname.replace('/oauth2/', ''), sent);
      case 'abtestcraft.com': return returnPage(pathname, searchParams);
      default: return null;
    }
  }

  #api(method, path, search, headers, body) {
    const may = this.tokens[(headers.authorization ?? '').replace(/^Bearer /, '')];
    if (!may) return no(403, 9109, 'Invalid access token');
    if (path === '/zones') {
      const name = search.get('name'), isIts = this.domains[name] && may.includes('zone.read');
      return ok(isIts ? [{ id: idOf(name), name, status: 'active' }] : []);
    }
    const match = /^\/zones\/([\w-]+)\/rulesets(?:\/phases\/(\w+)\/entrypoint|\/set-(\w+)\/rules(?:\/(\w+))?)?$/.exec(path);
    const domain = Object.keys(this.domains).find(name => idOf(name) === match?.[1]);
    if (!domain) return no(404, 7003, 'Could not route to that path');
    const sent = body.length ? JSON.parse(body) : {}, [, , asked, set, id] = match;
    const phase = asked ?? set ?? sent.phase, isTrial = search.get('dry_run') === 'true';
    if (!may.includes(PHASES[phase])) return no(403, 10000, 'Authentication error');
    const its = this.domains[domain];
    if (method === 'GET') return its[phase] ? ruleset(its, phase) : no(404, 10003, 'could not find entrypoint ruleset');

    const rules = structuredClone(its);
    const problem = this.#change(rules, method, phase, set, id, sent) ?? this.#check(rules, phase);
    if (!problem && !isTrial) this.domains[domain] = rules;
    this.log.push(`${method} ${phase}${id ? ` ${id}` : ''}${isTrial ? ' (trial)' : ''}${problem ? `: ${problem.status}` : ''}`);
    return problem ?? (isTrial ? ok(null) : ruleset(rules, phase));
  }

  /** @returns {object|undefined} What's wrong with it */
  #change(rules, method, phase, set, id, { position, ...sent }) {
    const its = rules[phase], at = its?.findIndex(rule => rule.id === id) ?? -1;
    const added = rule => ({ id: `rule${++this.#count}`, version: '1', enabled: true, ...rule });
    if (!set) {
      if (its || sent.kind !== 'zone') return no(400, 20217, 'A similar configuration with rules already exists');
      rules[phase] = sent.rules.map(added);
    } else if (!its || (id && at < 0)) return no(404, 10014, 'could not find rule');
    else if (method === 'POST') its.push(added(sent));
    else if (method === 'DELETE') its.splice(at, 1);
    else {
      // (The only place it's ever asked for. Cloudflare's documentation doesn't say that it refuses this.)
      if (position?.after === '' && at === its.length - 1) {
        return no(400, 20011, "'' is not a valid value for after because the rule is already at the bottom");
      }
      its[at] = { id, version: '2', enabled: true, ...sent };
      if (position?.after === '') its.push(...its.splice(at, 1));
    }
  }

  /** @returns {object|undefined} Why Cloudflare wouldn't have a phase's rules */
  #check(rules, phase) {
    const its = rules[phase], active = its.filter(rule => rule.enabled !== false).length;
    if (active > this.most) {
      return no(400, 50001, `exceeded the maximum number of rules in the phase ${phase}: ${active} out of ${this.most}`);
    }
    try {
      read({ [phase]: its });
    } catch (e) {
      return no(400, 20127, e.message);
    }
  }

  #signIn(method, what, sent) {
    const back = more => `${sent.get('redirect_uri')}?${new URLSearchParams({ ...more, state: sent.get('state') })}`;
    if (method === 'GET' && ['auth', 'approve'].includes(what)) {
      const isRight = sent.get('response_type') === 'code' && sent.get('redirect_uri') === RETURN_PAGE && sent.get('client_id')
        && sent.get('code_challenge_method') === 'S256' && sent.get('code_challenge');
      if (!isRight) return page('<h1>This app asked for something it may not have</h1>');
      if (what === 'auth') {
        this.log.push(`asked for ${sent.get('scope')}`);
        return page(`<h1>Authorize ABTestCraft?</h1><p>It asks for ${quoted(sent.get('scope'))}, for the account of ${Object.keys(this.domains).join(' and ')}.</p>
          <p><a id="authorize" href="${quoted(`/oauth2/approve?${sent}`)}">Authorize</a>
          <a id="cancel" href="${quoted(back({ error: 'access_denied' }))}">Cancel</a></p>`);
      }
      const code = randomBytes(16).toString('hex');
      this.#codes.set(code, sent);
      return answer(302, '', { location: back({ code, scope: sent.get('scope') }) });
    }
    if (what === 'revoke') {
      this.log.push(this.tokens[sent.get('token')] ? 'given back' : 'gave back something unknown');
      delete this.tokens[sent.get('token')];
      return answer(200);
    }
    // A code works once, for whoever asked for it
    const asked = this.#codes.get(sent.get('code')), proof = createHash('sha256').update(sent.get('code_verifier') ?? '').digest('base64url');
    this.#codes.delete(sent.get('code'));
    const isTheirs = sent.get('grant_type') === 'authorization_code' && asked?.get('code_challenge') === proof
      && ['client_id', 'redirect_uri'].every(name => asked.get(name) === sent.get(name));
    if (!isTheirs) return json(400, { error: 'invalid_grant' });
    const token = `access.${randomBytes(16).toString('hex')}`;
    this.tokens[token] = asked.get('scope').split(' ');
    return json(200, { access_token: token, token_type: 'bearer', expires_in: 3599, scope: asked.get('scope') });
  }
}

/**
 * Our page (on abtestcraft.com) that asks which site it's for, and sends people on to it. Its files are in the folder
 * RETURN_PAGE says; without them, they're sent on at once.
 */
function returnPage(path, sent) {
  const folder = process.env.RETURN_PAGE, isScript = path.endsWith('/return.js');
  if (!folder) {
    const { to } = JSON.parse(Buffer.from(sent.get('state'), 'base64url').toString());
    const isRefused = sent.get('code') === null;
    return isRefused ? page('<h1>Nothing was changed</h1>') : answer(302, '', { location: `${to}${to.includes('?') ? '&' : '?'}${sent}` });
  }
  return answer(200, readFileSync(`${folder}/${isScript ? 'return.js' : 'index.html'}`), {
    'content-type': isScript ? 'text/javascript' : 'text/html; charset=utf-8',
    'content-security-policy': "default-src 'none'; style-src 'unsafe-inline'; script-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
    'x-frame-options': 'DENY', 'referrer-policy': 'no-referrer', 'cache-control': 'no-store', 'x-content-type-options': 'nosniff',
  });
}
