#!/usr/bin/env bash
# Run with /tmp/nox.sh inside a disposable phase 0 site copy. Expects its own
# serve.sh at ../serve.sh (phase 0 script with private paths and ports 8941/8942).
set -euo pipefail
umask 077
cd /tmp/abtc-l1/site
T=vendor/livehand/abtestcraft/tests/ci
test "${CRAFT_DB_DATABASE:-}" = abtc_l1_local
test ! -e config/abtestcraft.php && test ! -e ../on && test ! -e ../mode || exit 2
test ! -e ../fpm/nginx.pid && test ! -e ../fpm/fpm.pid || exit 2
php "$T/version-cache-fixture.php" stats >/dev/null
scratch=$(mktemp -d ../run.XXXXXX)
cp config/general.php config/blitz.php "$scratch/"
cleanup() {
    set +e
    php "$T/version-cache-fixture.php" clear
    bash ../serve.sh stop
    cp "$scratch/general.php" "$scratch/blitz.php" config/
    if [ -e "$scratch/page.twig" ]; then cp "$scratch/page.twig" templates/page.twig; fi
    rm -f config/abtestcraft.php ../on ../mode
    rm -rf -- "$scratch"
}
trap cleanup EXIT
if [ "$1" = speed ] || [ "$1" = profile ]; then
    echo "<?php return ['versionCache'=>is_file('/tmp/abtc-l1/on')];" > config/abtestcraft.php
    bash ../serve.sh start
    if [ "$1" = profile ]; then
        python3 "$T/version-cache-check.py" profile
        exit
    fi
    # Same visitor and three FPM workers for the whole comparison.
    UA="Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36"
    H="Host: 127.0.0.1:8941"
    url=http://127.0.0.1:8942/campaign
    curl -fsS -o /dev/null -A "$UA" -H "$H" -c $scratch/speedjar "$url"
    C=$(awk 'NF==7 && $6 ~ /^_abtestcraft_/ {printf "%s=%s; ",$6,$7}' $scratch/speedjar)
    test -n "$C"
    measure() {
      local mode=$1 i=$2
      if [ "$mode" = on ]; then touch ../on; else rm -f ../on; fi
      php "$T/version-cache-fixture.php" stats > "$scratch/before"
      local cmd=(-q -H "User-Agent: $UA" -H "$H" -H "Cookie: $C")
      ab -n 20 -c 1 "${cmd[@]}" "$url" >/dev/null 2>&1
      q=$(curl -fsS -H 'X-Bench-Count: 1' -A "$UA" -H "$H" -H "Cookie: $C" -o $scratch/bench-$mode -D - "$url"|tr -d '\r'|awk 'tolower($1)=="x-bench-queries:" {print $2}')
      grep -q 'window.ABTestCraftConfig =' $scratch/bench-$mode
      ab -n 300 -c 1 "${cmd[@]}" "$url" > $scratch/one-$mode-$i 2>/dev/null
      ab -n 600 -c 3 "${cmd[@]}" "$url" > $scratch/three-$mode-$i 2>/dev/null
      if grep -Eq 'Non-2xx|Failed requests: +[1-9]' $scratch/{one,three}-$mode-$i; then echo invalid-run; exit 1; fi
      mean=$(awk '/Time per request:.*\(mean\)$/ {print $4;exit}' $scratch/one-$mode-$i)
      p95=$(awk '$1=="95%" {print $2}' $scratch/one-$mode-$i)
      rps=$(awk '/Requests per second/ {print $4}' $scratch/three-$mode-$i)
      php "$T/version-cache-fixture.php" stats > "$scratch/after"
      python3 - "$scratch" <<'PY'
import sys,json,pathlib
def impressions(name):
    return sum(row["impressions"] for row in json.loads((pathlib.Path(sys.argv[1])/name).read_text()).values())
delta=impressions('after')-impressions('before')
assert delta==921, delta
PY
      echo "$mode $i $mean $p95 $q $rps" |tee -a $scratch/speed.txt
    }
    : > $scratch/speed.txt
    for i in 1 2 3; do
     if [ "$i" = 2 ]; then measure on $i; measure off $i; else measure off $i; measure on $i; fi
     cmp $scratch/bench-off $scratch/bench-on
    done
    awk '$1=="on" {a+=$3} $1=="off" {b+=$3} END{print "speedup",b/a;exit(b<2*a)}' $scratch/speed.txt
    exit
fi
sed -i 's/devMode(false)/devMode(true)/' config/general.php
if [ "$1" = guards ]; then
    cp templates/page.twig "$scratch/page.twig"
    python3 - <<'PY'
from pathlib import Path
page = Path("templates/page.twig")
marker = "{% block content %}"
assert marker in page.read_text()
page.write_text(page.read_text().replace(marker, marker + """
{% set fixture = craft.app.request.headers.get('X-Fixture') %}
{% if fixture %}<span data-render="{{ random() }}"></span>{% endif %}
{% if fixture == 'layout-private' %}{% header 'Cache-Control: private' %}{% endif %}
{% if fixture == 'same-private' %}{% header 'Cache-Control: private, no-cache' %}{% endif %}
{% if fixture == 'append-private' %}{% do craft.app.response.headers.add('Cache-Control', 'private') %}{% endif %}
{% if fixture == '404' %}{% exit 404 %}{% endif %}
{% if fixture == 'redirect' %}{% redirect 'about' %}{% endif %}
{% if fixture == 'nonce' %}<script nonce="example"></script>{% endif %}
{% if fixture == 'csp' %}{% header "Content-Security-Policy: script-src 'nonce-sample'" %}{% endif %}
{% if fixture == 'disabled' %}{% do craft.blitz.options({cachingEnabled: false}) %}{% endif %}
{% if fixture == 'no-store' %}{% header 'Cache-Control: no-store' %}{% endif %}
{% if fixture == 'session' %}{% do craft.app.session.set('campaign', 'opened') %}{% endif %}
{% if fixture == 'closed' %}
    {% do craft.app.session.set('campaign', 'opened') %}
    {% do craft.app.session.close() %}
{% endif %}
{% if fixture == 'append' %}{% do craft.app.response.headers.add('Cache-Control', 'no-store') %}{% endif %}
{% if fixture == 'vary' %}
    {% do craft.app.response.headers.add('Vary', 'Accept-Language') %}
    {% do craft.app.response.headers.add('Vary', 'Cookie') %}
{% endif %}
"""))
PY
    sed -i '/^return \[/a\    "defaultCacheControlHeader" => in_array($_SERVER["HTTP_X_FIXTURE"] ?? "", ["early-private", "early-php-private", "no-default"]) ? null : "no-store",' config/blitz.php
    cat > config/abtestcraft.php <<'PHP'
<?php
$gate = $_SERVER['HTTP_X_FIXTURE'] ?? '';
// The parent response event runs after all handlers on Craft's subclass.
if (in_array($gate, ['yii-private', 'yii-store', 'yii-age'], true)) {
    yii\base\Event::on(yii\web\Response::class, yii\web\Response::EVENT_AFTER_PREPARE, static function ($event) use ($gate) {
        $event->sender->headers->add('Cache-Control', match ($gate) {
            'yii-store' => 'no-store',
            'yii-age' => 'max-age=120',
            default => 'private',
        });
    });
}
if (in_array($gate, ['read-store', 'read-private', 'save-store', 'save-private', 'save-php-store', 'write-store', 'temporary-store'], true)) {
    $read = str_starts_with($gate, 'read-');
    $write = $gate === 'write-store';
    $service = $write ? putyourlightson\blitz\services\GenerateCacheService::class
        : putyourlightson\blitz\services\CacheRequestService::class;
    $name = $write ? 'beforeSaveCache' : ($read ? 'afterGetResponse' : 'beforeSaveAndPrepareResponse');
    yii\base\Event::on($service, $name, static function ($event) use ($gate, $write) {
        $response = Craft::$app->getResponse();
        if (!$write && $event->response === $response) {
            return;
        }
        if ($gate === 'save-php-store') {
            header('Cache-Control: no-store', false);
            return;
        }
        $target = $gate === 'temporary-store' ? $event->response : $response;
        $target->headers->add('Cache-Control', str_ends_with($gate, '-store') ? 'no-store' : 'private');
    });
}
if ($gate === 'closed-late') {
    yii\base\Event::on(yii\base\Controller::class, yii\base\Controller::EVENT_BEFORE_ACTION, static function () {
        session_cache_limiter('private');
        Craft::$app->session->set('visit', true);
        Craft::$app->session->close();
    });
    $gate = 'send-store';
}
// Site modules can set cache policy after the response instance's before-send handler.
if (in_array($gate, ['send-private', 'send-store', 'send-age', 'page-private', 'page-store',
    'after-page-private', 'instance-private', 'prepared-private', 'prepared-php-private'], true)) {
    $add = static function () use ($gate) {
        if ($gate === 'prepared-php-private') {
            header('Cache-Control: private', false);
            return;
        }
        Craft::$app->getResponse()->headers->add('Cache-Control', match ($gate) {
            'send-age' => 'max-age=120',
            'send-store', 'page-store' => 'no-store',
            default => 'private',
        });
    };
    if (str_starts_with($gate, 'page-')) {
        yii\base\Event::on(craft\web\View::class, craft\web\View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, $add);
    } elseif (str_starts_with($gate, 'prepared-')) {
        yii\base\Event::on(craft\web\Response::class, craft\web\Response::EVENT_AFTER_PREPARE, $add);
    } else {
        yii\base\Event::on(craft\web\Response::class, craft\web\Response::EVENT_BEFORE_SEND, static function ($event) use ($gate, $add) {
            if ($gate === 'after-page-private') {
                yii\base\Event::on(craft\web\View::class, craft\web\View::EVENT_AFTER_RENDER_PAGE_TEMPLATE, $add);
            } elseif ($gate === 'instance-private') {
                $event->sender->on(craft\web\Response::EVENT_AFTER_PREPARE, $add);
            } else {
                $add();
            }
        });
    }
}
if (in_array($gate, ['early-store', 'early-private', 'early-php-private', 'max-age', 'session-store', 'session-php-store'], true)) {
    yii\base\Event::on(yii\base\Controller::class, yii\base\Controller::EVENT_BEFORE_ACTION, static function () use ($gate) {
        if (str_starts_with($gate, 'session-')) {
            Craft::$app->getSession()->set('campaign', 'opened');
            Craft::$app->getSession()->close();
        }
        $value = match ($gate) {
            'early-private', 'early-php-private' => 'private',
            'max-age' => 'max-age=120',
            default => 'no-store',
        };
        if (str_contains($gate, '-php-')) {
            header('Cache-Control: ' . $value, false);
        } else {
            Craft::$app->getResponse()->headers->add('Cache-Control', $value);
        }
    });
}
if (in_array($gate, ['php-store', 'php-vary', 'php-private'], true)) {
    yii\base\Event::on(craft\web\View::class, craft\web\View::EVENT_BEFORE_RENDER_TEMPLATE, static function () use ($gate) {
        header(match ($gate) {
            'php-store' => 'Cache-Control: no-store',
            'php-private' => 'Cache-Control: private',
            default => 'Vary: Cookie',
        }, false);
    });
}
return ['versionCache'=>is_file('/tmp/abtc-l1/on'),'requireConsent'=>true];
PHP
else
    echo "<?php return ['versionCache'=>is_file('/tmp/abtc-l1/on'),'requireConsent'=>true];" > config/abtestcraft.php
fi
sed -i '/^return \[/a\    "queryStringCaching" => (int)explode(",", @file_get_contents("/tmp/abtc-l1/mode") ?: "0,3")[0],\n    "refreshMode" => (int)explode(",", @file_get_contents("/tmp/abtc-l1/mode") ?: "0,3")[1],' config/blitz.php
bash ../serve.sh start
python3 "$T/version-cache-check.py" "$1"
