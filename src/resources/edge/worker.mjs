// src/protocol.ts
var BUILD = "abtc1.1";
var LIMIT = 524288;
var KID = "1";
var encoder = new TextEncoder();
var now = () => Math.floor(Date.now() / 1e3);
var encode = (bytes) => btoa(String.fromCharCode(...bytes)).replaceAll("+", "-").replaceAll("/", "_").replace(/=+$/, "");
var field = (value) => encode(encoder.encode(value));
function decode(value) {
  const bytes = Uint8Array.from(atob(value.replaceAll("-", "+").replaceAll("_", "/")), (c) => c.charCodeAt(0));
  if (bytes.length !== 32 || encode(bytes) !== value) throw Error("encoding");
  return bytes;
}
var imported;
async function signingKey(env) {
  const value = env.ABTC_EDGE_SECRET;
  if (!value || value.length !== 43) throw Error("key");
  if (imported?.value === value) return imported.key;
  const key = await crypto.subtle.importKey("raw", decode(value), { name: "HMAC", hash: "SHA-256" }, false, ["sign", "verify"]);
  imported = { value, key };
  return key;
}
async function digest(body) {
  const bytes = new Uint8Array(await crypto.subtle.digest("SHA-256", body));
  return Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join("");
}
async function sign(key, fields2) {
  return encode(new Uint8Array(await crypto.subtle.sign("HMAC", key, encoder.encode(fields2.join("\n")))));
}
async function verify(key, proof, fields2) {
  if (!proof || proof.length !== 43 || !await crypto.subtle.verify("HMAC", key, decode(proof), encoder.encode(fields2.join("\n")))) throw Error("proof");
}
function fields(site, url, purpose, at, nonce) {
  return [
    "ABTC1",
    purpose,
    KID,
    at,
    nonce,
    "GET",
    url.protocol.slice(0, -1),
    site.host,
    site.site,
    site.base,
    url.pathname + url.search,
    purpose === "copy" ? url.pathname : "-",
    BUILD
  ];
}
async function read(response) {
  if (!response.body || Number(response.headers.get("content-length")) > LIMIT) throw Error("length");
  const reader = response.body.getReader();
  const chunks = [];
  let length = 0;
  while (true) {
    const { done, value } = await reader.read();
    if (done) break;
    if ((length += value.length) > LIMIT) {
      await reader.cancel();
      throw Error("limit");
    }
    chunks.push(value);
  }
  const bytes = new Uint8Array(length);
  let offset = 0;
  for (const chunk of chunks) {
    bytes.set(chunk, offset);
    offset += chunk.length;
  }
  return bytes.buffer;
}
async function internal(site, url, key, copy) {
  const nonce = encode(crypto.getRandomValues(new Uint8Array(16)));
  const at = String(now());
  const proof = await sign(key, fields(site, url, copy ? "copy" : "map", at, nonce));
  const response = await fetch(url.href, {
    method: "GET",
    redirect: "manual",
    signal: AbortSignal.timeout(copy ? 5e3 : 1500),
    headers: {
      "X-ABTestCraft-Edge": ["1", KID, at, nonce, proof].join("."),
      "Accept": copy ? "text/html" : "application/json",
      "User-Agent": "ABTestCraft Edge/1",
      "Accept-Encoding": "identity"
    },
    // Cloudflare drops a copy before its signed 120 seconds run out, so a stored copy is never one the
    // Worker must refuse (which would send that visitor to PHP).
    ...copy ? { cf: { cacheEverything: true, cacheTtlByStatus: { "100-199": -1, "200": 115, "201-599": -1 } } } : { cache: "no-store" }
  });
  const h = response.headers;
  if (response.status !== 200 || h.has("set-cookie") || h.has("location") || h.has("content-range") || h.has("cf-mitigated") || h.has("content-disposition") || h.has("www-authenticate") || ![null, "identity"].includes(h.get("content-encoding")) || !h.get("content-type")?.toLowerCase().startsWith(copy ? "text/html" : "application/json")) throw Error("origin");
  return { body: await read(response), h, nonce };
}

// src/policy.ts
var TRANSPORT = /__abtc|__abtestcraft/i;
function reserved(url) {
  let path = url.pathname;
  for (let depth = 0; ; depth++) {
    if (TRANSPORT.test(path)) return true;
    if (!path.includes("%")) break;
    const next = path.replace(/%([0-9a-f]{2})/gi, (_, hex) => String.fromCharCode(parseInt(hex, 16)));
    if (next === path) break;
    if (depth === 8) return true;
    path = next;
  }
  for (const [k, v] of url.searchParams) {
    if (TRANSPORT.test(k) || TRANSPORT.test(v)) return true;
  }
  return false;
}
function classify(req, url) {
  const h = req.headers;
  const ua = h.get("User-Agent");
  const raw = h.get("Cookie");
  if (req.method !== "GET" || req.body || url.href.includes("?") || !/^\/[\w/-]*$/.test(url.pathname) || !raw || raw.length > 8192 || !raw.includes("_abtestcraft_vk=") || !ua || /bot|crawl|spider|monitor/i.test(ua) || h.get("Sec-Fetch-Mode") !== "navigate" || h.get("Sec-Fetch-Dest") !== "document" || !h.get("Accept")?.includes("text/html") || h.get("Accept")?.includes("turbo-stream")) return;
  for (const [name] of h) {
    if (/^(hx-|turbo-|if-|x-abtestcraft-|purpose$|sec-purpose$|x-(sec-)?purpose$|x-moz$|range$|authorization$|x-requested-with$)/i.test(name)) return;
  }
  const cookies = /* @__PURE__ */ new Map();
  const aliases = /* @__PURE__ */ new Set();
  for (const part of raw.split(";")) {
    const pair = part.trimStart();
    const index = pair.indexOf("=");
    const name = pair.slice(0, index);
    const alias = name.replaceAll(".", "_");
    if (index < 1 || !/^[\w.-]+$/.test(name) || aliases.has(alias) || /_identity$/.test(alias) || alias === "_abtestcraft_form" || name === "CraftSessionId") return;
    aliases.add(alias);
    cookies.set(name, pair.slice(index + 1));
  }
  if (cookies.get("_abtestcraft_on") !== "1" || cookies.get("_abtestcraft_consent") === "0" || !/^[\da-f]{8}(-[\da-f]{4}){3}-[\da-f]{12}$/i.test(cookies.get("_abtestcraft_vid") ?? "")) return;
  return { ua, cookies, aliases };
}
async function select(map, path, input, key) {
  const { ua, cookies, aliases } = input;
  const id = map.paths[path];
  const grant = cookies.get("_abtestcraft_vk");
  if (!id || !grant || grant.length > 2048 || [map.cookies.session, map.cookies.identity].some((n) => aliases.has(n.replaceAll(".", "_")))) throw Error("session");
  const parts = grant.split(".");
  const proof = parts.pop();
  const [v, kid, site, expiry, ...items] = parts;
  const exp = Number(expiry);
  if (v !== "1" || kid !== map.kid || site !== map.site || !/^\d{10}$/.test(expiry) || exp <= now() || exp > now() + map.cookies.minutes * 60 || !items.length || items.length > 32) throw Error("grant");
  const fields2 = [parts.join("."), map.host, map.base, map.build, map.policy, cookies.get("_abtestcraft_vid"), ua];
  for (const name of map.cookies.consent) fields2.push(name, cookies.has(name) ? "1" + cookies.get(name) : "0");
  await verify(key, proof, ["ABTC1/grant", ...fields2.map(field)]);
  let previous = 0;
  let label = "";
  for (const item of items) {
    const match = /^([1-9]\d*)-(control|variant[23]?)-([0-9a-f]{12})$/.exec(item);
    if (!match) throw Error("item");
    const [, tid, variant, code] = match;
    const test = map.tests[tid];
    if (Number(tid) <= previous || !test || !test.labels.includes(variant) || test.code !== code || cookies.get(test.cookie) !== variant + "." + code) throw Error("assignment");
    previous = Number(tid);
    if (tid === id) label = variant;
  }
  if (!label) throw Error("owner");
  return { id, label, exp };
}

// src/map.ts
function validate(data, route) {
  const c = data.cookies;
  if (data.protocol !== 1 || data.build !== BUILD || data.kid !== KID || data.site !== route.site || data.host !== route.host || data.base !== route.base || data.action !== route.action || data.cp !== route.cp || data.plugin !== route.plugin || !Number.isInteger(data.issued) || data.validUntil !== data.issued + 60 || data.issued > now() || data.validUntil <= now() || !/^[a-f0-9]{64}$/.test(data.policy) || !c.session || !c.identity || !Array.isArray(c.consent) || !Number.isInteger(c.days) || c.days < 1 || c.days > 365 || !Number.isInteger(c.minutes) || c.minutes < 1 || c.minutes > 120 || Object.keys(data.paths).length > 2e3 || Object.keys(data.tests).length > 2e3) throw Error("map");
  for (const [id, owner] of Object.entries(data.tests)) {
    if (!/^[1-9]\d*$/.test(id) || !/^[0-9a-f]{12}$/.test(owner.code) || !/^[0-9a-f]{32}$/.test(owner.g) || !/^[0-9a-f]+$/.test(owner.updated) || !owner.cookie.startsWith("_abtestcraft_" + data.site + "_") || !/^[\w-]+$/.test(owner.cookie) || !Array.isArray(owner.labels) || !owner.labels.length || owner.labels.some((l) => !/^(control|variant[23]?)$/.test(l))) throw Error("owner");
  }
  for (const [path, id] of Object.entries(data.paths)) {
    if (!path.startsWith(route.base) || !/^\/[a-zA-Z0-9_/-]*$/.test(path) || !Object.hasOwn(data.tests, id)) throw Error("path");
  }
  return data;
}
var EARLY = 2;
var STORE_EARLY = 5;
async function accept(body, nonce, proof, route, key, started) {
  if (body.byteLength > LIMIT) throw Error("size");
  await verify(key, proof, ["ABTC1/map-result", nonce, route.host, route.site, route.base, BUILD, KID, await digest(body)]);
  const map = validate(JSON.parse(new TextDecoder("utf-8", { fatal: true }).decode(body)), route);
  map.validUntil = Math.min(map.validUntil, started + 60);
  return map;
}
var parsed = /* @__PURE__ */ new Map();
async function getMap(origin, route, key, fresh = false) {
  const started = now();
  const address = origin + route.base + "__abtestcraft-map/" + BUILD + "/" + route.site + "/" + KID;
  const current = parsed.get(address);
  if (!fresh && current?.key === key && current.map.issued <= started && current.map.validUntil > started + EARLY) {
    return current.map;
  }
  const cache = caches.default;
  const cached = fresh ? void 0 : await cache.match(address);
  if (cached && Number(cached.headers.get("Content-Length")) <= LIMIT) {
    try {
      const map2 = await accept(
        await cached.arrayBuffer(),
        cached.headers.get("X-Nonce") ?? "",
        cached.headers.get("X-Proof"),
        route,
        key,
        started
      );
      if (map2.validUntil > now() + EARLY) {
        parsed.set(address, { key, map: map2 });
        return map2;
      }
    } catch {
    }
  }
  const result = await internal(route, new URL(route.action + "abtestcraft/edge/map", origin), key, false);
  const proof = result.h.get("X-ABTestCraft-Proof");
  const map = await accept(result.body, result.nonce, proof, route, key, started);
  await cache.put(address, new Response(result.body, { headers: {
    "Cache-Control": "public, max-age=" + Math.max(0, map.validUntil - now() - STORE_EARLY),
    "X-Nonce": result.nonce,
    "X-Proof": proof
  } }));
  parsed.set(address, { key, map });
  return map;
}

// src/delivery.ts
function privateResponse(body, init = {}) {
  const response = new Response(body, init);
  const value = /no-store/i.test(response.headers.get("Cache-Control") ?? "") ? "private, no-cache, no-store" : "private, no-cache";
  for (const name of ["Cache-Control", "CDN-Cache-Control", "Cloudflare-CDN-Cache-Control"]) {
    response.headers.set(name, value);
  }
  response.headers.delete("Surrogate-Control");
  return response;
}
async function fetchCopy(map, url, id, label, key) {
  const t = map.tests[id];
  const wire = url.pathname + "?__abtc=__abtestcraft-" + [id, label, t.code, "g" + t.g, t.updated].join("-");
  const { body, h } = await internal(map, new URL(url.origin + wire), key, true);
  const minted = h.get("X-ABTestCraft-Minted") ?? "";
  if (!/^\d{10}$/.test(minted) || /cookie|authorization|\*/i.test(h.get("vary") ?? "") || /nonce-/i.test(h.get("content-security-policy") ?? "")) throw Error("headers");
  await verify(key, h.get("X-ABTestCraft-Proof"), [
    "ABTC1/copy-result",
    KID,
    map.host,
    map.site,
    map.base,
    BUILD,
    url.pathname,
    wire,
    minted,
    "120",
    await digest(body)
  ]);
  if (Number(minted) > now() || now() >= Number(minted) + 120 || now() >= map.validUntil || now() < map.issued) {
    throw Error("expired");
  }
  const headers = new Headers();
  for (const [name, value] of h) {
    if (/^(content-type|content-language|content-security-policy(-report-only)?|x-(robots-tag|content-type-options|frame-options)|referrer-policy|permissions-policy|strict-transport-security|cross-origin-(opener|resource|embedder)-policy)$/i.test(name)) {
      headers.append(name, value);
    }
  }
  const response = privateResponse(body, { headers });
  if (map.dev) {
    const hit = h.get("cf-cache-status") === "HIT";
    response.headers.set("X-ABTestCraft-Edge-Status", hit ? "hit" : "fill");
    response.headers.set("X-ABTestCraft-Edge-Reason", hit ? "stored" : "origin");
  }
  return response;
}
function renew(response, map, id, cookies) {
  const age = map.cookies.days * 86400;
  const expires = new Date((now() + age) * 1e3).toUTCString();
  for (const name of [map.tests[id].cookie, "_abtestcraft_vid", "_abtestcraft_on"]) {
    const scope = name === "_abtestcraft_on" ? "" : "; HttpOnly";
    response.headers.append("Set-Cookie", name + "=" + cookies.get(name) + "; Max-Age=" + age + "; Expires=" + expires + "; Path=/" + scope + "; SameSite=Lax; Secure");
  }
  return response;
}

// src/check.ts
async function check(request, site, env) {
  try {
    const url = new URL(request.url);
    const key = await signingKey(env);
    const match = /^1\.1\.(\d{10})\.([\w-]{22})\.([\w-]{43})$/.exec(request.headers.get("X-ABTestCraft-Edge") ?? "");
    if (!match || request.method !== "GET" || url.search || request.headers.has("cookie") || Math.abs(Number(match[1]) - now()) > 300) throw Error("challenge");
    await verify(key, match[3], fields(site, url, "check", match[1], match[2]));
    const deadline = now() + 8;
    const tried = [];
    const map = await getMap(url.origin, site, key, true);
    let status = "no-pair";
    for (const [path, id] of Object.entries(map.paths)) {
      const labels = map.tests[id].labels;
      if (labels.length < 2) continue;
      if (now() >= deadline) {
        status = "incomplete";
        break;
      }
      const page = new URL(url.origin + path);
      tried.push(path);
      if (status === "no-pair") status = "fill-failed";
      try {
        await fetchCopy(map, page, id, labels[0], key);
        if (now() >= deadline) {
          status = "incomplete";
          break;
        }
        status = "second-failed";
        await fetchCopy(map, page, id, labels[1], key);
        status = "verified";
        break;
      } catch {
      }
    }
    if (map.truncated && status !== "verified") status = "incomplete";
    const body = JSON.stringify({
      build: BUILD,
      kid: KID,
      site: site.site,
      status,
      tried,
      age: now() - map.issued,
      bytes: new TextEncoder().encode(JSON.stringify(map)).length,
      count: Object.keys(map.paths).length
    });
    const proof = await sign(key, [
      "ABTC1/check-result",
      match[2],
      site.host,
      site.site,
      site.base,
      BUILD,
      KID,
      await digest(new TextEncoder().encode(body).buffer)
    ]);
    const response = privateResponse(body, { headers: { "Content-Type": "application/json", "X-ABTestCraft-Proof": proof } });
    response.headers.set("Cache-Control", "private, no-cache, no-store");
    return response;
  } catch {
    return privateResponse(null, { status: 404 });
  }
}

// src/index.ts
var routes = __ABTC_ROUTES__.slice().sort((a, b) => b.base.length - a.base.length);
async function pass(request, debug = false) {
  const headers = new Headers(request.headers);
  for (const name of [...headers.keys()]) if (/^x-abtestcraft-/i.test(name)) headers.delete(name);
  const page = request.headers.get("Sec-Fetch-Dest") === "document" || /text\/html/i.test(request.headers.get("Accept") ?? "");
  const upstream = await fetch(new Request(request, { headers, redirect: "manual" }), page ? { cache: "no-store" } : {});
  const html = page || /^\s*text\/html/i.test(upstream.headers.get("Content-Type") ?? "");
  const marked = upstream.headers.has("X-ABTestCraft-Proof") || upstream.headers.has("X-ABTestCraft-Minted");
  if (!html && !marked && !debug) return upstream;
  const response = html ? privateResponse(upstream.body, upstream) : new Response(upstream.body, upstream);
  for (const name of ["X-ABTestCraft-Proof", "X-ABTestCraft-Minted"]) response.headers.delete(name);
  if (debug) {
    response.headers.set("X-ABTestCraft-Edge-Status", "pass");
    response.headers.set("X-ABTestCraft-Edge-Reason", "policy");
  }
  return response;
}
var index_default = {
  async fetch(request, env, ctx) {
    const url = new URL(request.url);
    const route = routes.find((r) => r.host === url.host && url.pathname.startsWith(r.base));
    if (route && url.pathname === route.base + "_abtc-edge-check") return check(request, route, env);
    if (reserved(url)) return privateResponse(null, { status: 404 });
    if (!route || url.protocol !== "https:" && url.hostname !== "127.0.0.1" || url.pathname.startsWith(route.cp) || url.pathname.startsWith(route.action)) return pass(request);
    let debug = false;
    try {
      const input = classify(request, url);
      if (input) {
        ctx.passThroughOnException();
        const key = await signingKey(env);
        const map = await getMap(url.origin, route, key);
        debug = map.dev === true;
        const { id, label, exp } = await select(map, url.pathname, input, key);
        const response = await fetchCopy(map, url, id, label, key);
        if (now() < exp) return renew(response, map, id, input.cookies);
      }
    } catch {
    }
    return pass(request, debug);
  }
};
export {
  index_default as default
};
