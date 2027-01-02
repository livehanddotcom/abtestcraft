// Runs the plugin's page scripts the way a browser does when Turbo Drive or htmx show several pages in one document:
// the queue script in <head>, the page-visit script at the end of each page's body, and the tracking script it loads.
// Input (JSON on stdin): {queue, beacon, tracking, join, tests: {path: [configurations the server answers with]}, steps}.
// Steps:
//  ["page", path, {how: "load"|"turbo"|"htmx", events: [custom events of the page's own scripts], from: the address
//    before a redirect (Turbo changes it after the page's scripts), loads: false if Turbo never says it loaded}]
//  ["inline", path, {consent: true|false}]: a tested page starts after a choice in its head
//  The page option onReply sets the current consent as the server returns a page goal; mark is what the page says on its
//    script's tag, and navigation how the browser says it was opened ({type, transferSize}).
//  The page option joins: a copy for someone new, with its script in the head: true, "without cookies" if the browser
//    refuses them, "ahead" if it's only shown after the step ["shown"], "back" if that's the page they came from,
//    "again" if the server put them in the test before, "from another test" if their browser put them in that one.
//  ["held", true|false]: whether the server's answers wait; false lets those that waited go
//  ["leave"]: the visitor leaves the page
//  ["event", name]: ABTestCraft.trackConversion(name) while the page is open
//  ["call", name]: the same, straight away after the page (before the server's answer)
//  ["popup"]: a whole page's HTML, with the script, put inside this page
//  ["old", name]: a custom event queued by a page cached before 1.10.0
//  ["blocked", true|false]: whether the browser can load the tracking script
// Prints {reports: [addresses], sentTo: [where each report went], conversions: ["handle: goal"], loads: how often the
//  tracking script was asked for, marks: [[mark, whether it's a view]], cookies: {name: value}}
const vm = require('vm');
const input = JSON.parse(require('fs').readFileSync(0, 'utf8'));
const code = (html) => html.replace(/^\s*<script[^>]*>/, '').replace(/<\/script>\s*$/, '');
const out = { reports: [], sentTo: [], conversions: [], loads: 0, analytics: [], marks: [] };

const target = () => {
    const handlers = {};
    return {
        addEventListener(type, handler, options) {
            (handlers[type] = handlers[type] || []).push([handler, !!(options && options.once)]);
        },
        removeEventListener(type, handler) {
            handlers[type] = (handlers[type] || []).filter((h) => h[0] !== handler);
        },
        fire(type, event) {
            for (const h of (handlers[type] || []).slice()) {
                if (h[1]) {
                    handlers[type] = handlers[type].filter((other) => other !== h);
                }
                h[0](Object.assign({ type }, event));
            }
        },
    };
};

let timers = [];
let now = 0;
const setTimeout_ = (fn, ms) => timers.push([now + (ms || 0), fn]);
// Let the answers arrive, and the timers due within this many milliseconds run
const wait = async (ms) => {
    for (let i = 0; i < 20; i++) {
        await new Promise((resolve) => setImmediate(resolve));
    }
    now += ms;
    const due = timers.filter((t) => t[0] <= now);
    timers = timers.filter((t) => t[0] > now);
    due.forEach((t) => t[1]());
    for (let i = 0; i < 20; i++) {
        await new Promise((resolve) => setImmediate(resolve));
    }
};

let blocked = false;
const location = { protocol: 'https:', href: '', origin: 'https://www.example.com' };
const body = {};
let mark = null;
let navigation;
const marked = {
    getAttribute: () => mark,
    removeAttribute() {
        mark = null;
    },
};
let cookies = { _abtestcraft_on: '1', _abtestcraft_first: '1' };
// The server's own: a script can neither see nor replace them
let hidden = [];
let refusesCookies = false;
let held = null;
const document = Object.assign(target(), {
    prerendering: false,
    readyState: 'complete',
    body,
    documentElement: { hasAttribute: () => false },
    querySelectorAll: () => [],
    querySelector: (selector) => (selector === 'script[data-abtc-mark]' && mark !== null ? marked : null),
    createElement: () => ({}),
    head: {
        appendChild(script) {
            out.loads++;
            setTimeout_(() => {
                if (blocked) {
                    if (script.onerror) {
                        script.onerror();
                    }
                } else {
                    vm.runInContext(input.tracking, context);
                }
            }, 0);
        },
    },
});
Object.defineProperty(document, 'cookie', {
    get: () => Object.entries(cookies).map((pair) => pair.join('=')).join('; '),
    set(line) {
        const [, name, value] = /^([^=]+)=([^;]*)/.exec(line);
        if (!refusesCookies && !hidden.includes(name)) {
            cookies[name] = value;
        }
    },
});
class FormData {
    constructor() {
        this.fields = {};
    }
    append(name, value) {
        this.fields[name] = value;
    }
}
let onReply;
const fetch = (url, options) => {
    const address = options.body.fields.url;
    out.reports.push(address);
    out.sentTo.push(url);
    if ('mark' in options.body.fields) {
        out.marks.push([options.body.fields.mark, options.body.fields.view === '1']);
    }
    const answer = { tests: input.tests[address] || [], script: '/tracking.js' };
    if (onReply !== undefined) {
        const granted = onReply;
        window.ABTestCraft.hasConsent = () => granted;
        answer.events = [{ event: 'abtestcraft_conversion' }];
    }
    const response = { json: () => Promise.resolve(answer) };
    return held ? new Promise((resolve) => held.push(() => resolve(response))) : Promise.resolve(response);
};
const crypto = { getRandomValues: (values) => values.fill(8) };
const window = Object.assign(target(), {
    fetch,
    crypto,
    performance: { getEntriesByType: () => [navigation] },
    dataLayer: { push: (data) => out.analytics.push(data.event) },
    clarity: () => out.analytics.push('clarity'),
});
const context = vm.createContext({
    window,
    document,
    location,
    fetch,
    crypto,
    FormData,
    console: { warn() {} },
    sessionStorage: { getItem: () => null, removeItem() {} },
    navigator: {
        sendBeacon(url, data) {
            out.conversions.push(data.fields.testHandle + ': ' + data.fields.conversionType);
            return true;
        },
    },
    setTimeout: setTimeout_,
});

let script = null;
const runBeacon = (parentNode) => {
    document.currentScript = { isConnected: true, parentNode, nonce: '' };
    if (parentNode === body) {
        script = document.currentScript;
    }
    vm.runInContext(code(input.beacon), context);
    document.currentScript = null;
};

(async () => {
    vm.runInContext(code(input.queue), context);
    for (const [step, value, options] of input.steps) {
        if (step === 'inline') {
            window.ABTestCraft.hasConsent = () => options.consent;
            window.ABTestCraftConfig = input.tests[value][0];
            vm.runInContext(input.tracking, context);
        } else if (step === 'page') {
            onReply = options && options.onReply;
            const { how = 'load', events = [], from = null, loads = true } = options || {};
            mark = (options && options.mark) || null;
            navigation = (options && options.navigation) || { type: 'navigate', transferSize: 5000 };
            if (how === 'turbo') {
                document.fire('turbo:before-render', {});
            } else if (how === 'htmx') {
                document.fire('htmx:beforeSwap', { target: body });
            }
            if (script) {
                script.isConnected = false;
            }
            location.href = from || value;
            const joins = options && options.joins;
            if (joins) {
                if (joins === 'again') {
                    hidden = ['_abtestcraft_1_hero', '_abtestcraft_vid'];
                } else if (joins === 'from another test') {
                    const other = { _abtestcraft_1_other: 'control.ba9876543210' };
                    cookies = Object.assign(other, { _abtestcraft_on: '1', _abtestcraft_vid: 'their-id' });
                } else if (joins !== 'back') {
                    cookies = {};
                }
                refusesCookies = joins === 'without cookies';
                document.prerendering = joins === 'ahead';
                vm.runInContext(code(input.join), context);
            }
            events.forEach((name) => window.ABTestCraft.trackConversion(name));
            runBeacon(body);
            location.href = value;
            if (how === 'turbo') {
                document.fire('turbo:render', {});
                if (loads) {
                    document.fire('turbo:load', {});
                }
            } else if (how === 'htmx') {
                document.fire('htmx:afterSwap', { target: body });
            }
        } else if (step === 'call') {
            window.ABTestCraft.trackConversion(value);
            continue;
        } else if (step === 'event') {
            window.ABTestCraft.trackConversion(value);
        } else if (step === 'popup') {
            runBeacon({});
        } else if (step === 'old') {
            (window.ABTestCraft._q = window.ABTestCraft._q || []).push(value);
            continue;
        } else if (step === 'blocked') {
            blocked = value;
        } else if (step === 'held') {
            const waiting = held || [];
            held = value ? [] : null;
            waiting.forEach((answer) => answer());
        } else if (step === 'leave') {
            window.fire('pagehide', {});
        } else if (step === 'shown') {
            document.prerendering = false;
            document.fire('prerenderingchange', {});
        }
        await wait(options && options.loads === false ? 1000 : 10);
        await wait(0);
    }
    process.stdout.write(JSON.stringify(Object.assign(out, { cookies })));
})();
