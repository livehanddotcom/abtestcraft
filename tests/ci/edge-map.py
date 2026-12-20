"""Real signed map checks in the isolated FPM clone."""
import base64
import hashlib
import hmac
import http.client
import json
import os
from pathlib import Path
import secrets
import subprocess
import time

assert Path.cwd() == Path('/tmp/abtc-l2/site') and os.environ['CRAFT_DB_DATABASE'] == 'abtc_l2_local'
host = '127.0.0.1:8951'
secret = base64.urlsafe_b64decode(os.environ['ABTESTCRAFT_EDGE_SECRET'] + '=')
path = '/actions/abtestcraft/edge/map'


def mac(fields):
    digest = hmac.digest(secret, '\n'.join(fields).encode(), hashlib.sha256)
    return base64.urlsafe_b64encode(digest).decode().rstrip('=')


def fetch(skew=0, purpose='map', ok=True):
    at = str(int(time.time()) + skew)
    nonce = secrets.token_urlsafe(16)
    proof = mac(['ABTC1', purpose, '1', at, nonce, 'GET', 'http', host, '1', '/', path, '-', 'abtc1.1'])
    conn = http.client.HTTPConnection('127.0.0.1', 8952, timeout=60)
    conn.request('GET', path, headers={'Host': host, 'X-ABTestCraft-Edge': f'1.1.{at}.{nonce}.{proof}'})
    response = conn.getresponse()
    data = response.read()
    conn.close()
    assert response.status == (200 if ok else 404), (response.status, len(data))
    assert not response.getheader('Set-Cookie') and 'no-store' in response.getheader('Cache-Control', '')
    if not ok:
        assert not data
        return
    assert response.getheader('X-ABTestCraft-Proof') == mac(['ABTC1/map-result', nonce, host, '1', '/',
                                                          'abtc1.1', '1', hashlib.sha256(data).hexdigest()])
    result = json.loads(data)
    assert len(data) <= 524288 and result['validUntil'] - result['issued'] == 60
    return result


if __name__ == '__main__':
    fetch(-301, ok=False)
    fetch(purpose='copy', ok=False)
    first = fetch()
    assert first['paths']['/campaign'] == '1'
    assert first['tests']['1']['labels'] == ['control', 'variant']
    assert fetch()['paths'] == first['paths']
    try:
        for change in ['disabled', 'end']:
            subprocess.check_call(['php', '../fixture.php', change])
            other = fetch()
            if change == 'disabled':
                assert other['tests']['1']['labels'] == ['control']
                assert other['tests']['1']['g'] != first['tests']['1']['g']
            else:
                assert '/campaign' not in other['paths']
    finally:
        subprocess.check_call(['php', '../fixture.php', 'reset'])
    print('signed map, wrong purpose, expiry, warm, switch off, end and generation passed')
