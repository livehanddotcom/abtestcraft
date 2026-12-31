<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\controllers\TrackController;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;

/**
 * Counts page-visit goals on any page of the site.
 *
 * Every front-end page carries a tiny beacon script. It's identical for every
 * visitor, so it's safe on pages served from Blitz or a CDN. It only sends a
 * request when the visitor has the "in a test" marker cookie (set when they're
 * assigned to a test), passing the page URL. The server then checks the
 * visitor's running tests and records a conversion for each page-visit goal
 * the URL matches.
 *
 * Before 1.1.0 the tracking script only ran on tested pages, so a goal page
 * reached any other way (a redirect after a form, or browsing a few pages
 * first) wasn't counted.
 */
class PageVisitService extends Component
{
    /** The submissions in a row that didn't reach a form goal's thank-you page: "formLandings.<test ID>" */
    public const LANDINGS_KEY = 'formLandings.';

    /** That many in a row: the goal's address is wrong, rather than a few visitors leaving or a form with errors */
    private const LANDINGS_SHOWN = 5;

    /** @var array<string, array<array{0: Test, 1: string, 2: Goal[]}>> By visitor: read for the request being answered */
    private array $ofThisReport = [];

    /**
     * Record a page visit for the current visitor.
     *
     * @return array<int, array{testHandle: string, variant: string}> The tests
     *     whose page-visit goal the URL matched (and that recorded it)
     */
    public function recordPageVisit(string $url): array
    {
        $visitorId = ABTestCraft::getInstance()->assignment->getVisitorId();
        if ($visitorId === null || $url === '') {
            return [];
        }

        $counted = [];
        foreach ($this->runningTestsWithGoals($visitorId) as [$test, $variant, $goals]) {
            // A test has at most one of each type
            $goal = array_column($goals, null, 'goalType')[Goal::TYPE_PAGE] ?? null;
            $isReached = $goal !== null && !$this->isElsewhere($goal, $url, $test)
                && $goal->matchesPageUrl($url, $this->getSitePath((int) $test->siteId));
            if (!$isReached) {
                continue;
            }

            if (ABTestCraft::getInstance()->tracking->recordConversion($test, Goal::TYPE_PAGE, $goal->id)) {
                $counted[] = ['testHandle' => (string) $test->handle, 'variant' => $variant];
            }
        }

        return $counted;
    }

    /**
     * Whether the page that's shown is one a test counts as reached: its Page Visits goal's, or the thank-you page of
     * its form goal
     */
    public function isGoalPage(Test $test): bool
    {
        $url = Craft::$app->getRequest()->getAbsoluteUrl();
        $sitePath = $this->getSitePath((int) $test->siteId);
        foreach ($test->getEnabledGoals() as $goal) {
            $isReached = match ($goal->goalType) {
                Goal::TYPE_PAGE => !$this->isElsewhere($goal, $url, $test) && $goal->matchesPageUrl($url, $sitePath),
                Goal::TYPE_FORM => !$goal->isSmartMode() && $goal->getSuccessMethod() === Goal::SUCCESS_REDIRECT
                    && $goal->matchesThankYouPage($url, $sitePath),
                default => false,
            };
            if ($isReached) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a goal is a page on another domain than this visit's and the test's own site's. Clicks through to it are
     * counted by the script. Compared by path alone, every view of the site's own home page counted for a goal of
     * https://partner.example/ (R24-R-2), or of another Craft site's domain (R25-R-2).
     */
    private function isElsewhere(Goal $goal, string $url, Test $test): bool
    {
        $host = self::hostOf((string) $goal->getPageUrl());
        if ($host === null || $host === self::hostOf($url)) {
            return false;
        }
        // The test's site can be visited on another domain than the one Craft has for it
        $site = Craft::$app->getSites()->getSiteById((int) $test->siteId);

        return $host !== self::hostOf((string) $site?->getBaseUrl());
    }

    /** An address's host and port, as the tracking script compares them: without "www." or a scheme's own port */
    private static function hostOf(string $url): ?string
    {
        if (preg_match('#^(https?):/{2}([^/?\#]+)#i', trim($url), $m) !== 1) {
            return null;
        }
        $host = mb_strtolower((string) preg_replace('/^.*@/', '', $m[2]));
        $host = (string) preg_replace(strtolower($m[1]) === 'https' ? '/:443$/' : '/:80$/', '', $host);
        [$name, $port] = array_pad(explode(':', $host, 2), 2, null);
        // Browsers send müller.example as xn--mller-kva.example
        $name = function_exists('idn_to_ascii') && $name !== '' ? (idn_to_ascii($name) ?: $name) : $name;

        return preg_replace('/^www\./', '', $name) . ($port !== null ? ":{$port}" : '');
    }

    /**
     * The running tests a visitor is in, with the version they see and the test's enabled goals
     *
     * @return array<array{0: Test, 1: string, 2: Goal[]}>
     */
    private function runningTestsWithGoals(string $visitorId): array
    {
        // The beacon's request needs them twice, for the goals reached and for those that count on any page. Only
        // there: a request that changes tests has to see them as they are now.
        $isReport = Craft::$app->controller instanceof TrackController;
        if ($isReport && isset($this->ofThisReport[$visitorId])) {
            return $this->ofThisReport[$visitorId];
        }

        $tests = ABTestCraft::getInstance()->assignment->findVisitor(
            static fn() => ABTestCraft::getInstance()->tests->getRunningTestsOfVisitor($visitorId),
        );
        $goals = ABTestCraft::getInstance()->goals->getEnabledGoalsByTestIds(
            array_map(fn(array $found) => (int) $found[0]->id, $tests)
        );
        $found = array_map(fn(array $found) => [...$found, $goals[(int) $found[0]->id]], $tests);
        if ($isReport) {
            $this->ofThisReport[$visitorId] = $found;
        }

        return $found;
    }

    /**
     * Count advanced-mode form goals set to "Thank You Page Redirect": the
     * tracking script remembers a submission (one its page didn't cancel), and
     * the beacon on the next page reports it here. It counts when that page is
     * the goal's thank-you page, so a submission the server turns down (the
     * form shown again with errors) doesn't.
     *
     * @param string $remembered JSON from the tracking script: [{t: test handle, g: goal ID}, …]
     * @return array<int, array{testHandle: string, variant: string}> The tests that counted it
     */
    public function recordFormRedirects(string $url, string $remembered): array
    {
        $visitorId = ABTestCraft::getInstance()->assignment->getVisitorId();
        $items = json_decode($remembered, true);
        if ($visitorId === null || $url === '' || !is_array($items)) {
            return [];
        }

        $counted = [];
        foreach (array_slice($items, 0, 10) as $item) {
            if (!is_array($item) || !is_string($item['t'] ?? null)) {
                continue;
            }
            $test = ABTestCraft::getInstance()->tests->getTestByHandle($item['t']);
            if (!$test || !$test->isRunning() || isset($counted[$test->id])) {
                continue;
            }
            $variant = (new Query())->select('variant')->from('{{%abtestcraft_visitors}}')
                ->where(['testId' => $test->id, 'visitorId' => $visitorId])->scalar();
            if (!is_string($variant)) {
                continue;
            }

            $goal = ABTestCraft::getInstance()->goals->getGoalByTestAndType((int) $test->id, Goal::TYPE_FORM);
            $isRedirectGoal = $goal && $goal->isEnabled && !$goal->isSmartMode()
                && $goal->getSuccessMethod() === Goal::SUCCESS_REDIRECT;
            if (!$isRedirectGoal) {
                continue;
            }
            $isThankYouPage = $goal->matchesThankYouPage($url, $this->getSitePath((int) $test->siteId));
            $this->noteLanding($test, $goal, $visitorId, $isThankYouPage ? null : $url);
            if (!$isThankYouPage) {
                continue;
            }

            if (ABTestCraft::getInstance()->tracking->recordConversion($test, Goal::TYPE_FORM, $goal->id)) {
                $counted[$test->id] = ['testHandle' => (string) $test->handle, 'variant' => $variant];
            }
        }

        return array_values($counted);
    }

    /**
     * Keep count of the visitors in a row who sent the form and didn't reach the goal's thank-you page, and where the
     * last one arrived. A wrong address counts nothing and looked like a form nobody sends; before 1.10.0 it made no
     * difference, as the form counted when it was sent (R21-U1). Each visitor once: someone who gets the form back
     * with errors sends it again and again (R22-R-4).
     *
     * @param string|null $url The page they arrived on, or null when it was the thank-you page
     */
    private function noteLanding(Test $test, Goal $goal, string $visitorId, ?string $url): void
    {
        $state = ABTestCraft::getInstance()->state;
        $key = self::LANDINGS_KEY . $test->id;
        $stored = $state->get($key);
        if ($url === null) {
            if ($stored !== null) {
                $state->delete($key);
            }
            return;
        }

        $address = trim((string) $goal->getSuccessSelector());
        $noted = json_decode((string) $stored, true);
        $isSameAddress = is_array($noted) && ($noted['address'] ?? null) === $address;
        $count = $isSameAddress ? (int) ($noted['count'] ?? 0) : 0;
        // Enough to tell the last few visitors apart, not who they are
        $visitor = substr(hash('sha256', $test->id . $visitorId), 0, 8);
        $last = $isSameAddress ? (array) ($noted['visitors'] ?? []) : [];
        if (in_array($visitor, $last, true)) {
            return;
        }
        $pathParam = (string) (Craft::$app->getConfig()->getGeneral()->pathParam ?: 'p');
        $page = preg_replace('#^[a-z][a-z0-9+.-]*://[^/?]*#i', '', self::withoutQueryString($url, $pathParam));
        $state->set($key, Json::encode([
            'address' => $address,
            'count' => $count + 1,
            'visitors' => array_slice([...$last, $visitor], -self::LANDINGS_SHOWN),
            'page' => mb_strimwidth(($page ?? '') === '' ? '/' : (string) $page, 0, 200, '…'),
        ]));
    }

    /**
     * The tests still counting whose form goal's thank-you page isn't reached by the people who send the form
     *
     * @param Test[] $tests
     * @return array<int, array{address: string, count: int, page: string}> By test ID: the goal's address, how many
     *     visitors in a row, and the page the last one's visitor arrived on
     */
    public function getMissedThankYouPages(array $tests): array
    {
        $open = [];
        foreach ($tests as $test) {
            if ($test->id !== null && !$test->isCompleted()) {
                $open[self::LANDINGS_KEY . $test->id] = $test;
            }
        }

        $missed = [];
        foreach (ABTestCraft::getInstance()->state->getMany(array_keys($open)) as $key => $value) {
            $noted = json_decode($value, true);
            if (!is_array($noted) || (int) ($noted['count'] ?? 0) < self::LANDINGS_SHOWN) {
                continue;
            }
            $id = (int) $open[$key]->id;
            $goal = ABTestCraft::getInstance()->goals->getGoalByTestAndType($id, Goal::TYPE_FORM);
            // Not since the goal was changed or switched off
            $isSameGoal = $goal && $goal->isEnabled && !$goal->isSmartMode()
                && $goal->getSuccessMethod() === Goal::SUCCESS_REDIRECT
                && trim((string) $goal->getSuccessSelector()) === ($noted['address'] ?? null);
            if ($isSameGoal) {
                $missed[$id] = [
                    'address' => (string) $noted['address'],
                    'count' => (int) $noted['count'],
                    'page' => (string) ($noted['page'] ?? '/'),
                ];
            }
        }

        return $missed;
    }

    /**
     * A URL without its query string and fragment, keeping Craft's path
     * parameter for addresses with the script name (/index.php?p=thank-you),
     * where it is the page
     */
    public static function withoutQueryString(string $url, string $pathParam = 'p'): string
    {
        [$base, $query] = array_pad(explode('?', explode('#', $url, 2)[0], 2), 2, '');
        if ($query !== '' && preg_match('#/index\.php$#i', $base)) {
            parse_str($query, $params);
            $page = $params[$pathParam] ?? null;
            if (is_string($page)) {
                return $base . '?' . http_build_query([$pathParam => $page]);
            }
        }

        return $base;
    }

    /**
     * The path a site lives under ("fr" for https://example.com/fr/), or null
     */
    private function getSitePath(int $siteId): ?string
    {
        $site = Craft::$app->getSites()->getSiteById($siteId);
        $path = $site ? parse_url((string) $site->getBaseUrl(), PHP_URL_PATH) : null;

        return is_string($path) && trim($path, '/') !== '' ? trim($path, '/') : null;
    }

    /**
     * Tracking settings for the visitor's running tests whose goals count on
     * any page, for the page script to start on pages other than the tested
     * page (it skips the test whose own page this is)
     *
     * @return array<int, array> One tracking configuration per test
     */
    public function getAnyPageTrackingConfigs(?string $pageUrl = null): array
    {
        $visitorId = ABTestCraft::getInstance()->assignment->getVisitorId();
        if ($visitorId === null) {
            return [];
        }

        $configs = [];
        foreach ($this->runningTestsWithGoals($visitorId) as [$test, $variant, $goals]) {
            $usable = $test->countsGoalsAnywhere()
                && $test->isVersionActive($variant)
                && $this->isOnTestsSite((int) $test->siteId, $pageUrl);
            if (!$usable) {
                continue;
            }

            // Page-visit goals are already counted by this endpoint, and
            // Easy-mode forms on the server: only start the script when
            // something else needs it (the dataLayer does, for those forms)
            $needsScript = false;
            $settings = ABTestCraft::getInstance()->getSettings();
            $pushesForms = $settings->enableDataLayer && $settings->trackFormSubmissions;
            foreach ($goals as $goal) {
                // A page on another site is counted by the script, as a click on a link to it (R13-C3)
                $countedElsewhere = ($goal->goalType === Goal::TYPE_PAGE
                        && preg_match('#^https?://#i', trim((string) $goal->getPageUrl())) !== 1)
                    || ($goal->goalType === Goal::TYPE_FORM && $goal->isSmartMode() && !$pushesForms);
                if (!$countedElsewhere) {
                    $needsScript = true;
                }
            }
            if ($needsScript) {
                $configs[] = ABTestCraft::getInstance()->getTrackingConfig($test, $variant, $goals);
            }
        }

        return $configs;
    }

    /**
     * Whether a page URL is on a test's site, for goals counted on "any page
     * of the site": a visitor in a test on one site of a multi-site install
     * also browses the others. The URL belongs to the site(s) whose base URL
     * it starts with, the longest match winning (https://example.com/eu/
     * over https://example.com/). Counts as on the site when that can't be
     * told: no URL, or no site's base URL matches it (a proxy's host, say).
     */
    public function isOnTestsSite(int $siteId, ?string $pageUrl): bool
    {
        $siteIds = $pageUrl !== null ? $this->getSiteIdsForUrl($pageUrl) : [];

        return $siteIds === [] || in_array($siteId, $siteIds, true);
    }

    /**
     * @return int[] The sites a URL is on (several only when they share a base URL)
     */
    private function getSiteIdsForUrl(string $url): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return [];
        }
        $host = strtolower($parts['host']);
        $path = '/' . ltrim(rawurldecode((string) ($parts['path'] ?? '')), '/');

        $best = -1;
        $siteIds = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $base = parse_url((string) $site->getBaseUrl());
            if (!is_array($base) || !isset($base['host']) || strtolower($base['host']) !== $host) {
                continue;
            }
            $basePath = '/' . trim(rawurldecode((string) ($base['path'] ?? '')), '/');
            $basePath = $basePath === '/' ? '/' : $basePath . '/';
            if ($basePath !== '/' && !str_starts_with(rtrim($path, '/') . '/', $basePath)) {
                continue;
            }
            $length = strlen($basePath);
            if ($length > $best) {
                $best = $length;
                $siteIds = [];
            }
            if ($length === $best) {
                $siteIds[] = (int) $site->id;
            }
        }

        return $siteIds;
    }

    /**
     * Root-relative URL of the tracking script, for pages that load it from
     * the page script (versioned, so it can be cached for a long time)
     */
    public function getTrackingScriptUrl(): string
    {
        return $this->rootRelative(
            UrlHelper::actionUrl('abtestcraft/track/script', ['v' => self::scriptVersion()])
        );
    }

    public static function scriptVersion(): string
    {
        return substr(md5(ABTestCraft::getInstance()->getTrackingJs() ?? ''), 0, 12);
    }

    /**
     * Keeps a custom event until the tracking script is ready, with whether it's from a page that's arriving in this
     * document (Turbo, htmx) and whose beacon hasn't run yet: that beacon keeps those, and drops the last page's
     */
    private const QUEUE_STUB = 'A.trackConversion=A.trackConversion||function(n){'
        . '(A._q=A._q||[]).push([n,A._next&&A._next()]);};';

    /**
     * The ABTestCraft.trackConversion() queue on its own, for <head>: a
     * template's own script in the body (a {% js %} block, which Craft writes
     * before </body> ahead of the beacon, or an inline script) can call it.
     * The tracking script sends what's queued once it loads.
     */
    public function getQueueScript(): string
    {
        // setConsent() too, so a consent banner's callback can call it before the end-of-body script, or on a
        // site that doesn't require consent, without an error (R14-C4): the choice waits for the consent script
        return '<script>(function(){var A=window.ABTestCraft=window.ABTestCraft||{};'
            . self::QUEUE_STUB
            . 'A.setConsent=A.setConsent||function(v){var dl=window.dataLayer;A._consent=!!v;'
            . 'A._consentAfter=dl&&dl.length?[dl.length,dl[dl.length-1]]:null;};})();</script>';
    }

    /**
     * The script added to every front-end page. Identical for every visitor,
     * so it's safe on pages served from Blitz or a CDN. It:
     * - sets the first-visit cookie (for "new or returning"), only with
     *   consent when consent is required
     * - for visitors in a test (the marker cookie), reports the page URL for
     *   page-visit goals, and starts tracking for tests whose goals count on
     *   any page
     * - queues ABTestCraft.trackConversion() calls until the tracking script
     *   is ready
     * A page the browser prerenders ahead of a possible visit (speculation
     * rules, the address bar) waits until it's actually shown, so a goal page
     * the visitor never opens isn't counted.
     *
     * With Turbo Drive or htmx's boosted links it runs again for each page, in
     * the same document: it stops the page before (its test's settings too),
     * and leaves Turbo's own copy of a page, shown until the page arrives.
     * - `A._next()`: whether a new page is arriving whose beacon hasn't run. Its own scripts run before this one, and
     *   their custom events are its own, not the last page's (R20-R2). Turbo and htmx say so before they swap pages,
     *   and once swapped, the last page's beacon is out of the document.
     * - A whole page's HTML put inside this one (a popup) isn't a new page (R20-R8).
     * - Turbo changes the address after the page's scripts when a link was redirected: the address is sent once it
     *   says the page has loaded (R20-L5), or after a second (it doesn't for a form's error page).
     * - A page can say something about copies at Cloudflare on this script's tag (cloudflare\Mark), which is reported
     *   once. The server doesn't know of the view of a copy otherwise. It isn't one when the browser shows its own on
     *   "Back", for which it doesn't ask for any other page either. (Cloudflare's Rocket Loader runs scripts from tags
     *   of its own, so the tag is looked up.)
     * - `A._first`: a copy for someone new has sent the report itself (cloudflare\JoinScript). This goes on with the
     *   answer to that, unless there's a form to report as well.
     */
    public function getBeaconScript(?string $endpoint = null): string
    {
        // Root-relative, so a page cached under one host name still posts to
        // the host it's viewed on (and sends the visitor's cookies).
        // $endpoint: a fixed stand-in, for comparing the script itself
        $endpoint ??= $this->rootRelative(UrlHelper::actionUrl('abtestcraft/track/page'));

        $stub = self::QUEUE_STUB;
        $marker = AssignmentService::MARKER_COOKIE;
        $first = SegmentsService::FIRST_VISIT_COOKIE;
        $maxAge = max(1, ABTestCraft::getInstance()->getSettings()->cookieDuration) * 86400;
        $endpointJson = Json::encode(
            $endpoint,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES
        );

        // A banner read by its own cookie gives no signal when the visitor accepts, so the first
        // visit is checked again when they leave the page (A._leaveHook, R27 review)
        return <<<JS
<script>(function(){
var A=window.ABTestCraft=window.ABTestCraft||{};
{$stub}
var me=document.currentScript,old=A._me,turn=A._turn;
if(old&&me&&old.isConnected&&old.parentNode!==me.parentNode)return;
var page=A._page=(A._page||0)+1;A._me=me;A._turn=0;
setTimeout(function(){if(A._me===me&&me&&!me.isConnected){A._me=null;}},0);
A._q=(A._q||[]).filter(function(e){return !old||e[1];}).map(function(e){return [[].concat(e)[0]];});
if(!A._next){A._next=function(){return !!(A._turn||(A._me&&!A._me.isConnected));};
var on=function(n,f){document.addEventListener(n,f);},
done=function(){if(A._turn){A._turn=0;if(A._startPending){A._startPending();}}};
on('turbo:before-render',function(){A._turn=1;});on('turbo:render',done);
on('htmx:beforeSwap',function(e){if(e.target===document.body){A._turn=2;setTimeout(done,1000);}});
on('htmx:afterSwap',done);}
if(A._newPage){A._newPage();}else{A._pending=[];}window.ABTestCraftConfig=null;
if(document.documentElement.hasAttribute('data-turbo-preview'))return;
function go(){
var joined=A._first;A._first=0;
A._rememberFirst=function(){
if((!A.hasConsent||A.hasConsent())&&!/(?:^|;\\s*){$first}=/.test(document.cookie)){
document.cookie='{$first}='+Math.floor(Date.now()/1000)+';path=/;max-age={$maxAge};SameSite=Lax'
+(location.protocol==='https:'?';Secure':'');}
};
A._rememberFirst();
if(!A._leaveHook){A._leaveHook=1;var lv=function(){if(A._rememberFirst){A._rememberFirst();}};
document.addEventListener('visibilitychange',function(){if(document.visibilityState==='hidden'){lv();}});
window.addEventListener('pagehide',lv);}
var F='abtestcraft_form_redirect',f=null;try{f=sessionStorage.getItem(F);sessionStorage.removeItem(F);}catch(e){}
if(!/(?:^|;\\s*){$marker}=1(?:;|$)/.test(document.cookie)||!window.fetch)return;
var d=new FormData();d.append('url',location.href);if(f){d.append('formRedirect',f);}
var K='data-abtc-mark',m=document.querySelector('script['+K+']'),P=window.performance,
n=m&&P&&P.getEntriesByType&&P.getEntriesByType('navigation')[0];
if(m){d.append('mark',m.getAttribute(K));m.removeAttribute(K);
if(!n||n.type!=='back_forward'||n.transferSize!==0){d.append('view','1');}}
(joined&&!f?joined:fetch({$endpointJson},{method:'POST',body:d,credentials:'same-origin',keepalive:true})
.then(function(r){return r.json();}))
.then(function(j){if(!j){return;}
if(j.events&&j.events.length){window.dataLayer=window.dataLayer||[];
j.events.forEach(function(e){if(!A.hasConsent||A.hasConsent()){window.dataLayer.push(e);}});}
if(page!==A._page){return;}
var c=window.ABTestCraftConfig,t=(j.tests||[]).filter(function(x){return !c||x.testHandle!==c.testHandle;});
if(!t.length){return;}
A._pending=(A._pending||[]).concat(t);
if(A._startPending){A._startPending();}else if(j.script&&!A._loading){A._loading=1;
var s=document.createElement('script');s.src=j.script;s.async=true;
if(me&&me.nonce){s.nonce=me.nonce;}s.onerror=function(){A._loading=0;};document.head.appendChild(s);}})
.catch(function(){});
}
if(document.prerendering){document.addEventListener('prerenderingchange',go,{once:true});}
else if(turn===1){var sent=0,send=function(){if(!sent&&page===A._page){sent=1;go();}};
document.addEventListener('turbo:load',send,{once:true});setTimeout(send,1000);}
else{go();}
})();</script>
JS;
    }

    /**
     * A controller action's URL, root-relative so a page cached under one host
     * name still posts to the host it was loaded from. Built by Craft, so it
     * keeps a subfolder install's path and a custom actionTrigger.
     */
    public function actionPath(string $action): string
    {
        return $this->rootRelative(UrlHelper::actionUrl($action));
    }

    private function rootRelative(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);

        return is_string($query) && $query !== '' ? $path . '?' . $query : $path;
    }
}
