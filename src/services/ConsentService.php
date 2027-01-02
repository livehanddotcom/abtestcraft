<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\helpers\Json;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Rules;

/**
 * Consent mode: when "Require consent" is on, only visitors who've given
 * consent take part in tests. Everyone else sees the control, gets no
 * cookies and isn't counted.
 *
 * Consent comes from any of:
 * - Google Consent Mode: the page script watches the dataLayer's `consent`
 *   commands and records the choice in ABTestCraft's own cookie, which the
 *   server reads on the next tested page view
 * - a consent banner's own cookie (Cookiebot, CookieYes, Complianz,
 *   OneTrust, or a custom cookie), read on the server
 * - `ABTestCraft.setConsent(true|false)` in JavaScript
 *
 * An explicit "no" in ABTestCraft's cookie wins, so withdrawing consent
 * through Consent Mode or setConsent(false) takes effect even if a banner
 * cookie is stale.
 */
class ConsentService extends Component
{
    /** ABTestCraft's own record of the visitor's choice: "1" or "0" */
    public const CONSENT_COOKIE = '_abtestcraft_consent';

    /**
     * Consent banners whose own first-party cookie the server can read. The
     * check for each is in bannerGrants(). Formats from the vendors' docs:
     * - Cookiebot `CookieConsent`: `{...,statistics:true,...}`, or `-1` where
     *   consent isn't required (treated as granted)
     * - CookieYes `cookieyes-consent`: `...,analytics:yes,...`
     * - Complianz `cmplz_statistics` (`cmplz_rt_statistics` on a multisite
     *   root): `allow` or `deny`
     * - OneTrust `OptanonConsent`: `...&groups=C0001:1,C0002:1&...`; the
     *   performance group is C0002 by default but configurable per account
     * - CookieConsent (orestbida, v3) `cc_cookie`: JSON with a `categories`
     *   list; "analytics" by convention
     * Banners that keep consent in localStorage (Usercentrics, CookieConsent
     * with useLocalStorage) can't be read by the server: use Google Consent
     * Mode or ABTestCraft.setConsent() for those.
     */
    public const BANNER_PRESETS = [
        'cookiebot' => 'Cookiebot',
        'cookieyes' => 'CookieYes',
        'complianz' => 'Complianz',
        'onetrust' => 'OneTrust',
        'cookieconsent' => 'CookieConsent (orestbida)',
    ];

    /**
     * Whether consent is required at all
     */
    public function isRequired(): bool
    {
        return ABTestCraft::getInstance()->getSettings()->requireConsent;
    }

    /**
     * Whether the current visitor can take part in tests
     */
    public function hasConsent(): bool
    {
        if (!$this->isRequired()) {
            return true;
        }

        $own = $_COOKIE[self::CONSENT_COOKIE] ?? null;
        if ($own === '0') {
            return false;
        }
        if ($own === '1') {
            // A banner's later "no" withdraws it (R15-C2)
            return !$this->bannerSaysNo();
        }

        return $this->bannerCookieGrantsConsent();
    }

    /**
     * Whether the visitor said no: ABTestCraft's own cookie records a "no", or
     * a banner's cookie records a choice without analytics. Different from no
     * record at all: Safari deletes cookies set by JavaScript (ABTestCraft's
     * and most banners') after 7 days, so a returning visitor who consented
     * has none until the banner sends their choice again (R13-C1).
     */
    public function hasWithdrawnConsent(): bool
    {
        if (!$this->isRequired() || $this->hasConsent()) {
            return false;
        }
        if (($_COOKIE[self::CONSENT_COOKIE] ?? null) === '0') {
            return true;
        }

        return $this->bannerSaysNo();
    }

    /**
     * Whether a banner's cookie records a choice without analytics, and none records one with it
     */
    private function bannerSaysNo(): bool
    {
        if ($this->bannerCookieGrantsConsent()) {
            return false;
        }
        $settings = ABTestCraft::getInstance()->getSettings();
        $presets = match ($settings->consentCookie) {
            'auto' => array_keys(self::BANNER_PRESETS),
            'custom', 'none' => [],
            default => [$settings->consentCookie],
        };
        foreach ($presets as $preset) {
            if ($this->bannerDenies($preset)) {
                return true;
            }
        }
        if ($settings->consentCookie === 'custom' && $settings->consentCookieName !== '') {
            // Present without the value that means yes
            return $this->customCookie() !== null;
        }

        return false;
    }

    /**
     * Without consent, remove ABTestCraft's tracking cookies (for visitors
     * who were in a test and then withdrew consent). The consent cookie
     * itself stays: it records the "no". Only when they said no: with no
     * record of a choice either way, they're left as they are (and still not
     * counted until there is one) (R13-C1).
     */
    public function removeCookiesWithoutConsent(): void
    {
        if ($this->isRequired() && $this->hasWithdrawnConsent()) {
            $this->removeCookies();
        }
    }

    /**
     * The same for someone who got them just now, without having been asked: from a copy of a page that was made before
     * the site began to require consent (cloudflare\Copies)
     */
    public function removeCookies(): void
    {
        if (headers_sent()) {
            return;
        }

        // Their carts are no longer linked to them either
        $visitorId = $_COOKIE[AssignmentService::VISITOR_ID_COOKIE] ?? null;
        if (is_string($visitorId) && $visitorId !== '') {
            ABTestCraft::getInstance()->assignment->forgetPendingVisit();
            ABTestCraft::getInstance()->commerce->forgetVisitor($visitorId);
        }

        $request = Craft::$app->getRequest();
        $secure = $request->getIsSecureConnection();
        foreach (array_keys($_COOKIE) as $name) {
            // The consent cookie stays when it records the "no". A "yes" a banner has since overruled goes, so the
            // page script agrees (R15-C2).
            $kept = $name === self::CONSENT_COOKIE && $_COOKIE[$name] !== '1';
            if (!is_string($name) || !str_starts_with($name, '_abtestcraft_') || $kept) {
                continue;
            }
            if ($name === Rules::COOKIE) {
                // Each tested page has its own: this page's. The others do nothing without the marker cookie, which
                // goes too, and end by themselves within days.
                ABTestCraft::getInstance()->cloudflareCopies->take($request->getUrl());
            } else {
                setcookie($name, '', [
                    'expires' => time() - 3600,
                    'path' => '/',
                    'secure' => $secure,
                    'samesite' => 'Lax',
                ]);
            }
            unset($_COOKIE[$name]);
        }
    }

    /**
     * JavaScript for the cache-safe page script: records Google Consent Mode
     * choices in ABTestCraft's consent cookie and adds
     * `ABTestCraft.setConsent()`. Identical for every visitor. Empty when
     * consent isn't required.
     *
     * Only `update` commands (the visitor's choice) and a `default` of
     * "granted" are recorded. Banners send `default: denied` on every page
     * before re-sending the stored choice as an update; treating that default
     * as a "no" would briefly withdraw consent, and the page-visit beacon
     * firing in that moment would remove a consenting visitor's cookies.
     *
     * A `default` of "granted" counts only when no choice is stored yet, and
     * only when the page sets no default for a region (R14-C1): with
     * `default: denied` for the EU and `default: granted` everywhere else,
     * the script can't tell where the visitor is, so it waits for the
     * visitor's choice.
     *
     * Withdrawing consent asks the server to remove the visitor's cookies
     * there and then (the visitor ID and the test cookies are HttpOnly: the
     * script can't), half a second later in case the banner corrects itself.
     * The marker cookie stays until the server has, so if they leave first,
     * the next page's beacon does it (R14-C2, R18-A2).
     *
     * The head script remembers the length of the dataLayer at the last early setConsent() call. Only later
     * updates can supersede the choice. If the queue has shifted, find its former last item by reference.
     * Regional defaults still apply to the whole page.
     *
     * With Turbo or htmx it runs again for each page, in the same document,
     * where the first one still listens. Reading the whole dataLayer again
     * brought back a "yes" the visitor had withdrawn since (R20-L2).
     *
     * @param string|null $endpoint A fixed stand-in for the page-visit endpoint, for comparing the script itself
     */
    public function getConsentScript(?string $endpoint = null): string
    {
        if (!$this->isRequired()) {
            return '';
        }

        $settings = ABTestCraft::getInstance()->getSettings();
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $cookie = Json::encode(self::CONSENT_COOKIE, $flags);
        $signal = Json::encode($settings->consentModeSignal, $flags);
        $maxAge = max(1, $settings->cookieDuration) * 86400;
        $banner = $this->getBannerCheckScript();
        $marker = AssignmentService::MARKER_COOKIE;
        $endpoint ??= ABTestCraft::getInstance()->pageVisits->actionPath('abtestcraft/track/page');
        $url = Json::encode($endpoint, $flags | JSON_UNESCAPED_SLASHES);

        return <<<JS
<script>(function(){
var C={$cookie},S={$signal};
function statistics(){var v=ck('cmplz_statistics');return v===null?ck('cmplz_rt_statistics'):v;}
function banner(){{$banner}}
function clearChoice(){document.cookie=C+'=;path=/;max-age=0';}
function set(v,byDefault){
if(v&&banner()===false){if(!byDefault){clearChoice();}return;}
var c=C+'='+(v?'1':'0')+';path=/;max-age={$maxAge};SameSite=Lax';
if(location.protocol==='https:'){c+=';Secure';}document.cookie=c;
if(v&&!byDefault&&A._rememberFirst){A._rememberFirst();}
if(!v){document.cookie='_abtestcraft_first=;path=/;max-age=0';setTimeout(gone,500);}}
function gone(){if(ck(C)!=='0'||ck('{$marker}')!=='1'||document.prerendering||!window.fetch){return;}
var d=new FormData();d.append('url',location.href);
fetch({$url},{method:'POST',body:d,credentials:'same-origin',keepalive:true}).catch(function(){});}
function ck(n){var a=document.cookie.split(';');for(var i=0;i<a.length;i++){var p=a[i].replace(/^\s+/,'');
if(p.indexOf(n+'=')===0){var v=p.substring(n.length+1);
try{return decodeURIComponent(v);}catch(e){return v;}}}return null;}
var A=window.ABTestCraft=window.ABTestCraft||{};A.setConsent=function(v){set(!!v);};
var last=A._consentAfter;delete A._consentAfter;
if(typeof A._consent==='boolean'){set(A._consent);delete A._consent;}
A.hasConsent=function(){var o=ck(C);if(o==='0'){return false;}var b=banner();
if(b===false&&o==='1'){clearChoice();}
return b===null?o==='1':b;};
if(!S||(A._dl&&A._dl===window.dataLayer)){return;}
var R=false,D=false;
function ours(a){return a&&a[0]==='consent'&&a[2]&&typeof a[2][S]==='string';}
function seen(a){if(!ours(a)){return;}var g=a[2][S]==='granted';
if(a[1]==='update'){D=false;set(g);return;}if(a[1]!=='default'){return;}
if(a[2].region!=null){if(!R){R=true;if(D){D=false;clearChoice();}}return;}
if(g&&!R&&ck(C)===null){D=true;set(true,true);}}
var dl=A._dl=window.dataLayer=window.dataLayer||[];
for(var i=0;i<dl.length;i++){if(ours(dl[i])&&dl[i][1]==='default'&&dl[i][2].region!=null){R=true;}}
var start=last?last[0]:0;
if(last&&dl[start-1]!==last[1]){start=dl.indexOf(last[1])+1;}
for(i=start;i<dl.length;i++){seen(dl[i]);}
var p=dl.push;dl.push=function(){for(var j=0;j<arguments.length;j++){seen(arguments[j]);}
return p.apply(dl,arguments);};
})();</script>
JS;
    }

    /**
     * Mirror bannerGrants() and bannerDenies() in the page script. Null means no
     * choice yet, so a Google or API grant still applies. A refusal overrides it.
     */
    private function getBannerCheckScript(): string
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $group = Json::encode($settings->consentOneTrustGroup, $flags);

        $checks = [
            'cookiebot' => "(function(v){return v!==null&&(v==='-1'||v.indexOf('statistics:true')!==-1);})"
                . "(ck('CookieConsent'))",
            'cookieyes' => "/(?:^|,)analytics:yes(?:,|\$)/.test(ck('cookieyes-consent')||'')",
            'complianz' => "statistics()==='allow'",
            'onetrust' => "(function(v,g){return v!==null&&(','+v.replace(/[&=]/g,',')+',')"
                . ".indexOf(','+g+':1,')!==-1;})(ck('OptanonConsent'),{$group})",
            'cookieconsent' => "(function(v){try{var d=JSON.parse(v);"
                . "return !!d&&Array.isArray(d.categories)&&d.categories.indexOf('analytics')!==-1;"
                . "}catch(e){return false;}})"
                . "(ck('cc_cookie'))",
        ];

        $denials = [
            'cookiebot' => "ck('CookieConsent')!==null",
            'cookieyes' => "/(?:^|,)action:yes(?:,|$)/.test(ck('cookieyes-consent')||'')",
            'complianz' => "statistics()==='deny'",
            'onetrust' => "/(?:^|&)interactionCount=[1-9]/.test(ck('OptanonConsent')||'')",
            'cookieconsent' => "ck('cc_cookie')!==null",
        ];
        if ($settings->consentCookie === 'custom') {
            if ($settings->consentCookieName === '') {
                return 'return null;';
            }
            $name = Json::encode($settings->consentCookieName, $flags);
            $value = Json::encode($settings->consentCookieValue, $flags);
            return "var v=ck({$name});return v===null?null:({$value}===''||v.indexOf({$value})!==-1);";
        }

        $mode = $settings->consentCookie;
        $yes = $mode === 'auto' ? implode('||', $checks) : ($checks[$mode] ?? 'false');
        $no = $mode === 'auto' ? implode('||', $denials) : ($denials[$mode] ?? 'false');
        return "if({$yes}){return true;}return {$no}?false:null;";
    }

    private function bannerCookieGrantsConsent(): bool
    {
        $settings = ABTestCraft::getInstance()->getSettings();

        if ($settings->consentCookie === 'auto') {
            foreach (array_keys(self::BANNER_PRESETS) as $preset) {
                if ($this->bannerGrants($preset)) {
                    return true;
                }
            }
            return false;
        }

        return match ($settings->consentCookie) {
            'custom' => $this->customCookieGrants(),
            'none' => false,
            default => $this->bannerGrants($settings->consentCookie),
        };
    }

    /**
     * Whether a consent banner's cookie says analytics/statistics consent was given
     */
    public function bannerGrants(string $preset): bool
    {
        $cookie = fn(string $name): ?string => is_string($_COOKIE[$name] ?? null)
            ? rawurldecode($_COOKIE[$name])
            : null;

        switch ($preset) {
            case 'cookiebot':
                $value = $cookie('CookieConsent');
                return $value !== null && ($value === '-1' || str_contains($value, 'statistics:true'));
            case 'cookieyes':
                $value = $cookie('cookieyes-consent');
                return $value !== null && preg_match('/(?:^|,)analytics:yes(?:,|$)/', $value) === 1;
            case 'complianz':
                return ($cookie('cmplz_statistics') ?? $cookie('cmplz_rt_statistics')) === 'allow';
            case 'onetrust':
                $value = $cookie('OptanonConsent');
                $group = preg_quote(ABTestCraft::getInstance()->getSettings()->consentOneTrustGroup, '/');
                return $value !== null && preg_match("/(?:^|[=,]){$group}:1(?:[,&]|$)/", $value) === 1;
            case 'cookieconsent':
                $value = $cookie('cc_cookie');
                $data = $value !== null ? json_decode($value, true) : null;
                return is_array($data) && in_array('analytics', (array) ($data['categories'] ?? []), true);
            default:
                return false;
        }
    }

    /**
     * Whether a banner's cookie records a choice made without analytics (not
     * just the defaults some banners store before the visitor chooses)
     */
    private function bannerDenies(string $preset): bool
    {
        $cookie = fn(string $name): ?string => is_string($_COOKIE[$name] ?? null)
            ? rawurldecode($_COOKIE[$name])
            : null;
        if ($this->bannerGrants($preset)) {
            return false;
        }

        return match ($preset) {
            // Set once the visitor chooses
            'cookiebot' => $cookie('CookieConsent') !== null,
            'cookieconsent' => $cookie('cc_cookie') !== null,
            'complianz' => ($cookie('cmplz_statistics') ?? $cookie('cmplz_rt_statistics')) === 'deny',
            // Also stored before a choice: only once the visitor acted
            'cookieyes' => preg_match('/(?:^|,)action:yes(?:,|$)/', (string) $cookie('cookieyes-consent')) === 1,
            'onetrust' => preg_match('/(?:^|&)interactionCount=[1-9]/', (string) $cookie('OptanonConsent')) === 1,
            default => false,
        };
    }

    private function customCookieGrants(): bool
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $value = $this->customCookie();
        if ($value === null) {
            return false;
        }

        return $settings->consentCookieValue === ''
            || str_contains(rawurldecode($value), $settings->consentCookieValue);
    }

    /**
     * The custom consent cookie's value. PHP stores a cookie whose name has a dot in it (site.consent) under an
     * underscore (site_consent), so it's looked up both ways (R15-C1).
     */
    private function customCookie(): ?string
    {
        $name = ABTestCraft::getInstance()->getSettings()->consentCookieName;
        if ($name === '') {
            return null;
        }
        $value = $_COOKIE[$name] ?? $_COOKIE[strtr($name, '.', '_')] ?? null;

        return is_string($value) ? $value : null;
    }
}
