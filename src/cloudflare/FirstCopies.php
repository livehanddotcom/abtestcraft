<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use craft\web\Response;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\LastHandler;
use livehand\abtestcraft\helpers\TestedPages;
use livehand\abtestcraft\helpers\VisitorGroups;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\readypages\KnownVersion;
use livehand\abtestcraft\readypages\PageRequest;
use livehand\abtestcraft\readypages\PageStore;
use livehand\abtestcraft\services\AssignmentService;
use livehand\abtestcraft\services\ReadyPagesService;
use yii\base\Component;

/**
 * Lets Cloudflare hand people who are new to the site their first page.
 *
 * Cloudflare draws a number for them (NewVisitorRules), and the number says which version they get (FirstVisit). When
 * it has no copy under that number it passes the request on, and the answer is the copy, if there's a page that
 * everyone new gets. If there isn't, they get a page of their own, in the same version. Either way their browser puts
 * them in the test (JoinScript).
 *
 * On a page that didn't pass the check, this server does that as always: browsers may not be able to.
 */
final class FirstCopies extends Component
{
    /** Why a test's new visitors can't get copies (obstacle()) */
    public const NOT_FOR_ALL = 'notForAll';
    public const CONSENT = 'consent';
    public const SPLIT = 'split';
    public const OWN_RULES = 'ownRules';

    /** With these, a visitor's browser can't put them in the test at all */
    private const NOT_BY_BROWSERS = [self::CONSENT, self::OWN_RULES, Probe::POLICY];

    /** Cloudflare can still have a copy of this page for people who are new (answer()) */
    private const GIVEN = 'abtestcraft.cloudflare.given.';

    /** Someone new whose page is being made (joinAtTheEnd()) */
    private ?Decision $joining = null;

    /** The version of someone new to this test, if Cloudflare drew a number for them: on the page they came to */
    public function versionFor(Test $test): ?string
    {
        $visit = ABTestCraft::getInstance()->cloudflareCopies->firstVisit();
        if ($visit === null) {
            return null;
        }
        $siteId = (int) Craft::$app->getSites()->getCurrentSite()->id;
        $page = TestedPages::testAt($siteId, Craft::$app->getRequest()->getPathInfo());

        // (Of no other test: whoever gets this version here would always get the same one there)
        return $page !== null && abs($page[0]) === (int) $test->id
            ? $visit->version(ReadyPagesService::sharesOf($test))
            : null;
    }

    /**
     * Why a test's visitors can't get their first page from Cloudflare, or null if they can: it's for everyone, without
     * asking them first, and the numbers can be shared out as they are
     */
    public static function obstacle(Test $test): ?string
    {
        return match (true) {
            !VisitorGroups::isEveryone($test->targeting) => self::NOT_FOR_ALL,
            ABTestCraft::getInstance()->consent->isRequired() => self::CONSENT,
            FirstVisit::versions(ReadyPagesService::sharesOf($test)) === [] => self::SPLIT,
            ABTestCraft::getInstance()->assignment::class !== AssignmentService::class => self::OWN_RULES,
            default => null,
        };
    }

    /**
     * What else keeps a page from having copies for people who are new, until its address is checked: something in one
     * of its versions
     *
     * @param array<string, KnownVersion> $versions What's known about the page
     * @return array<string, string> By version (Names::obstacleForNew()). None if all can have them.
     */
    public static function obstaclesOn(array $versions, Test $test, int $now): array
    {
        $obstacles = [];
        foreach (ReadyPagesService::versionsOf($test) as $label) {
            $known = $versions[$label] ?? null;
            $obstacles[$label] = $known === null ? Names::NOT_FOR_ALL_NEW : Names::obstacleForNew($known, $now);
        }

        return array_filter($obstacles);
    }

    /** Whether there's a page for this visitor that everyone new gets, as far as can be told without the test */
    public function hasPageFor(PageRequest $view, PageStore $store): bool
    {
        $visit = ABTestCraft::getInstance()->cloudflareCopies->firstVisit();
        $versions = array_diff_key($store->versions(), array_flip(ReadyPagesService::NO_VERSIONS));

        return $visit !== null && self::placesIn($versions, $visit, $view) !== null;
    }

    /**
     * The version of someone whose browser puts them in the test, or null if it's done here
     *
     * Also if their page has to be made here. Cloudflare asks for pages that nobody opens: for the next one, while
     * it still hands out an old copy. If the answer isn't one it keeps, whoever was counted for it would be someone
     * who never came. So it stays this way until the last copy is gone, whatever has changed since it was made.
     */
    public function versionJoined(Test $test, bool $isCascaded): ?string
    {
        $plugin = ABTestCraft::getInstance();
        $isNew = $plugin->cloudflareCopies->firstVisit() !== null
            // (Nobody joins there: VersionDecider::commit())
            && !($isCascaded && $plugin->pageVisits->isGoalPage($test));
        $address = $isNew ? Copies::address(isBare: false) : null;
        if ($address === null) {
            return null;
        }
        $obstacle = self::obstacleAt($address, $test);
        $isByBrowser = $obstacle === null || (!in_array($obstacle, self::NOT_BY_BROWSERS, true)
            && Craft::$app->getCache()->exists(self::GIVEN . sha1($address)));

        return $isByBrowser ? $plugin->assignment->expectedVersion($test, true) : null;
    }

    /** Why people who are new can't get copies of the page at this address, or null if they can */
    private static function obstacleAt(string $address, Test $test): ?string
    {
        return self::obstacle($test) ?? ABTestCraft::getInstance()->cloudflareCheck->obstacleForNew($address);
    }

    /**
     * Make the page that everyone new gets in this version the answer for everyone with this visitor's number
     *
     * @param string $label The version they get (versionJoined())
     * @return bool Whether it's done. If not, they get a page of their own.
     */
    public function answer(Response $response, PageRequest $view, PageStore $store, Test $test, string $label): bool
    {
        $visit = ABTestCraft::getInstance()->cloudflareCopies->firstVisit();
        $shares = ReadyPagesService::sharesOf($test);
        $known = array_replace(array_fill_keys(array_keys($shares), null), $store->versions());
        // (Those with a number that's left over don't all get the same version)
        $places = $visit?->isShared($shares) === true
            ? self::placesIn(array_intersect_key($known, $shares), $visit, $view)
            : null;
        $address = $places === null ? null : Copies::address(isBare: false);
        if ($visit === null || $places === null || $address === null || self::obstacleAt($address, $test) !== null) {
            return false;
        }
        if ($visit->query !== '' && !self::isSameForAds($known, $places)) {
            ABTestCraft::getInstance()->cloudflareCheck->again($address, self::namesOf($known, $places));

            return false;
        }
        $page = $store->pageAt($label, $places[$label], $view->now);
        if ($page === null || !Names::isForAllNew($page)) {
            return false;
        }
        $copy = new Copy(JoinScript::putIn($page, $test, $label, $address), $view->before, $page['until'] - $view->now);
        $copy->putIn($response);
        // (And a minute for the way there)
        Craft::$app->getCache()->set(self::GIVEN . sha1($address), 1, Copy::LASTS + 60);

        return true;
    }

    /**
     * A page for one visitor with the script that puts them in the test, or null if it has no room for that
     *
     * @param array<string, mixed> $page See JoinScript::putIn()
     * @return array<string, mixed>|null
     */
    public function withScript(array $page, Test $test, string $label): ?array
    {
        $address = Copies::address(isBare: false);

        return ($page['join'] ?? null) === null || $address === null
            ? null
            : JoinScript::putIn($page, $test, $label, $address, isCopy: false);
    }

    /** The page that's being made for someone new gets the script once nothing else is done to it */
    public function joinAtTheEnd(Decision $decision): void
    {
        $response = Craft::$app->getResponse();
        if ($this->joining === null && $response instanceof Response) {
            $response->on(Response::EVENT_AFTER_PREPARE, fn() => LastHandler::add(
                $response,
                'Having someone new join a test',
                fn() => $this->join($response),
            ));
        }
        // (The page can be made again in the same request)
        $this->joining = $decision;
    }

    private function join(Response $response): void
    {
        [$test, $label] = [$this->joining?->test, $this->joining?->version];
        // (Its template can have sent them elsewhere)
        $isShown = $response->getStatusCode() === 200 && $response->stream === null
            && Craft::$app->getErrorHandler()->exception === null;
        if ($this->joining === null || $test === null || $label === null || !$isShown) {
            return;
        }
        $html = (string) $response->content;
        $page = $this->withScript(['html' => $html, 'join' => JoinScript::placeIn($html)], $test, $label);
        if ($page !== null) {
            $response->content = $page['html'];
            if ($response->getHeaders()->has('content-length')) {
                $response->getHeaders()->set('content-length', (string) strlen($page['html']));
            }

            return;
        }
        // (Compressed, say)
        $plugin = ABTestCraft::getInstance();
        $decision = $plugin->decider->commit($this->joining);
        if ($decision->counted && $decision->version !== null) {
            $plugin->assignment->countNewVisitors();
            $plugin->tracking->recordImpression($test, $decision->version);
        }
    }

    /**
     * Whether the page is the same in each version, whatever an ad adds to its address. The check opened it with all
     * of that (Probe::openWithParameters()), as it is now: something on it can have changed since the last one.
     *
     * @param array<string, KnownVersion|null> $versions
     * @param array<string, int> $places Where the page is that everyone new gets, by version
     */
    public static function isSameForAds(array $versions, array $places): bool
    {
        $isSame = static fn(string $label) => $versions[$label]
            ?->seen->isSameWith($places[$label], NewVisitorRules::AD_PARAMS) ?? false;

        return array_filter(array_keys($places), $isSame) === array_keys($places);
    }

    /**
     * What the page is now, in short: another one after each change
     *
     * @param array<string, KnownVersion|null> $versions
     * @param array<string, int> $places
     */
    private static function namesOf(array $versions, array $places): string
    {
        return implode(' ', array_map(
            static fn(string $label) => ($versions[$label]?->seen->pages()[$places[$label]] ?? [])['name'] ?? '',
            array_keys($places),
        ));
    }

    /**
     * Where the page is that everyone new gets, in each version. Null unless there's one in all of them: how long a
     * page takes changes what people do on it, and it changes who counts them too.
     *
     * @param array<string, KnownVersion|null> $versions
     * @return array<string, int>|null
     */
    private static function placesIn(array $versions, FirstVisit $visit, PageRequest $view): ?array
    {
        $places = [];
        foreach ($versions as $label => $known) {
            $place = $known === null
                ? null
                : Names::placeForNew($known, $visit->query !== '', $view->now, $view->visitor);
            // (One that's due to be made again is made for the next visitor of its version)
            if ($place === null || $known->seen->pages()[$place]['until'] <= $view->now) {
                return null;
            }
            $places[$label] = $place;
        }

        return $places === [] ? null : $places;
    }
}
