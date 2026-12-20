"""Stdio adapter for a disposable phase-0 site. No TCP listener outside the clone."""
from concurrent.futures import ThreadPoolExecutor
import base64
import http.client
import json
import os
from pathlib import Path
import subprocess
import sys

root = Path('/tmp/abtc-l2')
site = Path.cwd()
assert site in (root / 'site', root / 'mysql')
mysql = site.name == 'mysql'
if mysql:
    assert 'dbname=abtc_l2_mysql' in os.environ['CRAFT_DB_DSN']
else:
    assert os.environ['CRAFT_DB_DATABASE'] == 'abtc_l2_local'
host = '127.0.0.1:' + ('8953' if mysql else '8951')
port = 8954 if mysql else 8952
fixture = root / ('fixture-mysql.php' if mysql else 'fixture.php')


def cli(verb):
    assert verb in ('control', 'variant', 'stats', 'reset', 'clear', 'disabled', 'end',
                    'breakdown', 'goals', 'remove-goals', 'target')
    result = subprocess.run(['php', str(fixture), verb], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
    assert result.returncode == 0, verb
    return json.loads(result.stdout) if verb in ('stats', 'breakdown') else True


def fetch(req):
    assert req['path'].startswith('/') and req['method'] in ('GET', 'POST', 'HEAD')
    conn = http.client.HTTPConnection('127.0.0.1', port if not req.get('rewrite') else port - 1, timeout=30)
    headers = {k: v for k, v in req['headers'] if k.lower() not in ('host', 'content-length', 'accept-encoding')}
    headers['Host'] = host
    conn.request(req['method'], req['path'], body=base64.b64decode(req['body']), headers=headers)
    response = conn.getresponse()
    result = dict(status=response.status, headers=response.getheaders(),
                  body=base64.b64encode(response.read()).decode())
    conn.close()
    return result


def handle(cmd):
    if 'method' in cmd:
        return fetch(cmd)
    if 'layer' in cmd:
        for flag in ('version', 'edge'):
            (site / ('../' + flag)).unlink(missing_ok=True)
        if cmd['layer'] >= 1:
            (root / 'version').touch()
        if cmd['layer'] == 2:
            (root / 'edge').touch()
        if cmd.get('consent'):
            (root / 'consent').touch()
        else:
            (root / 'consent').unlink(missing_ok=True)
        cli('clear')
        return True
    return cli(cmd['fixture'])


def main():
    # The test process supplies a random ephemeral key on stdin. Never echo it.
    secret = sys.stdin.readline().strip()
    assert len(secret) == 43
    os.environ['ABTESTCRAFT_EDGE_SECRET'] = secret
    # Reuse the layer 1 fixture with the clone's exact engine and database guards.
    template = Path(__file__).with_name('version-cache-fixture.php').read_text()
    replacement = 'abtc_l2_mysql' if mysql else 'abtc_l2_local'
    template = template.replace('/tmp/abtc-l1/', str(root) + '/')
    template = template.replace('abtc_l1_[a-z]+', replacement).replace('127.0.0.1:8941', host)
    if mysql:
        template = template.replace("'pgsql'", "'mysql'")
    fixture.write_text(template)
    conf = Path('config/abtestcraft.php')
    previous = conf.read_bytes() if conf.exists() else None
    conf.write_text("<?php return ['versionCache'=>is_file('/tmp/abtc-l2/version'),"
                    "'edgeMode'=>is_file('/tmp/abtc-l2/edge'),"
                    "'requireConsent'=>is_file('/tmp/abtc-l2/consent')];")
    processes = []
    try:
        for args in [['php-fpm8.4', '-F', '-y', str(root / 'fpm/fpm.conf')],
                     ['nginx', '-p', str(root / 'fpm'), '-c', str(root / ('fpm/nginx-mysql.conf' if mysql else 'fpm/nginx.conf')), '-g', 'daemon off;']]:
            processes.append(subprocess.Popen(args, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                                              stderr=subprocess.DEVNULL))
        import time
        time.sleep(1)
        assert all(p.poll() is None for p in processes)
        code = ('require "bootstrap.php"; $app=require CRAFT_VENDOR_PATH."/craftcms/cms/bootstrap/console.php";'
                'echo json_encode(livehand\\abtestcraft\\edge\\EdgeBundle::routes());')
        routes = json.loads(subprocess.check_output(['php', '-r', code], stderr=subprocess.DEVNULL))
        assert routes[0]['host'] == host
        print(json.dumps(routes), flush=True)
        # The load driver sends bounded batches. Return results in request order.
        with ThreadPoolExecutor(max_workers=3) as pool:
            for line in sys.stdin:
                cmd = json.loads(line)
                if isinstance(cmd, list):
                    assert len(cmd) <= 3 and all(item['method'] == 'GET' for item in cmd)
                    result = list(pool.map(handle, cmd))
                else:
                    result = handle(cmd)
                print(json.dumps(result), flush=True)
    finally:
        for proc in reversed(processes):
            proc.terminate()
            proc.wait(timeout=15)
        for flag in ('edge', 'version', 'consent'):
            (root / flag).unlink(missing_ok=True)
        if previous is None:
            conf.unlink(missing_ok=True)
        else:
            conf.write_bytes(previous)


if __name__ == '__main__':
    main()
