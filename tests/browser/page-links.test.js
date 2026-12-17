// node --test tests/browser/page-links.test.js
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require.resolve('../../src/web/assets/tracking/tracking.js'), 'utf8');

for (const matchType of ['exact', 'startsWith', 'contains']) {
  test('External page link without a scheme, ' + matchType, () => {
    const config = { matchType, pageUrl: 'https://partner.example/contact' };
    const goals = { page: { enabled: true, id: 42, config } };
    const sent = [];
    let click;
    vm.runInNewContext(source, {
      URL, FormData,
      document: {
        documentElement: { hasAttribute: () => false },
        addEventListener(type, handler) { if (type === 'click') click = handler; },
      },
      window: {
        location: new URL('https://shop.example/'),
        ABTestCraftConfig: { testHandle: 'shop', goals },
        addEventListener() {},
      },
      navigator: { sendBeacon(url, data) { sent.push(data.get('goalId')); return true; } },
    });
    const follow = href => click({ target: { tagName: 'A', getAttribute: () => href } });
    follow('//shop.example/contact');
    follow('//elsewhere.example/contact');
    follow('//partner.example/other?path=/contact');
    assert.deepEqual(sent, []);
    const path = { exact: '/contact/', startsWith: '/contact/form', contains: '/en/contact' };
    follow('//partner.example' + path[matchType] + '#form');
    assert.deepEqual(sent, ['42']);
    goals.page.id = 43;
    config.pageUrl = 'https://partner.example/';
    follow('//partner.example?offer');
    assert.deepEqual(sent, ['42', '43']);
  });
}
