// Runs the plugin's consent script (ConsentService::getConsentScript) the way a page would, with a cookie jar
// and Google's dataLayer, and prints the cookies it leaves. Input (JSON on stdin):
// {script, cookies: {name: value}, before: [dataLayer entries already there], after: [entries pushed later],
//  earlyConsent: [calls to the head stub], beforeBody: [entries pushed after those calls but before the body script],
//  setConsent: [true|false calls], again: true to run it once more then, as Turbo does with the next page, later: [entries pushed before the script's timers run],
//  bannerLater: {name: value} cookies a banner sets after the page loaded, hide: true to leave the page then,
//  requests: true to print {jar, requests: [[url, posted fields]]} instead}
const vm = require('vm');
const input = JSON.parse(require('fs').readFileSync(0, 'utf8'));
const jar = Object.assign({}, input.cookies || {});
const listeners = {};
const document = {
    documentElement: { hasAttribute: () => false },
    addEventListener(name, fn) {
        (listeners[name] = listeners[name] || []).push(fn);
    },
    visibilityState: 'visible',
    prerendering: !!input.prerendering,
    get cookie() {
        return Object.entries(jar).map(([k, v]) => k + '=' + v).join('; ');
    },
    set cookie(s) {
        const parts = s.split(';');
        const eq = parts[0].indexOf('=');
        const name = parts[0].slice(0, eq).trim();
        if (parts.some((p) => /^\s*max-age=0\s*$/i.test(p))) {
            delete jar[name];
        } else {
            jar[name] = parts[0].slice(eq + 1);
        }
    },
};
const window = { dataLayer: (input.before || []).slice(), addEventListener: (name, fn) => document.addEventListener(name, fn) };
const timers = [];
const requests = [];
const fetch = (url, options) => {
    requests.push([url, options.method, options.body.fields]);
    return Promise.resolve();
};
window.fetch = fetch;
class FormData {
    constructor() {
        this.fields = {};
    }
    append(name, value) {
        this.fields[name] = value;
    }
}
if (input.queue) {
    // The <head> script, and calls made before the consent script loads
    vm.runInContext(input.queue.replace(/^\s*<script>/, '').replace(/<\/script>\s*$/, ''), vm.createContext({ window }));
    for (const v of input.earlyConsent || []) {
        window.ABTestCraft.setConsent(v);
    }
}
for (const a of input.beforeBody || []) {
    window.dataLayer.push(a);
}
const script = input.script.replace(/^\s*<script>/, '').replace(/<\/script>\s*$/, '');
const context = vm.createContext({
    window,
    document,
    fetch,
    FormData,
    setTimeout: (fn) => timers.push(fn),
    location: { protocol: 'https:', href: 'https://example.com/page' },
});
vm.runInContext(script, context);
if (input.beacon) {
    vm.runInContext(input.beacon.slice('<script>'.length, -'</script>'.length), context);
}
for (const a of input.after || []) {
    window.dataLayer.push(a);
}
for (const v of input.setConsent || []) {
    window.ABTestCraft.setConsent(v);
}
if (input.again) {
    vm.runInContext(script, context);
}
for (const a of input.later || []) {
    window.dataLayer.push(a);
}
timers.forEach((fn) => fn());
Object.assign(jar, input.bannerLater || {});
if (input.hide) {
    document.visibilityState = 'hidden';
    for (const name of ['visibilitychange', 'pagehide']) {
        (listeners[name] || []).forEach((fn) => fn());
    }
}
const result = input.checkConsent ? { consent: window.ABTestCraft.hasConsent() } : input.requests ? { jar, requests } : jar;
process.stdout.write(JSON.stringify(result));
