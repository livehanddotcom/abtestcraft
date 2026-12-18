<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\elements\db\EagerLoadPlan;
use craft\elements\db\ElementQuery;
use craft\elements\db\EntryQuery;
use craft\events\TemplateEvent;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\models\Section;
use craft\web\Request;
use craft\web\Response;
use yii\base\Event;
use livehand\abtestcraft\models\ShareLink;
use livehand\abtestcraft\helpers\VisitorGroups;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\FormAnswer;
use livehand\abtestcraft\helpers\PageLocalized;
use livehand\abtestcraft\helpers\PrivatePage;
use livehand\abtestcraft\helpers\VisitorRequest;

/**
 * Routing service - handles template/content swapping for split tests
 */
class RoutingService extends Component
{
    private ?Test $activeTest = null;
    private ?string $activeVariant = null;

    /**
     * The ended test whose winner is shown on this page, for the template functions only: nothing is tracked
     */
    private ?Test $servedTest = null;

    /** Set (with a test's ID) once a template has asked which version is shown (StateService) */
    public const TEMPLATE_USE_KEY = 'templateUse.';
    private bool $isCascaded = false;
    private ?array $cascadeInfo = null;
    private ?Entry $controlEntry = null;
    private ?Entry $variantParent = null;
    private bool $isEditorPreview = false;
    /** @var \WeakMap<Entry, int>|null variant entries shown in an original's place, with the original's ID */
    private ?\WeakMap $inPlaceOf = null;
    /** @var \WeakMap<Entry, Entry>|null variant entries and drafts shown in a page's place, with the page */
    private ?\WeakMap $pageOf = null;

    /**
     * Set when the page was opened with a preview link: state 'ok' (with the
     * test, the version shown and whether the variant entry is missing) or
     * 'invalid' (expired, revoked, or not for this page)
     *
     * @var array{state: string, test?: Test, version?: string, variantMissing?: bool}|null
     */
    private ?array $clientPreview = null;

    /**
     * Variant entries loaded for this page, by test and version (a page asks for the same one several times)
     *
     * @var array<string, Entry|null>
     */
    private array $variantEntries = [];

    /**
     * Handle the before render event to swap content if needed
     *
     * @param array{control: bool, descendant: bool, variant: bool}|null $roles How the page takes part in live tests
     *        (TestsService::getLiveRolesForEntry()), when already known: a page that's neither a test's original page
     *        nor below one needs no other lookups
     */
    public function handleBeforeRender(TemplateEvent $event, ?array $roles = null): void
    {
        $this->variantEntries = [];

        // Only process front-end requests
        if (Craft::$app->getRequest()->getIsCpRequest()) {
            return;
        }

        // Get the matched element
        $element = Craft::$app->getUrlManager()->getMatchedElement();

        if (!$element instanceof Entry) {
            return;
        }

        // A preview link (any test status) decides the page on its own
        $request = Craft::$app->getRequest();
        if ($request instanceof Request && $request->getQueryParam(ShareLinksService::PREVIEW_PARAM) !== null) {
            $this->handleClientPreview($event, $element, $request);
            return;
        }

        $this->isCascaded = false;
        $this->cascadeInfo = null;

        // In no running test, and showing no test's winner: nothing to do
        if ($roles !== null && !$roles['control'] && !$roles['descendant']) {
            return;
        }

        // Check if there's an active test for this entry (direct match)
        $test = ABTestCraft::getInstance()->tests->getTestByControlEntryId(
            $element->id,
            $element->siteId
        );

        // If no direct test, check if this is a descendant of a tested entry (cascade)
        if (!$test || !$test->isRunning()) {
            $cascadeInfo = ABTestCraft::getInstance()->cascade->getCascadeInfo(
                $element->id,
                $element->siteId
            );

            if ($cascadeInfo) {
                $test = ABTestCraft::getInstance()->tests->getTestById($cascadeInfo['testId']);
                if ($test && $test->isRunning()) {
                    $this->isCascaded = true;
                    $this->cascadeInfo = $cascadeInfo;
                } else {
                    $test = null;
                }
            }
        }

        // (Nor for a page a queue job renders, to store or send, while a visitor's browser runs the queue: it isn't
        // that visitor's, so it's the original, and nobody is counted. R19-Q4)
        if (!$test || !$test->isRunning() || VisitorRequest::inJob()) {
            // No running test here: the page may be showing a finished
            // test's winning variant to everyone
            $this->showServedWinner($event, $element);
            return;
        }

        $pageCache = ABTestCraft::getInstance()->pageCache;

        // The response depends on the visitor's variant cookie, so it must
        // never be stored in a shared/full-page cache (Blitz, CDN, proxy)
        $pageCache->excludeCurrentRequest();

        // Blitz's cache generator isn't a real visitor: render the control
        // without assigning a variant, setting cookies, or counting an impression
        if ($pageCache->isCacheGeneratorRequest()) {
            return;
        }

        // Without its variant entry (trashed, or not on this site) a test can't
        // show the variant, and counting visitors as "variant" while they see
        // the original would corrupt the results
        foreach ($test->getActiveVersionKeys() as $key) {
            if (Variant::isVariantKey($key) && !$this->variantEntry($test, $key)) {
                Craft::warning(
                    "Test '{$test->handle}' is running but the entry for {$key} is missing; nobody is assigned",
                    __METHOD__
                );
                return;
            }
        }

        $filter = ABTestCraft::getInstance()->visitorFilter;

        // A browser fetching the page ahead of a visit that may never come
        // (speculation rules, prefetch links, the address bar's prerender):
        // refuse it, so nobody is assigned or counted for a page they didn't
        // see. Browsers drop a prefetch that isn't a success and load the page
        // normally if the visitor does open it, and that visit counts.
        // (Turbo fetching part of the page for a frame, for someone in the test
        // already: their version, not counted again. Refused, a click on a
        // frame's link loaded the whole page: R20-L4.)
        $isFramePrefetch = $filter->isTurboPrefetchRequest()
            && Craft::$app->getRequest()->getHeaders()->get('Turbo-Frame') !== null
            && ABTestCraft::getInstance()->assignment->getVisitorVariant($test) !== null;
        if ($filter->isPrefetchRequest() && !$isFramePrefetch) {
            $this->refusePrefetch();
            return;
        }

        $previewVariant = $filter->getEditorPreviewVariant($test);

        if ($previewVariant !== null) {
            // An editor previewing a variant: shown, not assigned or counted
            $variant = $previewVariant;
            $this->isEditorPreview = true;
        } elseif ($filter->shouldExcludeRequest()) {
            // Previews, bots, control panel users and visitors without consent
            // see the control, with no assignment, cookies or impression.
            // Visitors who withdrew consent also lose their cookies.
            ABTestCraft::getInstance()->consent->removeCookiesWithoutConsent();
            return;
        } else {
            // Nobody joins on a page shown in answer to a form they sent (its errors, its next step): someone who had
            // just accepted cookies there saw the original until then. It could turn into the variant in the middle of
            // the form, without what they had filled in, and their conversion counted for it (R24-JZ-1, KA-1)
            // The same when the form answers with a redirect, and on a page below the tested one that's the test's own
            // goal: who comes there first has seen neither version, and counted as converted at once (R25-LB-1, LB-2)
            $isPost = Craft::$app->getRequest()->getIsPost();
            $isFormAnswer = !$isPost && FormAnswer::isFor($test);
            if ($isFormAnswer) {
                FormAnswer::consume();
            }
            $mayJoin = !$isPost
                && !$isFormAnswer
                && !($this->isCascaded && ABTestCraft::getInstance()->pageVisits->isGoalPage($test));
            $variant = ABTestCraft::getInstance()->assignment->getOrAssignVariant($test, true, $mayJoin);
            if ($variant === null) {
                // The test is limited to some visitors and this one isn't one
                // of them (or may not join on this page): the original page, with
                // no cookie or count (the page stays out of shared caches, as
                // matching visitors get another version at the same address)
                return;
            }
        }

        // A variant the safety guardrail switched off: its visitors see the
        // original from then on, and aren't counted any more (its results stay
        // as they were when it was switched off)
        if (!$this->isEditorPreview && !$test->isVersionActive($variant)) {
            return;
        }

        // Store for later use (tracking, SEO, Twig helpers)
        $this->activeTest = $test;
        $this->activeVariant = $variant;

        // Handle based on whether this is a direct test or cascaded
        if (Variant::isVariantKey($variant)) {
            if ($this->isCascaded) {
                // Cascaded page - visitor is on a child page of a tested parent: its parent is
                // the visitor's own variant entry
                $this->variantParent = $this->variantEntry($test, $variant);

                // Automatically override entry.parent to return variant parent
                // This makes {{ entry.parent }} work without template changes
                if ($this->variantParent) {
                    $depth = (int) $this->cascadeInfo['depth'];
                    $this->overrideTestedPageAsParent($element, $this->variantParent, $depth);
                }
            } else {
                // Direct test - swap to variant entry
                $this->controlEntry = $element;
                $this->swapToVariant($event, $test, $variant);
            }
        }

        if (!$this->isEditorPreview && !$isFramePrefetch) {
            $this->countOncePageIsShown($test, $variant);
        }
    }

    /** @var array{0: Test, 1: string}|null The visitor's view of a tested page, not counted yet */
    private ?array $uncountedView = null;

    /** @var array<int, true> Tests whose view this request counted already */
    private array $countedViews = [];

    private bool $watchingResponse = false;

    /**
     * The view counts once the page has rendered: its template can still send the visitor elsewhere or turn them
     * away (`{% requireLogin %}`, `{% redirect %}`, `{% exit 404 %}`), and people who never saw the page were counted
     * (R20-JL-1). Then nothing renders after this, and the response goes out with the view still uncounted.
     */
    private function countOncePageIsShown(Test $test, string $variant): void
    {
        $this->uncountedView = [$test, $variant];
        if (!$this->watchingResponse) {
            $this->watchingResponse = true;
            Event::on(\yii\web\Response::class, Response::EVENT_BEFORE_SEND, fn() => $this->leaveViewUncounted());
            // A template that stops with a plain `{% exit %}` ends PHP while the response is being prepared, after that
            // event: what it showed until then is what the page is (R21-R-A)
            register_shutdown_function(fn() => $this->settleViewAtExit());
        }
    }

    /**
     * The request ended in the middle of the page: its view is still waiting only if nothing else settled it
     */
    public function settleViewAtExit(): void
    {
        if ($this->uncountedView !== null) {
            FailOpen::run('Counting a view of a page that ended early', fn() => $this->countView());
        }
    }

    /**
     * The tested page has rendered: count the view, unless its template answered with a redirect or an error. Once
     * per request, however many page templates it renders.
     */
    public function countView(): void
    {
        $response = Craft::$app->getResponse();
        $isTurnedAway = ($response instanceof Response && $response->getStatusCode() >= 300)
            || Craft::$app->getErrorHandler()->exception !== null;
        if ($this->uncountedView === null || $isTurnedAway) {
            $this->leaveViewUncounted();
            return;
        }
        [$test, $variant] = $this->uncountedView;
        $this->uncountedView = null;
        ABTestCraft::getInstance()->assignment->countNewVisitors();
        if (!isset($this->countedViews[(int) $test->id])) {
            $this->countedViews[(int) $test->id] = true;
            ABTestCraft::getInstance()->tracking->recordImpression($test, $variant);
        }
    }

    /**
     * The visitor didn't see the page: a new one isn't in the test yet
     */
    public function leaveViewUncounted(): void
    {
        $this->uncountedView = null;
        ABTestCraft::getInstance()->assignment->forgetUncountedVisitors();
    }

    /**
     * A page opened with a preview link: show the version the link asks for,
     * without assigning, tracking or counting the visitor, whatever the
     * test's status (so a client can approve a variant before it starts).
     * A link that's expired, revoked or for another page shows the page
     * everyone sees, also uncounted, with a note saying so.
     */
    private function handleClientPreview(TemplateEvent $event, Entry $element, Request $request): void
    {
        $plugin = ABTestCraft::getInstance();

        // Never cache it, keep it out of search engines, and don't send the
        // token to other sites in the Referer header. The headers are set again
        // once the response is final: SEO plugins replace X-Robots-Tag.
        $plugin->pageCache->excludeCurrentRequest();
        $robots = ['name' => 'robots', 'content' => 'noindex, nofollow'];
        Craft::$app->getView()->registerMetaTag($robots, 'abtestcraft-robots');
        Event::on(Response::class, Response::EVENT_AFTER_PREPARE, function (Event $event) {
            if ($event->sender instanceof Response) {
                $event->sender->getHeaders()
                    ->set('X-Robots-Tag', 'noindex, nofollow')
                    ->set('Referrer-Policy', 'no-referrer');
            }
        });
        PrivatePage::protect(false);

        $token = $request->getQueryParam(ShareLinksService::PREVIEW_PARAM);
        [$link, $test] = $plugin->shareLinks->findValid($token, ShareLink::TYPE_PREVIEW) ?? [null, null];
        $isThisPage = $test
            && (int) $test->controlEntryId === (int) $element->id
            && (int) $test->siteId === (int) $element->siteId;
        if (!$isThisPage) {
            $this->clientPreview = ['state' => 'invalid'];
            $this->showServedWinner($event, $element);
            return;
        }

        // Any of the test's versions (the first variant when none or an unknown one is asked for)
        $asked = $request->getQueryParam(ShareLinksService::VERSION_PARAM);
        $version = is_string($asked) && in_array($asked, $test->getVersionKeys(), true)
            ? $asked
            : ($test->getVariantKeys()[0] ?? Test::VARIANT_CONTROL);
        $variantMissing = Variant::isVariantKey($version) && !$test->getVariantEntry($version);
        if ($variantMissing) {
            $version = Test::VARIANT_CONTROL;
        }

        if (Variant::isVariantKey($version)) {
            $this->controlEntry = $element;
            $this->swapToVariant($event, $test, $version);
        }

        // Like an editor preview: Twig helpers know the version, nothing is tracked
        $this->activeTest = $test;
        $this->activeVariant = $version;
        $this->isEditorPreview = true;
        $this->clientPreview = [
            'state' => 'ok',
            'test' => $test,
            'version' => $version,
            'variantMissing' => $variantMissing,
        ];

        $plugin->shareLinks->markUsed($link);
    }

    /**
     * Whether the page was opened with a valid preview link
     */
    public function isClientPreview(): bool
    {
        return ($this->clientPreview['state'] ?? null) === 'ok';
    }

    /**
     * The bar shown on pages opened with a preview link: which version this
     * is, a switch between the two, and a note that the view isn't counted.
     * Rendered in a shadow root so the site's CSS can't restyle it (and it
     * can't restyle the site). Empty for every other page.
     */
    public function getClientPreviewBar(): string
    {
        if ($this->clientPreview === null) {
            return '';
        }

        if ($this->clientPreview['state'] === 'ok') {
            $request = Craft::$app->getRequest();
            $url = $request instanceof Request ? $request->getAbsoluteUrl() : '';
            $version = $this->clientPreview['version'];
            $switch = '';
            foreach ($this->clientPreview['test']->getVersionLabels() as $value => $label) {
                $href = UrlHelper::urlWithParams($url, [ShareLinksService::VERSION_PARAM => $value]);
                $switch .= Html::a($label, $href, ['aria-current' => $value === $version ? 'page' : false]);
            }
            $message = '<strong>' . Html::encode($this->clientPreview['test']->name) . '</strong>'
                . '<span class="note">' . ($this->clientPreview['variantMissing']
                    ? 'The variant entry is missing, so this is the original.'
                    : 'Preview only, not counted in the results.') . '</span>';
            $body = '<span class="text">' . $message . '</span><nav aria-label="Version">' . $switch . '</nav>';
        } else {
            $body = '<span class="text"><strong>This preview link has expired or was revoked.</strong>'
                . '<span class="note">You\'re seeing the live page. Ask for a new link.</span></span>';
        }

        $html = '<style>' . self::PREVIEW_BAR_CSS . '</style>'
            . '<div class="bar" role="region" aria-label="Preview">' . $body
            . '<button type="button" aria-label="Hide this bar">&times;</button></div>';
        $json = json_encode($html, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return '<div id="abtestcraft-preview-bar"></div><script>(function(){'
            . 'var host=document.getElementById("abtestcraft-preview-bar");if(!host||!host.attachShadow)return;'
            . 'var root=host.attachShadow({mode:"open"});root.innerHTML=' . $json . ';'
            . 'root.querySelector("button").addEventListener("click",function(){host.remove();});'
            . '})();</script>' . "\n";
    }

    private const PREVIEW_BAR_CSS = ':host{all:initial}'
        . '.bar{position:fixed;z-index:2147483647;left:50%;bottom:16px;transform:translateX(-50%);'
        . 'box-sizing:border-box;'
        . 'display:flex;flex-wrap:wrap;align-items:center;gap:10px 16px;max-width:calc(100% - 24px);'
        . 'padding:10px 46px 10px 18px;'
        . 'border-radius:12px;background:#1e293b;color:#e2e8f0;box-shadow:0 8px 24px rgba(15,23,42,.25);'
        . 'font:14px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}'
        . '.text{display:flex;flex-direction:column;min-width:0}'
        . 'strong{color:#fff;font-weight:600}'
        . '.note{font-size:12px;color:#94a3b8}'
        . 'nav{display:flex;padding:3px;border-radius:8px;background:#0f172a}'
        . 'nav a{padding:6px 14px;border-radius:6px;color:#cbd5e1;text-decoration:none;font-weight:500}'
        . 'nav a:hover{color:#fff}'
        . 'nav a[aria-current]{background:#4f46e5;color:#fff}'
        . 'a:focus-visible,button:focus-visible{outline:2px solid #a5b4fc;outline-offset:2px}'
        . 'button{all:unset;position:absolute;top:8px;right:8px;cursor:pointer;width:28px;height:28px;'
        . 'border-radius:6px;text-align:center;'
        . 'font-size:20px;line-height:28px;color:#94a3b8}'
        . 'button:hover{color:#fff;background:#334155}'
        . '@media print{.bar{display:none}}';

    /**
     * Show a completed test's winning variant to everyone, on the original
     * page and its child pages. Everyone gets the same page, so there are no
     * cookies or tracking, and the page can be cached. Previews show the
     * entry being previewed; editors can see the original with
     * ?abtestcraft=control.
     *
     * A targeted test's winner can instead be shown only to the visitors it
     * was tested on (checked on each request, with no cookies). The page then
     * depends on the visitor, so it's kept out of shared caches.
     */
    private function showServedWinner(TemplateEvent $event, Entry $element): void
    {
        $filter = ABTestCraft::getInstance()->visitorFilter;
        if ($filter->isPreviewRequest()) {
            return;
        }
        if ($filter->getEditorPreviewVariant() === Test::VARIANT_CONTROL) {
            // The original, for an editor only: `{% cache %}` blocks (stored by
            // URL, without the query string) and page caches mustn't keep it
            // for everyone else
            ABTestCraft::getInstance()->pageCache->excludeCurrentRequest();
            return;
        }

        $tests = ABTestCraft::getInstance()->tests;

        $test = $tests->getServingTestByControlEntryId($element->id, $element->siteId);
        if ($test) {
            if ($this->servedWinnerApplies($test)) {
                $this->controlEntry = $element;
                $this->swapToVariant($event, $test);
                if ($this->variantEntry($test, (string) $test->winnerVariant)) {
                    $this->servedTest = $test;
                }
            }
            return;
        }

        $cascadeInfo = ABTestCraft::getInstance()->cascade->getCascadeInfo($element->id, $element->siteId, true);
        if (!$cascadeInfo) {
            return;
        }

        $test = $tests->getTestById($cascadeInfo['testId']);
        if (!$test || !$test->isServingWinner() || !$this->servedWinnerApplies($test)) {
            return;
        }

        // The winning variant's entry takes the tested page's place among the page's ancestors
        $variantParent = $test->getVariantEntry((string) $test->winnerVariant);
        if ($variantParent) {
            $this->overrideTestedPageAsParent($element, $variantParent, (int) $cascadeInfo['depth']);
            $this->servedTest = $test;
            // `isCascaded()` answers as it did for the variant's visitors (R23-H2)
            $this->isCascaded = true;
            $this->cascadeInfo = $cascadeInfo;
        }
    }

    /**
     * The test on this page for its template: a running one, or an ended one whose winner is shown. A template that
     * shows the variant differently (`craft.abtestcraft.isShowingVariant()`) has to keep doing so then: visitors got
     * the losing design while everything said the winner was shown (R22-JS-4).
     */
    public function getTemplateTest(): ?Test
    {
        // A `{% cache %}` block that asks, and has nothing of the entry's in it, is cleared with the page too: one from
        // before the winner was shown kept the old design, and one from after "Stop showing" the new (R23-R-F3)
        $page = Craft::$app->getUrlManager()->getMatchedElement();
        if ($page instanceof Entry && $page->id) {
            Craft::$app->getElements()->collectCacheTags(["element::{$page->id}"]);
        }

        $test = $this->activeTest ?? $this->servedTest;
        if ($test !== null) {
            $this->noteTemplateUse($test);
        }

        return $test;
    }

    /**
     * The version shown on this page, for its template (see getTemplateTest()), or null
     */
    public function getTemplateVersion(): ?string
    {
        $test = $this->getTemplateTest();

        return $test === null || $test === $this->activeTest ? $this->activeVariant : $test->winnerVariant;
    }

    /**
     * Whether a template has asked which version of this test is shown: publishing the variant then changes only the
     * content, and what the template does differently is lost
     */
    public function isUsedInTemplates(Test $test): bool
    {
        return $test->id !== null
            && ABTestCraft::getInstance()->state->get(self::TEMPLATE_USE_KEY . $test->id) !== null;
    }

    /**
     * Recorded once a day at most, whatever the number of views
     */
    private function noteTemplateUse(Test $test): void
    {
        $key = self::TEMPLATE_USE_KEY . $test->id;
        FailOpen::run('Noting that a template uses the test', function () use ($key) {
            if (Craft::$app->getCache()->add('abtestcraft.' . $key, 1, 86400)) {
                ABTestCraft::getInstance()->state->add($key, '1');
            }
        });
    }

    /**
     * Whether a served winner is shown to the current visitor: always when
     * it's shown to everyone; when it's shown only to the test's group, if the
     * visitor is in that group (and the page is kept out of shared caches)
     */
    private function servedWinnerApplies(Test $test): bool
    {
        if (!$test->isServingWinnerToGroup()) {
            return true;
        }

        $pageCache = ABTestCraft::getInstance()->pageCache;
        $pageCache->excludeCurrentRequest();
        if (($test->targeting['device'] ?? VisitorGroups::ALL) !== VisitorGroups::ALL) {
            $pageCache->varyByDevice();
        }
        if ($pageCache->isCacheGeneratorRequest()) {
            return false;
        }

        return VisitorGroups::matches($test->targeting, ABTestCraft::getInstance()->segments->getCurrentGroups());
    }

    /**
     * Answer a prefetch of a page with a running test with 410 (the original
     * page's content, which the browser discards), so the browser loads the
     * page for real when the visitor opens it.
     *
     * Any error does for browsers, but CloudFront keeps most of them for 10
     * seconds whatever `no-store` says, and then shows the error to the visitor
     * who clicks. 410 with `no-store` is one it doesn't keep, by both its lists (R20-C2).
     */
    private function refusePrefetch(): void
    {
        $response = Craft::$app->getResponse();
        if (!$response instanceof Response) {
            return;
        }
        $response->getHeaders()->set('Cache-Control', 'no-store');
        if (ABTestCraft::getInstance()->visitorFilter->isTurboPrefetchRequest()) {
            // Turbo would show the error as the page (R19-B2)
            $this->isRefusedTurboPrefetch = true;
            return;
        }
        $response->setStatusCode(410, 'Not prefetched');
    }

    private bool $isRefusedTurboPrefetch = false;

    /**
     * Tags for the <head> of a tested page Turbo prefetched: they make it load
     * the page for real, counted as usual, if the visitor does click the link.
     * (`no-preview`: a page Turbo preloaded, `data-turbo-preload`, isn't shown while the page itself is on its way,
     * which made it ask for the page twice and count a new visitor twice: R20-L3.)
     */
    public function getTurboReloadTags(): string
    {
        return $this->isRefusedTurboPrefetch
            ? '<meta name="turbo-visit-control" content="reload"><meta name="turbo-cache-control" content="no-preview">'
            : '';
    }

    /**
     * Put the variant entry in the tested page's place among a descendant's ancestors: as the parent of a child
     * page ($depth 1), and as the grandparent of a grandchild page ($depth 2), whose own parent stays the child
     * page, and so on down. (Overriding the descendant's own parent at every depth showed the variant as a
     * grandchild's parent, so breadcrumbs and "back to" links skipped the child page.) The ancestors are the
     * elements `entry.parent` returns, so `entry.parent.parent` reaches the variant too.
     */
    private function overrideTestedPageAsParent(Entry $descendant, Entry $variantEntry, int $depth): void
    {
        $childOfTestedPage = $descendant;
        for ($level = 1; $level < $depth; $level++) {
            $childOfTestedPage = $childOfTestedPage->getParent();
            if (!$childOfTestedPage instanceof Entry) {
                return;
            }
        }
        $original = $childOfTestedPage->getParent();
        if ($original instanceof Entry) {
            // So entry.parent.children, .parent.parent and .parent.url are the tested page's (R13-A2)
            $this->takePlaceOf($variantEntry, $original);
        }
        $this->overrideEntryParent($childOfTestedPage, $variantEntry);
    }

    /**
     * A variant shown in the original page's place takes its place for this
     * request: its address, its place in the structure (so entry.children,
     * .parent, .siblings, .level, .next and .prev are the original's, and stay
     * element queries: R13-A3, A8) and its versions on other sites (a language
     * switcher links to the page on those sites, not to the variant's own
     * address: R13-A4)
     */
    private function takePlaceOf(Entry $variantEntry, Entry $original): void
    {
        $this->keepOriginalAddress($variantEntry, $original);
        if ($variantEntry->id === $original->id) {
            return;
        }
        if ($original->structureId && $original->lft) {
            $variantEntry->structureId = $original->structureId;
            $variantEntry->root = $original->root;
            $variantEntry->lft = $original->lft;
            $variantEntry->rgt = $original->rgt;
            $variantEntry->level = $original->level;
            $this->leaveOriginalOutOfSiblings($variantEntry, $original);
        }
        $this->pageOf ??= new \WeakMap();
        $this->pageOf[$variantEntry] = $original;
        try {
            $variantEntry->setEagerLoadedElements(
                'localized',
                $original->getLocalized()->all(),
                new EagerLoadPlan(['handle' => 'localized', 'alias' => 'localized'])
            );
            // Kept an element query to templates too: entry.localized.siteId(2).one() (R14-A1)
            $eagerLoaded = new \ReflectionProperty(\craft\base\Element::class, '_eagerLoadedElements');
            $all = $eagerLoaded->getValue($variantEntry);
            $all['localized'] = PageLocalized::of($original);
            $eagerLoaded->setValue($variantEntry, $all);
        } catch (\Throwable $e) {
            Craft::warning(
                'ABTestCraft: Could not give the variant the page\'s other sites: ' . $e->getMessage(),
                __METHOD__
            );
        }
    }

    /**
     * The page a variant is shown in the place of, for this request: the original page (or a variant draft's
     * page). Null for an entry that isn't a variant in a page's place.
     */
    public function getPageOf(Entry $entry): ?Entry
    {
        return $this->pageOf[$entry] ?? null;
    }

    /**
     * `entry.siblings` on a variant in the original's place lists the original's siblings: Craft leaves out the
     * entry it's asked about by its ID, which is the variant's, so the original itself would be listed
     */
    private function leaveOriginalOutOfSiblings(Entry $variantEntry, Entry $original): void
    {
        if ($this->inPlaceOf === null) {
            $this->inPlaceOf = new \WeakMap();
            Event::on(EntryQuery::class, ElementQuery::EVENT_AFTER_PREPARE, function (Event $event) {
                /** @var EntryQuery $query */
                $query = $event->sender;
                $of = $query->siblingOf;
                if ($of instanceof Entry && isset($this->inPlaceOf[$of]) && $query->subQuery !== null) {
                    $query->subQuery->andWhere(['not', ['elements.id' => $this->inPlaceOf[$of]]]);
                }
            });
        }
        $this->inPlaceOf[$variantEntry] = (int) $original->id;
    }

    /**
     * A variant entry shown in the original's place gets the original's URI
     * for this request. So does a variant draft: it keeps the address the page had when it was made, which stops
     * working when the page is moved or its slug changes (R22-JT-1).
     */
    private function keepOriginalAddress(Entry $variantEntry, Entry $original): void
    {
        if ($variantEntry->id !== $original->id && $original->uri !== null) {
            $variantEntry->uri = $original->uri;
        }
    }

    /**
     * Override entry's cached _parent property using Reflection
     * This makes {{ entry.parent }} automatically return the variant parent
     * without requiring any template changes
     */
    private function overrideEntryParent(Entry $entry, Entry $newParent): void
    {
        try {
            // Use Reflection to access the private _parent property
            // Craft's getParent() checks this cached property first. (Not setParent(): that also
            // changes the entry's level and parent ID, as if the page had been moved.)
            $reflection = new \ReflectionClass(\craft\base\Element::class);
            $parentProperty = $reflection->getProperty('_parent');
            $parentProperty->setAccessible(true);
            $parentProperty->setValue($entry, $newParent);
            // Craft 5.12.6+ keeps the cached parent only for the site it was loaded for
            // (_parentSiteId), and loads the real parent otherwise
            if ($reflection->hasProperty('_parentSiteId')) {
                $siteIdProperty = $reflection->getProperty('_parentSiteId');
                $siteIdProperty->setAccessible(true);
                $siteIdProperty->setValue($entry, $entry->siteId);
            }
        } catch (\Throwable $e) {
            Craft::warning(
                "ABTestCraft: Could not override entry parent via Reflection: " . $e->getMessage(),
                __METHOD__
            );
        }
    }

    /**
     * A version's entry, loaded once per page
     */
    private function variantEntry(Test $test, string $key): ?Entry
    {
        $cacheKey = $test->id . ':' . $key;
        if (!array_key_exists($cacheKey, $this->variantEntries)) {
            $this->variantEntries[$cacheKey] = $test->getVariantEntry($key);
        }

        return $this->variantEntries[$cacheKey];
    }

    /**
     * Swap the template/content to a variant's entry (without a key, the
     * winning variant shown to everyone, or else the first)
     */
    private function swapToVariant(TemplateEvent $event, Test $test, ?string $key = null): void
    {
        $key ??= Variant::isVariantKey($test->winnerVariant) ? $test->winnerVariant : null;
        $variantEntry = $key !== null ? $this->variantEntry($test, $key) : $test->getVariantEntry();
        $controlEntry = $this->controlEntry;

        if (!$variantEntry) {
            // (A served winner's own page in the trash is on its results page and the Tests list, not in the log on
            // every view: R19-JG-2)
            if (!$test->isCompleted()) {
                Craft::warning("ABTestCraft: Variant entry not found for test '{$test->handle}'", __METHOD__);
            }
            return;
        }

        // A variant entry from another section may have another template. With the same one nothing is set, so a
        // template or route a module chose for this page stays, as for the original's visitors (R20-P2)
        $templatePath = $this->sectionTemplate($variantEntry);
        if ($templatePath && (!$controlEntry || $templatePath !== $this->sectionTemplate($controlEntry))) {
            $event->template = $templatePath;
        }

        // The page's place, address and other sites (a variant entry, usually a disabled copy, has its own;
        // a variant draft isn't in the structure): entry.children, .parent, .level, .url and .localized work
        // without template changes
        if ($controlEntry) {
            $this->takePlaceOf($variantEntry, $controlEntry);
            // An original page outside any structure has no children to give: the variant's own stay
        }

        // Swap the entry variable
        if (isset($event->variables['entry'])) {
            $event->variables['entry'] = $variantEntry;
        }

        // Also set as 'element' if that's used
        if (isset($event->variables['element'])) {
            $event->variables['element'] = $variantEntry;
        }

        // A Single's template can also read it from a variable named after its section, which Craft adds
        // (`preloadSingles`, on in Craft's starter project) unless there is one already: variant visitors got the
        // original and were counted as having seen the variant (R20-P1)
        $section = $controlEntry?->getSection();
        if (
            $section?->type === Section::TYPE_SINGLE
            && Craft::$app->getConfig()->getGeneral()->preloadSingles
            && !array_key_exists((string) $section->handle, $event->variables)
        ) {
            $event->variables[(string) $section->handle] = $variantEntry;
        }
    }

    /**
     * The template an entry's section shows it with on its site
     */
    private function sectionTemplate(Entry $entry): ?string
    {
        return $entry->getSection()?->getSiteSettings()[(int) $entry->siteId]->template ?? null;
    }

    /**
     * Get the currently active test (if any)
     */
    public function getActiveTest(): ?Test
    {
        return $this->activeTest;
    }

    /**
     * Get the currently active variant (if any)
     */
    public function getActiveVariant(): ?string
    {
        return $this->activeVariant;
    }

    /**
     * Check if there's an active test on this request
     */
    public function hasActiveTest(): bool
    {
        return $this->activeTest !== null;
    }

    /**
     * Whether this page view is an editor previewing a variant with
     * ?abtestcraft=variant|control (not assigned, tracked or counted)
     */
    public function isEditorPreview(): bool
    {
        return $this->isEditorPreview;
    }

    /**
     * Check if current visitor is seeing the variant
     */
    public function isShowingVariant(): bool
    {
        return Variant::isVariantKey($this->activeVariant);
    }

    /**
     * The name of the version the visitor sees ("Original", "Variant B"), or null
     */
    public function getActiveVariantLabel(): ?string
    {
        return $this->activeTest && $this->activeVariant !== null
            ? $this->activeTest->getVersionLabel($this->activeVariant)
            : null;
    }

    /**
     * Check if current visitor is seeing the control
     */
    public function isShowingControl(): bool
    {
        return $this->activeVariant === Test::VARIANT_CONTROL;
    }

    /**
     * Check if current page is a cascaded descendant of a tested entry
     */
    public function isCascaded(): bool
    {
        return $this->isCascaded;
    }

    /**
     * Get cascade info for the current page (if cascaded)
     */
    public function getCascadeInfo(): ?array
    {
        return $this->cascadeInfo;
    }

    /**
     * Get the variant parent entry for cascaded pages
     * Used by Twig helpers to return variant parent in place of control parent
     */
    public function getVariantParent(): ?Entry
    {
        return $this->variantParent;
    }

    /**
     * Get the control entry when showing variant
     * Used by Twig helpers to "borrow" children from control
     */
    public function getControlEntry(): ?Entry
    {
        return $this->controlEntry;
    }
}
