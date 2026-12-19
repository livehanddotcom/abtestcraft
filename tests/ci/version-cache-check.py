"""HTTP assertions for a local phase 0 site copy. Refuse redirects and external hosts."""
from http.client import HTTPConnection
from http.cookies import SimpleCookie
import re
import sys


def view(path, jar, port=8942, ua="Mozilla/5.0 AppleWebKit/537.36 Chrome/126.0", headers=None, method="GET"):
    connection = HTTPConnection("127.0.0.1", port, timeout=20)
    connection.request(method, path, headers={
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
            if cookie.value:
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


if __name__ == "__main__":
    baseline()
