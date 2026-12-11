// Runs the plugin's consent script (ConsentService::getConsentScript) the way a page would, with a cookie jar
// and Google's dataLayer, and prints the cookies it leaves. Input (JSON on stdin):
// {script, cookies: {name: value}, before: [dataLayer entries already there], after: [entries pushed later],
//  setConsent: [true|false calls]}
const vm = require('vm');
const input = JSON.parse(require('fs').readFileSync(0, 'utf8'));
const jar = Object.assign({}, input.cookies || {});
const document = {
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
const window = { dataLayer: (input.before || []).slice() };
if (input.queue) {
    // The <head> script, and calls made before the consent script loads
    vm.runInContext(input.queue.replace(/^\s*<script>/, '').replace(/<\/script>\s*$/, ''), vm.createContext({ window }));
    for (const v of input.earlyConsent || []) {
        window.ABTestCraft.setConsent(v);
    }
}
vm.runInContext(
    input.script.replace(/^\s*<script>/, '').replace(/<\/script>\s*$/, ''),
    vm.createContext({ window, document, location: { protocol: 'https:' } }),
);
for (const a of input.after || []) {
    window.dataLayer.push(a);
}
for (const v of input.setConsent || []) {
    window.ABTestCraft.setConsent(v);
}
process.stdout.write(JSON.stringify(jar));
