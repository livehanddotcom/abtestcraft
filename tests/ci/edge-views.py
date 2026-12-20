"""Run only in the isolated clone with a freshly assigned visitor."""
import http.client
import json
from pathlib import Path
import runpy
import subprocess
import urllib.parse

grant = runpy.run_path(str(Path(__file__).with_name('edge-grant.py')))
jar = grant['jar']
host = grant['host']


def stats():
    return json.loads(subprocess.check_output(['php', '../fixture.php', 'stats']))


def post(path, cookies, marked=True):
    form = {'url': path}
    if marked:
        form['edgeView'] = '1'
    conn = http.client.HTTPConnection('127.0.0.1', 8952)
    conn.request('POST', '/actions/abtestcraft/track/page', urllib.parse.urlencode(form), {
        'Content-Type': 'application/x-www-form-urlencoded', 'User-Agent': grant['agent'],
        'Host': host, 'Cookie': '; '.join(k + '=' + v for k, v in cookies.items()),
    })
    response = conn.getresponse()
    body = response.read()
    conn.close()
    assert response.status == 200 and not response.getheader('Set-Cookie')
    return json.loads(body)


url = 'http://' + host + '/campaign'
before = stats()
post(url, jar, False)
post(url, {})
post('http://other.test/campaign', jar)
post(url + '?abtestcraft=control', jar)
cookie = grant['protocol']['fetch']()['tests']['1']['cookie']
post(url, {**jar, cookie: 'control.000000000000'})
assert stats() == before
assert post(url, jar)['success']
before[jar[cookie].split('.')[0]]['impressions'] += 1
assert stats() == before
print('only marked view with valid persisted membership incremented one impression')
