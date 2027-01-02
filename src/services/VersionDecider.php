<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\web\Request;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FormAnswer;
use livehand\abtestcraft\helpers\VisitorGroups;
use livehand\abtestcraft\helpers\VisitorRequest;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\models\ShareLink;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;

/**
 * Which version of a page a request gets, in one place (docs/internal/edge-p1/DESIGN.md):
 * - decide() works it out and writes nothing;
 * - RoutingService applies it to the response and the render, and counts the view once the page has shown;
 * - commit(), called by RoutingService where the writes were before, finishes it: a withdrawn consent's cookies
 *   removed, a preview link's use, whether the visitor is in a winner's group, the form answer used up, the visitor's
 *   cookies and row. A write the error handling doesn't make again (a preview link's headers, Vary, a used-up form
 *   answer) still comes before the reads that followed it, so a failed read can't lose it; and the page is kept out of
 *   shared caches before the visitor gets cookies (PR #77 review).
 *
 * The order of the checks is the order they had in RoutingService::handleBeforeRender(): a preview link, the running
 * test (by page, then by the page above), then a shown winner. Each render decides again: a page rendered twice in a
 * request (a site's module trying again after an error) gets what it got before 1.11.0.
 */
class VersionDecider extends Component
{
    /**
     * What this request gets on this page. Writes nothing: no cookies, rows, headers or cache entries (a cookie that
     * isn't valid can be logged, as before).
     *
     * @param array{control: bool, descendant: bool, variant: bool}|null $roles How the page takes part in live tests
     *        (TestsService::getLiveRolesForEntry()), when already known: a page that's neither a test's original page
     *        nor below one needs no other lookups
     * @param (\Closure(Test, array<string, mixed>|null): void)|null $found Told the running test, and the page above
     *        it the page is below, as soon as they're known: before the checks a site can change (its page cache, its
     *        filter). RoutingService shows them the page's cascade then, as before (PR #77 review 3)
     * @param (\Closure(Test, string): ?Entry)|null $variantEntry Loads a version's entry: RoutingService passes its
     *        own, which keeps the page's entries for the render (each router its own, as before: PR #77 review 4)
     */
    public function decide(
        Entry $page,
        ?array $roles = null,
        ?\Closure $found = null,
        ?\Closure $variantEntry = null,
    ): Decision {
        $result = $this->resolvePage($page, $roles, $found, $variantEntry);
        return $result instanceof Decision ? $result : $result();
    }

    /**
     * A running test needs the router to protect the response before consulting site services.
     * Defer those reads so the router can do that without introducing writes into decide().
     *
     * @param array{control: bool, descendant: bool, variant: bool}|null $roles
     * @param (\Closure(Test, array<string, mixed>|null): void)|null $found
     * @param (\Closure(Test, string): ?Entry)|null $variantEntry
     * @return Decision|(\Closure(): Decision)
     */
    public function resolvePage(
        Entry $page,
        ?array $roles,
        ?\Closure $found,
        ?\Closure $variantEntry,
    ): Decision|\Closure {
        // A preview link (any test status) decides the page on its own
        $request = Craft::$app->getRequest();
        if ($request instanceof Request && $request->getQueryParam(ShareLinksService::PREVIEW_PARAM) !== null) {
            return $this->decidePreviewLink($page, $request);
        }

        // In no running test, and showing no test's winner: nothing to do
        if ($roles !== null && !$roles['control'] && !$roles['descendant']) {
            return new Decision(Decision::NONE, reason: 'Not in a test');
        }

        $plugin = ABTestCraft::getInstance();
        // Check if there's an active test for this entry (direct match)
        $test = $plugin->tests->getTestByControlEntryId($page->id, $page->siteId);
        $cascade = null;

        // If no direct test, check if this is a descendant of a tested entry (cascade)
        if (!$test || !$test->isRunning()) {
            $cascadeInfo = $plugin->cascade->getCascadeInfo($page->id, $page->siteId);
            if ($cascadeInfo) {
                $test = $plugin->tests->getTestById($cascadeInfo['testId']);
                if ($test && $test->isRunning()) {
                    $cascade = $cascadeInfo;
                } else {
                    $test = null;
                }
            }
        }
        if ($found !== null && $test && $test->isRunning()) {
            $found($test, $cascade);
        }

        // (Nor for a page a queue job renders, to store or send, while a visitor's browser runs the queue: it isn't
        // that visitor's, so it's the original, and nobody is counted. R19-Q4)
        if (!$test || !$test->isRunning() || VisitorRequest::inJob()) {
            // No running test here: the page may be showing a finished
            // test's winning variant to everyone
            $served = $this->decideServedWinner($page);

            // (A job's page below a running test: Twig's isCascaded() still says so)
            return $cascade !== null ? $served->with(['runningCascade' => $cascade]) : $served;
        }

        return fn(): Decision => $this->decideRunningTest($test, $cascade, $variantEntry);
    }

    /**
     * Finishes a decision, once RoutingService has protected the response: its writes, and the reads that came after
     * them. Gives the final decision: a visitor's version is only known once they're assigned (or not), a version the
     * guardrail switched off is the original for them, and a group's winner is for its group only.
     */
    public function commit(Decision $decision): Decision
    {
        $plugin = ABTestCraft::getInstance();
        switch ($decision->kind) {
            case Decision::EXCLUDED:
                // Visitors who withdrew consent also lose their cookies
                $plugin->consent->removeCookiesWithoutConsent();
                return $decision;
            case Decision::PREVIEW_LINK:
                $link = $decision->previewLink['link'] ?? null;
                if ($link instanceof ShareLink) {
                    $plugin->shareLinks->markUsed($link);
                }
                return $decision;
            case Decision::GROUP_WINNER:
                return $this->commitGroupWinner($decision);
            case Decision::VISITOR:
                break;
            case Decision::JOINING:
                $decision = $decision->with(['kind' => Decision::VISITOR, 'mayJoin' => true]);
                break;
            default:
                return $decision;
        }

        $test = $decision->test;
        if ($test === null) {
            return $decision->with(['kind' => Decision::NONE, 'reason' => 'Nothing to commit']);
        }
        if ($decision->mayJoin || $decision->isFormAnswer) {
            // Not a POST: whether this page answers a form, asked here as before, through isFor(), which uses it up
            // (their next view of the test's pages is an ordinary one). decide() only read it: a site's code asked in
            // between (its page cache, say) may have used it up, and then this is an ordinary view, as in 1.10 (PR #77
            // review 4)
            $isFormAnswer = FormAnswer::isFor($test);
            $decision = $decision->with(['mayJoin' => !$isFormAnswer, 'isFormAnswer' => $isFormAnswer]);
        }
        $mayJoin = $decision->mayJoin && !($decision->isCascaded() && $plugin->pageVisits->isGoalPage($test));
        // (Through getOrAssignVariant(): a site's own assignment service still decides who is in the test)
        $version = $plugin->assignment->getOrAssignVariant($test, true, $mayJoin);
        if ($version === null) {
            // The test is limited to some visitors and this one isn't one of them (or may not join on this page): the
            // original page, with no cookie or count (the page stays out of shared caches, as matching visitors get
            // another version at the same address)
            return $decision->with([
                'kind' => Decision::NOT_JOINING,
                'mayJoin' => $mayJoin,
                'reason' => 'Not joining the test now',
            ]);
        }
        // A variant the safety guardrail switched off: its visitors see the original from then on, and aren't counted
        // any more (its results stay as they were when it was switched off)
        if (!$test->isVersionActive($version)) {
            return $decision->with([
                'kind' => Decision::SWITCHED_OFF,
                'reason' => "Their version ({$version}) is switched off",
            ]);
        }

        return $decision->with([
            'kind' => Decision::IN_TEST,
            'version' => $version,
            'mayJoin' => $mayJoin,
            'counted' => !$decision->isFramePrefetch,
            'reason' => $decision->isFramePrefetch ? 'A frame prefetch: not counted again' : '',
        ]);
    }

    /**
     * A winner shown only to its group: whether this visitor is in it (read after the page is kept out of shared
     * caches and set to vary by device, as before). Blitz's generator gets the original.
     */
    private function commitGroupWinner(Decision $decision): Decision
    {
        $test = $decision->test;
        if ($test === null) {
            return $decision->with(['kind' => Decision::NONE, 'reason' => 'Nothing to commit']);
        }
        $plugin = ABTestCraft::getInstance();
        if ($plugin->pageCache->isCacheGeneratorRequest()) {
            return $decision->with([
                'kind' => Decision::WINNER_NOT_FOR_VISITOR,
                'reason' => 'Blitz\'s generator gets the original',
            ]);
        }
        if (!VisitorGroups::matches($test->targeting, $plugin->segments->getCurrentGroups())) {
            return $decision->with([
                'kind' => Decision::WINNER_NOT_FOR_VISITOR,
                'reason' => 'Not in the winner\'s group',
            ]);
        }

        return $decision->with([
            'kind' => Decision::WINNER,
            'version' => $test->winnerVariant,
            'reason' => 'The winner, shown to its group',
        ]);
    }

    /**
     * A page opened with a preview link: the version the link asks for, without assigning, tracking or counting the
     * visitor, whatever the test's status (so a client can approve a variant before it starts). A link that's
     * expired, revoked or for another page shows the page everyone sees, also uncounted, with a note saying so.
     */
    private function decidePreviewLink(Entry $page, Request $request): Decision
    {
        $plugin = ABTestCraft::getInstance();
        $token = $request->getQueryParam(ShareLinksService::PREVIEW_PARAM);
        [$link, $test] = $plugin->shareLinks->findValid($token, ShareLink::TYPE_PREVIEW) ?? [null, null];
        $isThisPage = $test
            && (int) $test->controlEntryId === (int) $page->id
            && (int) $test->siteId === (int) $page->siteId;
        if (!$isThisPage) {
            // (The page everyone sees is looked up once the note is shown: RoutingService::apply())
            return new Decision(
                Decision::PREVIEW_LINK_INVALID,
                excluded: true,
                previewLink: ['state' => 'invalid'],
                reason: 'A preview link that isn\'t valid',
            );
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

        return new Decision(
            Decision::PREVIEW_LINK,
            test: $test,
            version: $version,
            excluded: true,
            previewLink: ['state' => 'ok', 'link' => $link, 'variantMissing' => $variantMissing],
            reason: 'A preview link',
        );
    }

    /**
     * A completed test's winning variant shown on the original page and its child pages: to everyone (the same
     * page for all, so it can be cached), or only to the visitors it was tested on (checked on each request, with no
     * cookies; the page then depends on the visitor, so it's kept out of shared caches). Previews show the entry being
     * previewed; editors can see the original with ?abtestcraft=control.
     */
    public function decideServedWinner(Entry $page): Decision
    {
        $plugin = ABTestCraft::getInstance();
        $filter = $plugin->visitorFilter;
        if ($filter->isPreviewRequest()) {
            return new Decision(Decision::NONE, reason: 'A preview');
        }
        if ($filter->getEditorPreviewVariant() === Test::VARIANT_CONTROL) {
            // The original, for an editor only: `{% cache %}` blocks (stored by URL, without the query string) and
            // page caches mustn't keep it for everyone else
            return new Decision(Decision::EDITOR_ORIGINAL, excluded: true, reason: 'An editor asked for the original');
        }

        $test = $plugin->tests->getServingTestByControlEntryId($page->id, $page->siteId);
        $cascade = null;
        if (!$test) {
            $cascade = $plugin->cascade->getCascadeInfo($page->id, $page->siteId, true);
            if (!$cascade) {
                return new Decision(Decision::NONE, reason: 'Not in a test');
            }
            $test = $plugin->tests->getTestById($cascade['testId']);
            if (!$test || !$test->isServingWinner()) {
                return new Decision(Decision::NONE, reason: 'No winner shown');
            }
        }

        // Shown to everyone
        if (!$test->isServingWinnerToGroup()) {
            return new Decision(
                Decision::WINNER,
                test: $test,
                version: $test->winnerVariant,
                cascade: $cascade,
                reason: 'The winner, shown to everyone',
            );
        }

        // Shown only to the test's group: the page depends on the visitor (and on their device, for a device group).
        // Whether this visitor is in it (Blitz's generator isn't) is for commit().
        return new Decision(
            Decision::GROUP_WINNER,
            test: $test,
            excluded: true,
            cascade: $cascade,
            varyByDevice: ($test->targeting['device'] ?? VisitorGroups::ALL) !== VisitorGroups::ALL,
            reason: 'A winner for a group',
        );
    }

    /**
     * A running test's page, or a page below it
     *
     * @param array<string, mixed>|null $cascade
     */
    private function decideRunningTest(Test $test, ?array $cascade, ?\Closure $variantEntry): Decision
    {
        $plugin = ABTestCraft::getInstance();
        // The response depends on the visitor's variant cookie, so it must never be stored in a shared/full-page
        // cache (Blitz, CDN, proxy): every decision here is `excluded`
        $decision = fn(string $kind, string $reason) => new Decision(
            kind: $kind,
            test: $test,
            excluded: true,
            cascade: $cascade,
            reason: $reason,
        );

        // Blitz's cache generator isn't a real visitor: render the control without assigning a variant, setting
        // cookies, or counting an impression
        if ($plugin->pageCache->isCacheGeneratorRequest()) {
            return $decision(Decision::GENERATOR, 'Blitz\'s generator gets the original');
        }

        // Without its variant entry (trashed, or not on this site) a test can't show the variant, and counting
        // visitors as "variant" while they see the original would corrupt the results
        $variantEntry ??= static fn(Test $test, string $key): ?Entry => $test->getVariantEntry($key);
        foreach ($test->getActiveVersionKeys() as $key) {
            if (Variant::isVariantKey($key) && !$variantEntry($test, $key)) {
                return $decision(
                    Decision::UNAVAILABLE,
                    "Test '{$test->handle}' is running but the entry for {$key} is missing; nobody is assigned"
                );
            }
        }

        return $this->decideVisitor($test, $cascade);
    }

    /**
     * What a visitor gets on a page of a running test whose versions are all there. Asks only the request, and what
     * the plugin knows about the visitor: a page that's ready is sent without looking the page up (ReadyPagesService).
     *
     * @param array<string, mixed>|null $cascade When the page is below the tested one
     */
    public function decideVisitor(Test $test, ?array $cascade): Decision
    {
        $plugin = ABTestCraft::getInstance();
        $decision = fn(string $kind, string $reason, array $more = []) => new Decision(...[
            'kind' => $kind,
            'test' => $test,
            'excluded' => true,
            'cascade' => $cascade,
            'reason' => $reason,
            ...$more,
        ]);
        $filter = $plugin->visitorFilter;

        // A browser fetching the page ahead of a visit that may never come (speculation rules, prefetch links, the
        // address bar's prerender): refuse it, so nobody is assigned or counted for a page they didn't see. Browsers
        // drop a prefetch that isn't a success and load the page normally if the visitor does open it, and that visit
        // counts. (Turbo fetching part of the page for a frame, for someone in the test already: their version, not
        // counted again. Refused, a click on a frame's link loaded the whole page: R20-L4.)
        $isFramePrefetch = $filter->isTurboPrefetchRequest()
            && Craft::$app->getRequest()->getHeaders()->get('Turbo-Frame') !== null
            && $plugin->assignment->getVisitorVariant($test) !== null;
        if ($filter->isPrefetchRequest() && !$isFramePrefetch) {
            return $decision(Decision::REFUSED, 'A prefetch');
        }

        // An editor previewing a variant: shown, not assigned or counted
        $previewVariant = $filter->getEditorPreviewVariant($test);
        if ($previewVariant !== null) {
            return $decision(Decision::EDITOR_PREVIEW, 'An editor\'s preview', ['version' => $previewVariant]);
        }

        $checked = $plugin->cloudflareCopies->check()?->versionOf($test);
        if ($checked !== null) {
            return $decision(Decision::CHECKED, 'The plugin\'s own look at a version', ['version' => $checked]);
        }

        // Previews, bots, control panel users and visitors without consent see the control, with no assignment,
        // cookies or impression
        if ($filter->shouldExcludeRequest()) {
            return $decision(Decision::EXCLUDED, 'Not a visitor the test counts');
        }
        $joining = $plugin->cloudflareFirstCopies->versionJoined($test, $cascade !== null);
        if ($joining !== null) {
            return $decision(Decision::JOINING, 'New, and put in the test by their browser', ['version' => $joining]);
        }

        // Nobody joins on a page shown in answer to a form they sent (its errors, its next step): someone who had
        // just accepted cookies there saw the original until then. It could turn into the variant in the middle of
        // the form, without what they had filled in, and their conversion counted for it (R24-JZ-1, KA-1)
        // The same when the form answers with a redirect, and on a page below the tested one that's the test's own
        // goal: who comes there first has seen neither version, and counted as converted at once (R25-LB-1, LB-2)
        // (commit() also uses up the form answer, then checks for the goal page, then reads the visitor)
        $isPost = Craft::$app->getRequest()->getIsPost();
        $isFormAnswer = !$isPost && FormAnswer::has($test);

        return $decision(Decision::VISITOR, 'A visitor', [
            'mayJoin' => !$isPost && !$isFormAnswer,
            'isFormAnswer' => $isFormAnswer,
            'isFramePrefetch' => $isFramePrefetch,
        ]);
    }
}
