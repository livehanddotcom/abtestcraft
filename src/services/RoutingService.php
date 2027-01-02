<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\elements\db\EagerLoadPlan;
use craft\elements\db\ElementQuery;
use craft\elements\db\EntryQuery;
use craft\events\DefineValueEvent;
use craft\events\TemplateEvent;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\models\Section;
use craft\web\Request;
use craft\web\Response;
use yii\base\Event;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\PageLocalized;
use livehand\abtestcraft\helpers\PrivatePage;
use livehand\abtestcraft\helpers\VersionBlocks;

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
     * Variant entries loaded for this page, by test and version (a page asks for the same one several times, the
     * decision included)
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
        $this->decision = null;

        // Only process front-end requests
        if (Craft::$app->getRequest()->getIsCpRequest()) {
            return;
        }

        // Get the matched element
        $element = Craft::$app->getUrlManager()->getMatchedElement();

        if (!$element instanceof Entry) {
            return;
        }

        // A page opened with a preview link is protected before anything is looked up: if a lookup fails, the error
        // handling only keeps the page out of page caches, and its headers would be gone
        if (PageCacheService::isPreviewLinkRequest()) {
            $this->protectPreviewLink();
        } else {
            // (Before anything is looked up, as before: a failed lookup leaves no earlier render's state)
            $this->isCascaded = false;
            $this->cascadeInfo = null;
        }
        // A page below a running test is cascaded as soon as the test is found: a site's filter or page cache asked
        // next sees it, as before (PR #77 review 3)
        $plugin = ABTestCraft::getInstance();
        $variantEntry = fn(Test $test, string $key): ?Entry => $this->variantEntry($test, $key);
        $result = $plugin->decider->resolvePage(
            $element,
            $roles,
            function (Test $test, ?array $cascade): void {
                $this->isCascaded = $cascade !== null;
                $this->cascadeInfo = $cascade;
            },
            $variantEntry
        );
        $excluded = false;
        $hasBlocks = VersionBlocks::areOn();
        if ($result instanceof \Closure) {
            // As in 1.10.1, exclude before the generator, entry and filter checks
            $plugin->pageCache->excludeCurrentRequest();
            $excluded = true;
            $result = $result();
        }
        $this->decision = $result;
        $this->decision = $this->apply($this->decision, $event, $element, $excluded);
        $plugin->readyPages->decided($this->decision, $element);
        // (Last: if anything before fails, the page is shown without the plugin)
        if ($hasBlocks) {
            VersionBlocks::keepFor($this->decision, $element, $event, $variantEntry);
        }
    }

    /**
     * The decision for the page rendering now (VersionDecider), as apply() finished it. Private: a public method added
     * here could clash with one a site's subclass of this service already has (PR #77 review 4)
     */
    private ?Decision $decision = null;

    /**
     * What a decision does to this response and render: headers, a refused prefetch, the variant in the page's place,
     * the state the Twig helpers read, and the view counted once the page has shown. In the order
     * handleBeforeRender() did them when it also decided, with the decision committed (VersionDecider::commit())
     * where its writes were.
     *
     * @return Decision The final decision
     */
    private function apply(
        Decision $decision,
        TemplateEvent $event,
        Entry $element,
        bool $excluded,
    ): Decision {
        $plugin = ABTestCraft::getInstance();
        if ($decision->kind === Decision::PREVIEW_LINK) {
            return $this->applyPreviewLink($decision, $event, $element);
        }
        if ($decision->kind === Decision::PREVIEW_LINK_INVALID) {
            // Expired, revoked or for another page: the note first, then the page everyone sees
            $this->clientPreview = ['state' => 'invalid'];
            $decision = $plugin->decider->decideServedWinner($element)->with([
                'previewLink' => $decision->previewLink,
                'excluded' => true,
            ]);
        }
        if ($decision->runningCascade !== null) {
            // A queue job's page below a running test (R19-Q4): the original, still cascaded for Twig
            $this->isCascaded = true;
            $this->cascadeInfo = $decision->runningCascade;
        }

        switch ($decision->kind) {
            case Decision::NONE:
                return $decision;
            case Decision::EDITOR_ORIGINAL:
            case Decision::WINNER:
            case Decision::WINNER_NOT_FOR_VISITOR:
            case Decision::GROUP_WINNER:
                return $this->showServedWinner($decision, $event, $element);
        }

        $test = $decision->test;
        if ($test === null) {
            return $decision;
        }
        $this->isCascaded = $decision->isCascaded();
        $this->cascadeInfo = $decision->cascade;

        // A custom decider may return a running decision immediately, skipping the deferred reads
        // and their early exclusion. Always protect the response before committing the visitor.
        if (!$excluded) {
            $plugin->pageCache->excludeCurrentRequest();
        }

        switch ($decision->kind) {
            case Decision::UNAVAILABLE:
                Craft::warning($decision->reason, self::class . '::handleBeforeRender');
                return $decision;
            case Decision::REFUSED:
                $this->refusePrefetch();
                return $decision;
            case Decision::EDITOR_PREVIEW:
                $this->isEditorPreview = true;
                break;
            case Decision::CHECKED:
                break;
            case Decision::JOINING:
                $plugin->cloudflareFirstCopies->joinAtTheEnd($decision);
                break;
            case Decision::EXCLUDED:
                // The original; visitors who withdrew consent also lose their cookies
                return $plugin->decider->commit($decision);
            case Decision::VISITOR:
                // Their version, assigning one if they're new: only now that the page is kept out of shared caches
                $decision = $plugin->decider->commit($decision);
                if ($decision->kind !== Decision::IN_TEST) {
                    // Someone not joining, a version switched off: the original
                    return $decision;
                }
                break;
            default:
                // Blitz's generator: the original
                return $decision;
        }

        $variant = (string) $decision->version;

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

        // (Not after an editor's preview in the same request, as before)
        if ($decision->counted && !$this->isEditorPreview) {
            $this->countOncePageIsShown($test, $variant);
        } elseif ($decision->counted) {
            $decision = $decision->with(['counted' => false, 'reason' => 'After an editor\'s preview: not counted']);
        }

        return $decision;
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
     * A page opened with a preview link, valid or not: never cache it, keep it out of search engines, and don't send
     * the token to other sites in the Referer header. The headers are set again once the response is final: SEO
     * plugins replace X-Robots-Tag.
     */
    private function protectPreviewLink(): void
    {
        ABTestCraft::getInstance()->pageCache->excludeCurrentRequest();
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
    }

    /**
     * A page opened with a valid preview link: show the version the link asks for,
     * without assigning, tracking or counting the visitor, whatever the
     * test's status (so a client can approve a variant before it starts).
     * (A link that's expired, revoked or for another page shows the page
     * everyone sees, also uncounted, with a note saying so: apply().)
     */
    private function applyPreviewLink(Decision $decision, TemplateEvent $event, Entry $element): Decision
    {
        $test = $decision->test;
        $version = (string) $decision->version;
        if ($test === null) {
            return $decision;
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
            'variantMissing' => (bool) ($decision->previewLink['variantMissing'] ?? false),
        ];

        // The link's use, last: a failure saving it leaves the preview as it is
        return ABTestCraft::getInstance()->decider->commit($decision);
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
    private function showServedWinner(Decision $decision, TemplateEvent $event, Entry $element): Decision
    {
        $pageCache = ABTestCraft::getInstance()->pageCache;
        // The original for an editor (`{% cache %}` blocks, stored by URL without the query string, and page caches
        // mustn't keep it for everyone else), or a winner shown only to its group. (A winner shown to everyone is
        // excluded only for a preview link, and that was done already.)
        if ($decision->excluded && $decision->kind !== Decision::WINNER) {
            $pageCache->excludeCurrentRequest();
        }
        if ($decision->varyByDevice) {
            $pageCache->varyByDevice();
        }
        if ($decision->kind === Decision::GROUP_WINNER) {
            // Whether this visitor is in the group, now that the page varies
            $decision = ABTestCraft::getInstance()->decider->commit($decision);
        }
        $test = $decision->test;
        if ($decision->kind !== Decision::WINNER || $test === null) {
            return $decision;
        }

        $cascadeInfo = $decision->cascade;
        if ($cascadeInfo === null) {
            $this->controlEntry = $element;
            $this->swapToVariant($event, $test);
            if ($this->variantEntry($test, (string) $test->winnerVariant)) {
                $this->servedTest = $test;
            }
            return $decision;
        }

        // The winning variant's entry takes the tested page's place among the page's ancestors
        $variantParent = $this->variantEntry($test, (string) $test->winnerVariant);
        if ($variantParent) {
            $this->overrideTestedPageAsParent($element, $variantParent, (int) $cascadeInfo['depth']);
            $this->servedTest = $test;
            // `isCascaded()` answers as it did for the variant's visitors (R23-H2)
            $this->isCascaded = true;
            $this->cascadeInfo = $cascadeInfo;
        }

        return $decision;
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
            // (Not add(): with Craft's cache in the database, one of what's there already is a failed statement and a
            // warning in the site's log, and it goes on failing once that ran out)
            $cache = Craft::$app->getCache();
            if ($cache->get('abtestcraft.' . $key) === false) {
                $cache->set('abtestcraft.' . $key, 1, 86400);
                ABTestCraft::getInstance()->state->add($key, '1');
            }
        });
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
            $childOfTestedPage = $this->parentOf($childOfTestedPage);
            if ($childOfTestedPage === null) {
                return;
            }
        }
        $original = $this->parentOf($childOfTestedPage);
        if ($original !== null) {
            // So entry.parent.children, .parent.parent and .parent.url are the tested page's (R13-A2)
            $this->takePlaceOf($variantEntry, $original);
        }
        $this->overrideEntryParent($childOfTestedPage, $variantEntry);
    }

    /**
     * What Craft's getParent() gives. But its cache tag for that says that any entry could be the parent, so every
     * page below a tested one would be made again after each save of anything on the site (R54, R3-F). The parent's
     * own tag will do. If the page gets another parent, it's the page that changed.
     */
    private function parentOf(Entry $entry): ?Entry
    {
        $sayWhose = static function (DefineValueEvent $event) use ($entry): void {
            if ($event->sender->ancestorOf === $entry) {
                $event->value[] = "element::$entry->id";
            }
        };
        Event::on(EntryQuery::class, EntryQuery::EVENT_DEFINE_CACHE_TAGS, $sayWhose);
        try {
            $parent = $entry->getParent();
        } finally {
            Event::off(EntryQuery::class, EntryQuery::EVENT_DEFINE_CACHE_TAGS, $sayWhose);
        }
        // (Any of them could still come to be there if there's none)
        Craft::$app->getElements()->collectCacheTags(['element::' . ($parent->id ?? Entry::class . '::*')]);

        return $parent instanceof Entry ? $parent : null;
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
