"""HTTP assertions for a local phase 0 site copy. Refuse redirects and external hosts."""
from http.client import HTTPConnection
from http.cookies import SimpleCookie
import re
import sys
import subprocess
import json
from pathlib import Path


def view(path, jar, port=8942, ua="Mozilla/5.0 AppleWebKit/537.36 Chrome/126.0", headers=None, method="GET", body=None):
    connection = HTTPConnection("127.0.0.1", port, timeout=20)
    connection.request(method, path, body=body, headers={
        "Content-Type": "application/x-www-form-urlencoded",
        "Host": "127.0.0.1:8941", "User-Agent": ua,
        "Cookie": "; ".join(f"{key}={value}" for key, value in jar.items()), **(headers or {}),
    })
    response = connection.getresponse()
    body = response.read().decode()
    connection.close()
    names = []
    for line in response.headers.get_all("Set-Cookie", []):
        for key, cookie in SimpleCookie(line).items():
            names.append(key)
            if cookie.value and cookie["max-age"] != "0":
                jar[key] = cookie.value
            else:
                jar.pop(key, None)
    return response, body, names


def private(response):
    control = response.getheader("Cache-Control", "")
    assert "private" in control and "no-cache" in control and "public" not in control, control


def baseline():
    jar = {}
    versions = []
    for _ in range(2):
        response, body, names = view("/campaign", jar)
        assert response.status == 200, response.status
        private(response)
        assert not response.getheader("X-ABTestCraft-Cache")
        assert names.count("_abtestcraft_vid") == names.count("_abtestcraft_on") == 1, names
        versions.append(re.search(r'"variant":"(\w+)"', body)[1])
    assert versions[0] == versions[1]
    bot, body, names = view("/campaign", {}, ua="Googlebot")
    private(bot)
    assert bot.status == 200 and "window.ABTestCraftConfig =" not in body
    assert "_abtestcraft_vid" not in names
    print("Off baseline passed")




def fixture(action):
    return subprocess.check_output(
        ["php", str(Path(__file__).with_name("version-cache-fixture.php")), action], text=True
    ).strip()


def replay(enabled):
    consent = "_abtestcraft_consent"
    visitor = "_abtestcraft_vid"
    trace = []
    hits = 0

    def show(jar, version, path="/campaign", **options):
        nonlocal hits
        response, html, names = view(path, jar, **options)
        assert response.status == 200, (path, response.status)
        private(response)
        assert "__abtestcraft-" not in html
        state = response.getheader("X-ABTestCraft-Cache")
        if not enabled:
            assert state is None
        hits += state == "hit"
        config = re.search(r'window\.ABTestCraftConfig = (.*?);</script>', html)
        marker = json.loads(config[1])["variant"] if config else None
        assert marker == version, (path, version, marker)
        title = re.search(r'<h1>([^<]*)</h1>', html)[1]
        assert title == ("Spring campaign B" if version == "variant" else "Spring campaign"), title
        trace.append((marker, title, sorted(k for k in names if k.startswith('_abtestcraft_'))))
        return state

    before = json.loads(fixture("stats"))
    returning = {}
    for variant in ["control", "variant"]:
        fixture(variant)
        jar = {consent: "1"}
        first = show(jar, variant)
        repeat = show(jar, variant)
        if enabled:
            assert first == "miss" and repeat == "hit", (first, repeat)
        returning[variant] = jar.copy()
        for _ in range(2):
            r, result, _ = view("/actions/abtestcraft/track/convert", jar, method="POST",
                                body="testHandle=campaignLayout&conversionType=phone")
            assert r.status == 200 and json.loads(result)["success"]
        show({consent: "1"}, variant)
        show({}, None, ua="Googlebot")
        show({}, None)
        show({consent: "0"}, None)
        jar.pop(visitor)
        show(jar, variant)
        assert visitor in jar
        jar[consent] = "0"
        show(jar, None)
        assert visitor not in jar
        show({consent: "1", "_abtestcraft_form": "1"}, None)
        show(returning[variant], variant, headers={"Turbo-Frame": "sample"})
        show(returning[variant], variant, headers={"Turbo-Frame": "sample", "X-Sec-Purpose": "prefetch"})
        show(returning[variant], variant, path="/campaign?abtestcraft=control")
        show({}, None, path="/campaign?abtestcraft-preview=invalid")
        for opts in [{"method": "HEAD"}, {"headers": {"Purpose": "prefetch"}}]:
            r, _, names = view("/campaign", {consent: "1"}, **opts)
            assert visitor not in names
            trace.append(r.status)
        r, _, names = view("/campaign", {consent: "1"}, method="POST", body="x=1")
        assert visitor not in names
        trace.append(r.status)

    fixture("target")
    show({consent: "1"}, None)
    show({consent: "1"}, "variant", headers={"Sec-CH-UA-Mobile": "?1"})
    show(returning["control"], "control")
    fixture("disabled")
    show(returning["variant"], None)
    show(returning["control"], "control")
    fixture("end")
    assert fixture("copies") == "0"
    r, body, names = view("/campaign", returning["variant"])
    assert r.status == 200 and "window.ABTestCraftConfig =" not in body and visitor not in names
    after = json.loads(fixture("stats"))
    totals = {key: {field: value - before[key][field] for field, value in row.items()}
              for key, row in after.items()}
    for row in totals.values():
        assert row["visitors"] == row["rows"] > 0 and row["convertedVisitors"] == row["conversions"] == 1
    if enabled:
        assert hits >= 6, hits
    print("On" if enabled else "Off", hits, totals)
    return trace, totals


def equivalence():
    switch = Path("../on")
    assert not switch.exists()
    try:
        fixture("clear")
        off = replay(False)
        switch.touch()
        on = replay(True)
        assert on == off, "Different version, cookie, visitor or result traces"
        print("Equivalence passed")
    finally:
        fixture("reset")
        fixture("clear")
        switch.unlink(missing_ok=True)

def matrix():
    mode = Path("../mode")
    switch = Path("../on")
    assert not switch.exists() and not mode.exists()
    switch.touch()
    try:
        for refresh in [0, 3]:
            for query in [0, 1, 2]:
                for port in [8942, 8941]:
                    mode.write_text(f"{query},{refresh}")
                    fixture("clear")
                    jar = {"_abtestcraft_consent": "1"}

                    def check(path, expected):
                        r, html, names = view(path, jar, port=port)
                        private(r)
                        assert r.status == 200 and names.count("_abtestcraft_vid") == 1
                        assert r.getheader("X-ABTestCraft-Cache") == expected, (
                            query, refresh, port, path, expected, r.getheader("X-ABTestCraft-Cache"),
                            r.getheader("X-ABTestCraft-Cache-Reason"))
                        variant = jar["_abtestcraft_1_campaignLayout"].split(".")[0]
                        assert f'"variant":"{variant}"' in html
                        assert ("<h1>Spring campaign B</h1>" in html) == (variant == "variant")
                        assert "__abtestcraft-" not in html

                    check("/campaign", "miss")
                    check("/campaign", "hit")
                    check("/campaign?color=red", ["bypass", "miss", "hit"][query])
                    check("/campaign?color=red", ["bypass", "hit", "hit"][query])
                    assert int(fixture("copies")) == (2 if query == 1 else 1)
                    for path in ["/campaign/__abtestcraft-unknown", "/__abtestcraft-unknown"]:
                        r, _, names = view(path, {})
                        assert r.status == 404 and "_abtestcraft_vid" not in names
                        private(r)
                    fixture("refresh")
                    if refresh == 0:
                        check("/campaign", "hit")
                        if query == 1:
                            check("/campaign?color=red", "hit")
                    subprocess.run(["php", "craft", "queue/run", "--interactive=0"], check=True,
                                   stdout=subprocess.DEVNULL)
                    assert fixture("copies") == "0", ("generator cleanup", query, refresh, port)
                    check("/campaign", "miss")
                    print("Passed", query, refresh, port, flush=True)
    finally:
        fixture("clear")
        mode.unlink(missing_ok=True)
        switch.unlink(missing_ok=True)


if __name__ == "__main__":
    if "matrix" in sys.argv:
        matrix()
    elif "replay" in sys.argv:
        equivalence()
    else:
        baseline()
