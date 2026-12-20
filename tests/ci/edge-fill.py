"""Inside the disposable FPM clone only. Probe Twig prints the request URL and params."""
import base64
import hashlib
import hmac
import http.client
import os
from pathlib import Path
import secrets
import subprocess
import time

assert Path.cwd() == Path('/tmp/abtc-l2/site') and os.environ['CRAFT_DB_DATABASE'] == 'abtc_l2_local'
host = '127.0.0.1:8951'
secret = base64.urlsafe_b64decode(os.environ['ABTESTCRAFT_EDGE_SECRET'] + '=')
storage = Path('web/cache/blitz/127.0.0.18951/campaign')


def fixture(name):
    return subprocess.check_output(['php', '../fixture.php', name])


def sign(path):
    nonce = secrets.token_urlsafe(16)
    at = str(int(time.time()))
    data = '\n'.join(['ABTC1', 'copy', '1', at, nonce, 'GET', 'http', host, '1', '/', path, '/campaign', 'abtc1.1'])
    mac = base64.urlsafe_b64encode(hmac.digest(secret, data.encode(), hashlib.sha256)).decode().rstrip('=')
    return '.'.join(['1', '1', at, nonce, mac])


def request(segment='', reject=False, leak=False, signed=True):
    path = '/campaign' + ('?__abtc=' + segment if segment else '')
    headers = {'Host': host, 'User-Agent': 'Mozilla/5.0 Chrome/126.0', 'Accept': 'text/html'}
    if segment and signed:
        headers['X-ABTestCraft-Edge'] = sign(path)
    if leak:
        headers['X-Leak'] = 'yes'
    conn = http.client.HTTPConnection('127.0.0.1', 8952, timeout=15)
    conn.request('GET', path, headers=headers)
    response = conn.getresponse()
    body = response.read()
    conn.close()
    state = response.getheader('X-ABTestCraft-Cache')
    why = response.getheader('X-ABTestCraft-Cache-Reason')
    assert response.status == (404 if reject else 200), (response.status, state, why, len(body))
    assert 'private' in response.getheader('Cache-Control', '')
    assert b'__abtc' not in body.lower()
    if segment:
        assert not response.getheader('Set-Cookie')
    if reject:
        assert not body
    else:
        assert b'/campaign|http://127.0.0.1:8951/campaign||||' in body
    if segment and not reject:
        assert body.count(b'data-abtc-edge="1"') == 1
        minted = response.getheader('X-ABTestCraft-Minted')
        fields = ['ABTC1/copy-result', '1', host, '1', '/', 'abtc1.1', '/campaign', path,
                  minted, '120', hashlib.sha256(body).hexdigest()]
        signature = hmac.digest(secret, '\n'.join(fields).encode(), hashlib.sha256)
        assert response.getheader('X-ABTestCraft-Proof') == base64.urlsafe_b64encode(signature).decode().rstrip('=')
        body = body.replace(b' data-abtc-edge="1"', b'')
    else:
        assert b'data-abtc-edge="1"' not in body and not response.getheader('X-ABTestCraft-Proof')
    return state, body


for mode in range(3):
    Path('../mode').write_text(str(mode))
    for label in ['control', 'variant']:
        fixture(label)
        state, plain = request()
        assert state == 'miss', state
        files = [p for p in storage.glob('__abtestcraft-1-' + label + '-*/index.html') if p.read_bytes() == plain]
        assert len(files) == 1, len(files)
        copy = files[0]
        key = copy.parent.name
        before = fixture('stats')
        copy.unlink()
        request(key, reject=True, leak=True)
        assert not copy.exists()
        request(key, reject=True, signed=False)
        request(key + '0', reject=True)
        for expected in ['miss', 'hit']:
            state, body = request(key)
            assert state == expected, state
            assert body == plain == copy.read_bytes()
        assert fixture('stats') == before
        assert not (storage / 'index.html').exists()
        print('mode', mode, label, 'plain = cold = warm, no writes to counts, leaked/unsigned/stale refused')
fixture('reset')
