"""Independent verifier for grants issued by the clone, including a warm hit."""
from http.cookies import SimpleCookie
from runpy import run_path
from pathlib import Path
import base64
import http.client

protocol = run_path(str(Path(__file__).with_name('edge-map.py')))
host = protocol['host']
agent = 'Mozilla/5.0 Chrome/126.0'
jar = {'CookieConsent': 'example%2Cbanner'}


def visit(path='/campaign', **extra):
    conn = http.client.HTTPConnection('127.0.0.1', 8952)
    headers = {'Host': host, 'User-Agent': agent, 'Sec-Fetch-Mode': 'navigate', 'Sec-Fetch-Dest': 'document',
               'Accept': 'text/html', 'Cookie': '; '.join(k + '=' + v for k, v in jar.items()), **extra}
    conn.request('GET', path, headers=headers)
    response = conn.getresponse()
    response.read()
    conn.close()
    assert 'private' in response.getheader('Cache-Control', '')
    issued = None
    for line in response.headers.get_all('Set-Cookie', []):
        for name, cookie in SimpleCookie(line).items():
            jar[name] = cookie.value
            if name == '_abtestcraft_vk':
                assert cookie['httponly'] and cookie['samesite'] == 'Lax' and cookie['path'] == '/'
                assert not cookie['domain'] and 1798 <= int(cookie['max-age']) <= 1800
                issued = cookie.value
    return issued, response.getheader('X-ABTestCraft-Cache')


def encode(value):
    return base64.urlsafe_b64encode(value.encode()).decode().rstrip('=')


for attempt in range(2):
    grant, state = visit()
    assert grant and (attempt == 0 or state == 'hit'), state
    prefix, proof = grant.rsplit('.', 1)
    meta = protocol['fetch']()
    fields = [prefix, host, '/', meta['build'], meta['policy'], jar['_abtestcraft_vid'], agent]
    for name in meta['cookies']['consent']:
        fields.extend([name, '1' + jar[name] if name in jar else '0'])
    assert proof == protocol['mac'](['ABTC1/grant', *map(encode, fields)])
    assert prefix.endswith('1-' + jar[meta['tests']['1']['cookie']].replace('.', '-'))
assert visit('/campaign?utm_source=example')[0] is None
assert visit(**{'Sec-Fetch-Mode': 'cors'})[0] is None
print('grant, raw consent, membership, warm renewal, scope, query and partial bypass passed')
