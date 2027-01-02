<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\web\Request;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;

/**
 * Decides which requests take part in tests.
 *
 * Previews, known bots, (by default) people logged in with control panel
 * access and (in consent mode) visitors without consent see the control and
 * aren't assigned or counted. Without this,
 * crawlers (which don't keep cookies) became a new visitor on every request,
 * and editors checking their own pages skewed the results.
 *
 * People with control panel access can still see a variant on the real page
 * with `?abtestcraft=variant` (or `=control`); those views aren't counted.
 */
class VisitorFilterService extends Component
{
    /** Query parameter editors use to preview a variant on the tested page */
    public const PREVIEW_PARAM = 'abtestcraft';

    /** The plugin's own requests to the site (cloudflare\Probe): nobody's visit, whatever the settings say */
    public const OWN_AGENT = 'ABTestCraft check (bot)';

    /** The same where Cloudflare has to take them for a visitor's (cloudflare\NewVisitorRules) */
    public const OWN_AGENT_AS_VISITOR = 'ABTestCraft check';

    /**
     * User agents of crawlers, link previewers, monitoring, automation and
     * HTTP libraries. Matched case-insensitively anywhere in the user agent.
     * "bot" as a word catches Googlebot, Slackbot, TelegramBot, Discordbot and
     * the like; Cubot (a phone brand) is excluded from that. Search engines'
     * own browsers and apps (DuckDuckGo's, Baidu's, Sogou's) are real visitors:
     * their crawlers are caught by "bot" or "spider".
     */
    private const BOT_PATTERN = '/(?<!cu)bot\b|bot\/|crawl|spider|slurp|scrape|archiver|headless|phantomjs'
        . '|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|statuscake|site24x7|datadog|newrelic'
        . '|health.?(?:check|probe)|googlehc\/|envoy\/hc|load.?balancer.?agent|kube-probe'
        . '|siteimprove|sitebulb|prerender|google-read-aloud|google favicon'
        . '|facebookexternalhit|facebookcatalog|embedly|quora link preview|outbrain|vkshare'
        . '|whatsapp\/|skypeuripreview|bingpreview|preview|cardyb|iframely|google-pagerenderer|mastodon\/'
        . '|validator|w3c_|feedfetcher|feedly|rss|curl\/|wget|python|httpclient|http_client|go-http'
        . '|java\/|okhttp|axios|node-fetch|undici|guzzle|libwww|perl|ruby|php\/|postman|insomnia'
        . '|gptbot|chatgpt|claude|anthropic|perplexity|bytespider|ccbot|cohere|amazonbot|applebot'
        . '|yandex|exabot|ia_archiver|semrush|ahrefs|mj12|dotbot|petalbot'
        . '|google-inspectiontool|googleother|adsbot|mediapartners|apis-google|blitz/i';

    private ?bool $excluded = null;

    /**
     * Whether the current request should be left out of tests: shown the
     * control, not assigned, and not counted.
     */
    public function shouldExcludeRequest(): bool
    {
        return $this->excluded ??= $this->isPreviewRequest()
            || $this->isHeadRequest()
            || $this->isBot()
            || $this->isExcludedControlPanelUser()
            || !ABTestCraft::getInstance()->consent->hasConsent();
    }

    /**
     * Live Preview, shared preview links and other token requests
     */
    public function isPreviewRequest(): bool
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request) {
            return false;
        }

        return $request->getIsPreview() || $request->getToken() !== null;
    }

    /**
     * A HEAD request (link checkers, monitors, some link previews): it asks
     * for the headers only, so nobody sees the page
     */
    public function isHeadRequest(): bool
    {
        $request = Craft::$app->getRequest();

        return $request instanceof Request && $request->getIsHead();
    }

    /**
     * A browser fetching or rendering the page ahead of a possible visit:
     * speculation rules (prefetch and prerender), `<link rel="prefetch">`,
     * the address bar's prerender, and older browsers' prefetch headers; or a
     * script doing so when the mouse is over a link (Turbo, htmx's preload
     * extension). The visitor may never open the page.
     */
    public function isPrefetchRequest(): bool
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request) {
            return false;
        }
        $headers = $request->getHeaders();
        if ($headers->get('HX-Preloaded') !== null || $this->isTurboPrefetchRequest()) {
            return true;
        }
        foreach (['Sec-Purpose', 'Purpose', 'X-Purpose', 'X-Moz'] as $name) {
            $value = strtolower((string) $headers->get($name, ''));
            if (str_contains($value, 'prefetch') || str_contains($value, 'prerender') || $value === 'preview') {
                return true;
            }
        }

        return false;
    }

    /**
     * Turbo's prefetch (on by default since Turbo 8): whatever answer it gets
     * is what it shows if the visitor clicks the link, with no other request
     */
    public function isTurboPrefetchRequest(): bool
    {
        $request = Craft::$app->getRequest();

        return $request instanceof Request
            && str_contains(strtolower((string) $request->getHeaders()->get('X-Sec-Purpose', '')), 'prefetch');
    }

    /**
     * Whether the request comes from a known bot (when bot filtering is on).
     * An empty user agent counts as a bot: browsers always send one.
     */
    public function isBot(?string $userAgent = null): bool
    {
        if ($userAgent === null) {
            $request = Craft::$app->getRequest();
            if (!$request instanceof Request) {
                return false;
            }
            $userAgent = (string) $request->getUserAgent();
        }
        $isOwn = in_array($userAgent, [self::OWN_AGENT, self::OWN_AGENT_AS_VISITOR], true);
        if ($isOwn || !ABTestCraft::getInstance()->getSettings()->excludeBots) {
            return $isOwn;
        }

        return trim($userAgent) === '' || preg_match(self::BOT_PATTERN, $userAgent) === 1;
    }

    /**
     * Whether the visitor is logged in with control panel access and those
     * users are excluded
     */
    public function isExcludedControlPanelUser(): bool
    {
        return ABTestCraft::getInstance()->getSettings()->excludeControlPanelUsers
            && $this->isControlPanelUser();
    }

    /**
     * The variant a control panel user asked to preview with
     * `?abtestcraft=variant|control`, or null
     */
    public function getEditorPreviewVariant(?Test $test = null): ?string
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request) {
            return null;
        }

        $variant = $request->getQueryParam(self::PREVIEW_PARAM);
        if (!in_array($variant, [Test::VARIANT_CONTROL, ...Variant::KEYS], true) || !$this->isControlPanelUser()) {
            return null;
        }
        // A test's variant only for someone who may see it in Craft: a draft is unpublished content, and control
        // panel access alone doesn't let someone open another person's draft or an entry in a section they can't
        // view (R16-J3-F4)
        if ($test !== null && $variant !== Test::VARIANT_CONTROL) {
            $entry = $test->getVariantEntry($variant);
            $user = Craft::$app->getUser()->getIdentity();
            if ($entry === null || $user === null || !Craft::$app->getElements()->canView($entry, $user)) {
                return null;
            }
        }

        return $variant;
    }

    private function isControlPanelUser(): bool
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request) {
            return false;
        }

        // Reads the session only when the visitor already has a session
        // cookie, so anonymous visitors don't get a session started
        $user = Craft::$app->getUser()->getIdentity();
        if ($user === null) {
            return false;
        }

        // An editor using "Log in as" to see the site as a customer is still an editor (R16-G4)
        return $user->can('accessCp') || (bool) $this->impersonator()?->can('accessCp');
    }

    /**
     * Who is using "Log in as", if the signed-in user is being impersonated
     */
    protected function impersonator(): ?\craft\elements\User
    {
        try {
            $userService = Craft::$app->getUser();
            if (method_exists($userService, 'getImpersonator')) {
                return $userService->getImpersonator(); // Craft 5.6+
            }
            $id = Craft::$app->getSession()->get(\craft\elements\User::IMPERSONATE_KEY);

            return $id ? \craft\elements\User::find()->id((int) $id)->status(null)->one() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
