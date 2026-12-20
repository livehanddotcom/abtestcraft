"""HTTP assertions for a local phase 0 site copy. Refuse redirects and external hosts."""
from http.client import HTTPConnection
from http.cookies import SimpleCookie
import re
import sys
import subprocess
import json
from pathlib import Path
from concurrent.futures import ThreadPoolExecutor
from time import perf_counter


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
    groups = json.loads(fixture("breakdown"))
    returning = {}
    for variant in ["control", "variant"]:
        fixture(variant)
        jar = {consent: "1"}
        first = show(jar, variant)
        repeat = show(jar, variant)
        if enabled:
            assert first == "miss" and repeat == "hit", (first, repeat)
        returning[variant] = jar.copy()
        for goal in ["phone", "phone", "form", "download", "custom"]:
            r, result, _ = view("/actions/abtestcraft/track/convert", jar, method="POST",
                                body=f"testHandle=campaignLayout&conversionType={goal}")
            assert r.status == 200 and json.loads(result)["success"], goal
        r, result, _ = view("/actions/abtestcraft/track/page", jar, method="POST",
                            body="url=http://127.0.0.1:8941/about?from=menu")
        assert r.status == 200 and json.loads(result)["success"]
        # Independent first visits to an already warm body.
        with ThreadPoolExecutor(3) as pool:
            batch = list(pool.map(lambda _: view("/campaign", {consent: "1"}), range(3)))
        for r, html, names in batch:
            private(r)
            assert r.status == 200 and f'"variant":"{variant}"' in html
            assert names.count(visitor) == 1
            if enabled:
                assert r.getheader("X-ABTestCraft-Cache") == "hit"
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
        assert row["visitors"] == row["rows"] >= 6 and row["convertedVisitors"] == 1
        assert row["conversions"] == 5, row
    delta = {k: v - groups.get(k, 0) for k, v in json.loads(fixture("breakdown")).items()
             if v != groups.get(k, 0)}
    assert any("segment_stats" in key for key in delta)
    if enabled:
        assert hits >= 6, hits
    print("On" if enabled else "Off", hits, totals)
    return trace, totals, delta


def equivalence():
    switch = Path("../on")
    assert not switch.exists()
    fixture("goals")
    try:
        fixture("clear")
        off = replay(False)
        switch.touch()
        on = replay(True)
        assert on == off, "Different version, cookie, visitor or result traces"
        print("Equivalence passed")
    finally:
        fixture("remove-goals")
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


def profile():
    """Supplemental samples only. The returning heavy gate runs separately with ab."""
    switch = Path("../on")
    fixture("clear")
    jars = {}
    for enabled in [False, True]:
        if enabled:
            switch.touch()
        for path in ["/campaign", "/about/team", "/campaign-c", "/about/history"]:
            tested = path in ["/campaign", "/about/team"]
            jar = jars.setdefault(path, {})
            for mode, count in [("first", 1), ("return", 20), ("new", 20)]:
                if not tested and mode == "new":
                    continue
                times = []
                for _ in range(count):
                    start = perf_counter()
                    r, body, _ = view(path, {} if mode == "new" else jar)
                    times.append((perf_counter() - start) * 1000)
                    assert r.status == 200
                    assert ("window.ABTestCraftConfig =" in body) == tested
                    if tested:
                        private(r)
                r, _, _ = view(path, {} if mode == "new" else jar, headers={"X-Bench-Count": "1"})
                print("On" if enabled else "Off", path, mode, round(sum(times)/count, 2),
                      "ms", r.getheader("X-Bench-Queries"), "queries", flush=True)
    files = list(Path("web/cache/blitz").glob("**/__abtestcraft-*/**/index.html"))
    print(len(files), "version files,", sum(p.stat().st_size for p in files), "bytes")


def cache_directives():
    """Each case starts cold. A page the site keeps private must render for every guest."""
    def visit(gate, path="/campaign"):
        response, html, _ = view(path, {"_abtestcraft_consent": "1"}, headers={"X-Fixture": gate})
        assert response.status == 200, gate
        private(response)
        return response, re.search(r'data-render="(\d+)"', html)[1]

    for gate in ("same-private", "no-default", "max-age", "send-age", "yii-age"):
        fixture("clear")
        first, marker = visit(gate)
        second, repeat = visit(gate)
        assert first.getheader("X-ABTestCraft-Cache") == "miss", gate
        assert second.getheader("X-ABTestCraft-Cache") == "hit" and repeat == marker, gate
        assert fixture("copies") == "1", gate

    # A module can ask for a fresh render even when the same version is already stored.
    for gate in ("send-private", "page-store"):
        response, current = visit(gate)
        assert response.getheader("X-ABTestCraft-Cache") == "bypass" and current != marker, gate
    response, repeat = visit("send-age")
    assert response.getheader("X-ABTestCraft-Cache") == "hit" and repeat == marker

    for gate in ("layout-private", "append-private", "php-private", "early-private", "early-php-private",
                 "session-store", "session-php-store", "send-store", "page-store", "send-private", "page-private",
                 "after-page-private", "instance-private", "prepared-private", "prepared-php-private"):
        fixture("clear")
        markers = set()
        for _ in range(3):
            response, marker = visit(gate)
            assert response.getheader("X-ABTestCraft-Cache") == "bypass", gate
            if gate.endswith("-store"):
                reason = "session" if gate.startswith("session-") else "no-store"
                assert response.getheader("X-ABTestCraft-Cache-Reason") == reason, gate
                assert "no-store" in response.getheader("Cache-Control"), gate
            else:
                assert response.getheader("X-ABTestCraft-Cache-Reason") == "private", gate
            assert marker not in markers and fixture("copies") == "0", gate
            markers.add(marker)
    for gate in ("yii-private", "yii-store", "save-private", "save-store", "save-php-store", "write-store", "temporary-store"):
        fixture("clear")
        response, marker = visit(gate)
        # Blitz records tags before beforeSaveCache. Check the actual file and the next render.
        assert not any("__abtestcraft-1-" in str(p) for p in Path("web/cache/blitz").rglob("*.html")), gate
        assert visit(gate)[1] != marker, gate
        assert response.getheader("X-ABTestCraft-Cache") == "bypass", gate
        if gate.endswith("-store") and gate != "temporary-store":
            assert "no-store" in response.getheader("Cache-Control"), gate

    fixture("clear")
    for gate, path in (("closed-late", "/campaign"), ("send-store", "/campaign?no-cache=1"),
                       ("page-store", "/campaign?no-cache=1")):
        response, _ = visit(gate, path)
        assert response.getheader("X-ABTestCraft-Cache") == "bypass", gate
        assert "no-store" in response.getheader("Cache-Control"), gate
        assert fixture("copies") == "0", gate

    # Blitz read listeners run after the lookup starts but before the formatter accepts a copy.
    fixture("clear")
    _, original = visit("send-age")
    for gate in ("read-store", "read-private"):
        before = json.loads(fixture("stats"))["control"]
        response, marker = visit(gate)
        after = json.loads(fixture("stats"))["control"]
        assert all(after[k] == before[k] + 1 for k in ("rows", "visitors", "impressions")), gate
        assert response.getheader("X-ABTestCraft-Cache") == "bypass" and marker != original, gate
        if gate == "read-store":
            assert "no-store" in response.getheader("Cache-Control"), gate
    response, repeat = visit("send-age")
    assert response.getheader("X-ABTestCraft-Cache") == "hit" and repeat == original
    print("Site cache directives, session responses and ordinary reuse passed")


def guards():
    switch = Path("../on")
    switch.touch()
    try:
        fixture("control")
        cache_directives()
        fixture("clear")
        jar = {"_abtestcraft_consent": "1"}
        before = json.loads(fixture("stats"))
        for gate, status in [("404", 404), ("redirect", 302)]:
            r, _, _ = view("/campaign", jar, headers={"X-Fixture": gate})
            assert r.status == status, (gate, r.status)
            private(r)
            assert fixture("copies") == "0"
            assert json.loads(fixture("stats")) == before
        for gate in ["nonce", "csp", "disabled", "no-store"]:
            r, _, _ = view("/campaign", jar, headers={"X-Fixture": gate})
            private(r)
            assert r.status == 200 and r.getheader("X-ABTestCraft-Cache") == "bypass", gate
            assert fixture("copies") == "0", gate
        for gate in ["session", "append", "vary", "closed", "php-store", "php-vary", "early-store"]:
            for _ in range(2):
                # A new visitor each time. A session cookie mustn't hide a cached response.
                r, _, _ = view("/campaign", {"_abtestcraft_consent": "1"}, headers={"X-Fixture": gate})
                private(r)
                assert r.status == 200 and r.getheader("X-ABTestCraft-Cache") == "bypass", gate
                assert fixture("copies") == "0", gate
                if gate in ("append", "php-store", "early-store"):
                    assert "no-store" in r.getheader("Cache-Control"), gate
        for expected in ["miss", "hit"]:
            r, html, _ = view("/campaign", jar)
            assert r.getheader("X-ABTestCraft-Cache") == expected
            assert "nonce=" not in html.replace("s.nonce=", "")
        assert fixture("copies") == "1"
        print("Turn-away, CSP, template veto, no-store and repair checks passed")
    finally:
        fixture("reset")
        fixture("clear")
        switch.unlink(missing_ok=True)


if __name__ == "__main__":
    if "profile" in sys.argv:
        profile()
    elif "guards" in sys.argv:
        guards()
    elif "matrix" in sys.argv:
        matrix()
    elif "replay" in sys.argv:
        equivalence()
    else:
        baseline()
