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
 * - commit() makes the visitor's part real: their cookies and row, the form answer used up, a preview link's use, a
 *   withdrawn consent's cookies removed;
 * - RoutingService applies it to the response and the render, and counts the view once the page has shown.
 *
 * The order of the checks is the order they had in RoutingService::handleBeforeRender(): a preview link, the running
 * test (by page, then by the page above), then a shown winner.
 */
class VersionDecider extends Component
{
    /** @var array<string, Decision> This request's decisions, by page */
    private array $decisions = [];

    /**
     * The decision for a page in this request, made and committed once: a page rendered twice in a request (an error
     * page after it started) gets the same one, and the visitor's cookies are sent once. Not kept outside a visitor's
     * own site request: a queue job's render isn't theirs, and a long-running worker renders pages again later.
     *
     * @param array{control: bool, descendant: bool, variant: bool}|null $roles TestsService::getLiveRolesForEntry()
     */
    public function forRequest(Entry $page, ?array $roles = null): Decision
    {
        if (!VisitorRequest::isOwn()) {
            return $this->commit($this->decide($page, $roles));
        }
        $key = $page->id . ':' . $page->siteId;

        return $this->decisions[$key] ??= $this->commit($this->decide($page, $roles));
    }

    /**
     * What this request gets on this page. Writes nothing: no cookies, rows, headers or cache entries.
     *
     * @param array{control: bool, descendant: bool, variant: bool}|null $roles How the page takes part in live tests
     *        (TestsService::getLiveRolesForEntry()), when already known: a page that's neither a test's original page
     *        nor below one needs no other lookups
     */
    public function decide(Entry $page, ?array $roles = null): Decision
    {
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

        // (Nor for a page a queue job renders, to store or send, while a visitor's browser runs the queue: it isn't
        // that visitor's, so it's the original, and nobody is counted. R19-Q4)
        if (!$test || !$test->isRunning() || VisitorRequest::inJob()) {
            // No running test here: the page may be showing a finished
            // test's winning variant to everyone
            return $this->decideServedWinner($page);
        }

        return $this->decideRunningTest($test, $cascade);
    }

    /**
     * Makes the visitor's part of a decision real, and gives the final decision: a visitor's version is only known
     * once they're assigned (or not), and a version the guardrail switched off is the original for them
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
            case Decision::VISITOR:
                break;
            default:
                return $decision;
        }

        $test = $decision->test;
        $visitor = $decision->visitor;
        if ($test === null || $visitor === null) {
            return $decision->with(['kind' => Decision::NONE, 'reason' => 'Nothing to commit']);
        }
        if ($decision->isFormAnswer) {
            // Asked once: their next view of the test's pages is an ordinary one
            FormAnswer::consume();
        }
        $version = $plugin->assignment->commit($test, $visitor, $decision->mayJoin, true);
        if ($version === null) {
            // The test is limited to some visitors and this one isn't one of them (or may not join on this page): the
            // original page, with no cookie or count (the page stays out of shared caches, as matching visitors get
            // another version at the same address)
            return $decision->with(['kind' => Decision::NOT_JOINING, 'reason' => 'Not joining the test now']);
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
            'counted' => !$decision->isFramePrefetch,
            'reason' => $decision->isFramePrefetch ? 'A frame prefetch: not counted again' : '',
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
            return $this->decideServedWinner($page)->with(['previewLink' => ['state' => 'invalid']]);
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
    private function decideServedWinner(Entry $page): Decision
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

        // Shown only to the test's group: the page depends on the visitor (and on their device, for a device group)
        $groupDecision = fn(string $kind, string $reason) => new Decision(
            $kind,
            test: $test,
            version: $kind === Decision::WINNER ? $test->winnerVariant : null,
            excluded: true,
            cascade: $cascade,
            varyByDevice: ($test->targeting['device'] ?? VisitorGroups::ALL) !== VisitorGroups::ALL,
            reason: $reason,
        );
        if ($plugin->pageCache->isCacheGeneratorRequest()) {
            return $groupDecision(Decision::WINNER_NOT_FOR_VISITOR, 'Blitz\'s generator gets the original');
        }
        if (!VisitorGroups::matches($test->targeting, $plugin->segments->getCurrentGroups())) {
            return $groupDecision(Decision::WINNER_NOT_FOR_VISITOR, 'Not in the winner\'s group');
        }

        return $groupDecision(Decision::WINNER, 'The winner, shown to its group');
    }

    /**
     * A running test's page, or a page below it
     *
     * @param array<string, mixed>|null $cascade
     */
    private function decideRunningTest(Test $test, ?array $cascade): Decision
    {
        $plugin = ABTestCraft::getInstance();
        // The response depends on the visitor's variant cookie, so it must never be stored in a shared/full-page
        // cache (Blitz, CDN, proxy): every decision here is `excluded`
        $decision = fn(string $kind, string $reason, array $more = []) => new Decision(...[
            'kind' => $kind,
            'test' => $test,
            'excluded' => true,
            'cascade' => $cascade,
            'reason' => $reason,
            ...$more,
        ]);

        // Blitz's cache generator isn't a real visitor: render the control without assigning a variant, setting
        // cookies, or counting an impression
        if ($plugin->pageCache->isCacheGeneratorRequest()) {
            return $decision(Decision::GENERATOR, 'Blitz\'s generator gets the original');
        }

        // Without its variant entry (trashed, or not on this site) a test can't show the variant, and counting
        // visitors as "variant" while they see the original would corrupt the results
        foreach ($test->getActiveVersionKeys() as $key) {
            if (Variant::isVariantKey($key) && !$plugin->routing->variantEntry($test, $key)) {
                return $decision(
                    Decision::UNAVAILABLE,
                    "Test '{$test->handle}' is running but the entry for {$key} is missing; nobody is assigned"
                );
            }
        }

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

        // Previews, bots, control panel users and visitors without consent see the control, with no assignment,
        // cookies or impression
        if ($filter->shouldExcludeRequest()) {
            return $decision(Decision::EXCLUDED, 'Not a visitor the test counts');
        }

        // Nobody joins on a page shown in answer to a form they sent (its errors, its next step): someone who had
        // just accepted cookies there saw the original until then. It could turn into the variant in the middle of
        // the form, without what they had filled in, and their conversion counted for it (R24-JZ-1, KA-1)
        // The same when the form answers with a redirect, and on a page below the tested one that's the test's own
        // goal: who comes there first has seen neither version, and counted as converted at once (R25-LB-1, LB-2)
        $isPost = Craft::$app->getRequest()->getIsPost();
        $isFormAnswer = !$isPost && FormAnswer::isFor($test);
        $mayJoin = !$isPost
            && !$isFormAnswer
            && !($cascade !== null && $plugin->pageVisits->isGoalPage($test));

        return $decision(Decision::VISITOR, 'A visitor', [
            'visitor' => $plugin->assignment->findVisitor($test),
            'mayJoin' => $mayJoin,
            'isFormAnswer' => $isFormAnswer,
            'isFramePrefetch' => $isFramePrefetch,
        ]);
    }
}
