<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use craft\web\Request;
use craft\web\Response;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\readypages\OtherCaches;
use livehand\abtestcraft\readypages\PageRequest;
use livehand\abtestcraft\readypages\PageStore;
use livehand\abtestcraft\services\AssignmentService;
use livehand\abtestcraft\services\ReadyPagesService;
use yii\base\Component;

/**
 * Lets Cloudflare hand returning visitors the ready page of the version they're in. (New ones: FirstCopies.)
 *
 * The server says which copy, the visitor's browser carries its name in a cookie for that page, and Cloudflare only
 * looks it up (Rules). When Cloudflare doesn't have the copy, it passes on the visitor's own request: they get their
 * page as always, and if that's the one they asked for, the answer is the copy.
 *
 * A visitor gets a name for the page the server has just sent them, once their browser has reported that it was shown.
 * So browsers that don't report their views get every page from the server, where they're counted.
 */
final class Copies extends Component
{
    /** How many days a visitor's browser remembers a copy's name: then their page comes from the server once more */
    private const REMEMBERED = 7;

    /** How many views Cloudflare answered on a day, roughly: for people, to see what it does */
    private const VIEWS = 'abtestcraft.cloudflare.views.';

    /** Who has just counted a view with a copy's name, for as long as the other one can still come (isSameView()) */
    private const COUNTED = 'abtestcraft.cloudflare.counted.';
    private const HERE = 'here';
    private const BROWSER = 'browser';
    /** Nobody yet: their request for it has only just come in */
    private const ASKED = 'asked';
    private const SAME_VIEW = 60;

    /** The copy this request asks for, or '' for a name that can't be one. Null for an ordinary request. */
    private ?string $asked = null;

    private ?FirstVisit $first = null;

    private ?ProbeVisit $check = null;

    /**
     * Take what the rules put in the address out of it, before Craft, Blitz or a template reads it: from here on it's
     * the visitor's ordinary request. Also when Cloudflare isn't connected: the rules can still be there.
     */
    public function begin(Request $request): void
    {
        $this->check = ProbeVisit::of($request);
        $this->first = FirstVisit::of($request);
        if (!isset($_GET[Rules::PARAM])) {
            if (isset($_COOKIE[Rules::COOKIE]) && !isset($_COOKIE[AssignmentService::MARKER_COOKIE])) {
                // Not in any test now. Once they are again, it could be the copy of another version than theirs.
                $this->take($request->getUrl());
            }

            return;
        }
        $name = $_GET[Rules::PARAM];
        $isName = is_string($name) && preg_match('/^c[a-f0-9]{19}$/D', $name) === 1;
        $this->asked = $isName && $request->getIsGet() ? $name : '';

        $address = $request->getUrl();
        $own = $this->first->query ?? '';
        parse_str($own, $values);
        $params = $request->getQueryParams();
        unset($params[Rules::PARAM], $_GET[Rules::PARAM], $_REQUEST[Rules::PARAM]);
        $_GET += $values;
        $_REQUEST += $values;
        foreach (['REQUEST_URI', 'QUERY_STRING', 'REDIRECT_QUERY_STRING'] as $key) {
            if (is_string($_SERVER[$key] ?? null)) {
                $_SERVER[$key] = self::withoutName($_SERVER[$key], $own, $key !== 'REQUEST_URI');
            }
        }
        $request->setQueryParams($params + $values);
        $request->setUrl(self::withoutName($address, $own, false));

        // Unless this ends in a copy (answer()): whatever answers, Cloudflare doesn't keep it, and the visitor's
        // browser forgets the name. Their page has the current one.
        Caching::forbid();
        if ($this->check === null && $this->first === null) {
            $this->take($address);
            if ($this->asked !== '' && self::visitorId() !== '') {
                $note = [self::ASKED, time() + self::SAME_VIEW];
                Craft::$app->getCache()->add(self::countedKey($this->asked), $note, self::SAME_VIEW);
            }
        }
    }

    /** What Cloudflare said about this request, if it's someone's first visit */
    public function firstVisit(): ?FirstVisit
    {
        return $this->first;
    }

    /** This request, if it's one of the plugin's own check */
    public function check(): ?ProbeVisit
    {
        return $this->check;
    }

    /** Whether this request came with a copy's name: Cloudflare would keep the answer if it said so */
    public function isAsked(): bool
    {
        return $this->asked !== null;
    }

    /**
     * Make the visitor's page the answer for everyone in their version, if it's the copy that was asked for
     *
     * @param array<string, mixed> $page Their page, as PageStore has it
     * @param string $label Their version
     * @return bool Whether it's done. If not, they're to be counted, and get their page as always.
     */
    public function answer(
        Response $response,
        PageRequest $view,
        PageStore $store,
        Test $test,
        string $label,
        array $page,
    ): bool {
        $plugin = ABTestCraft::getInstance();
        $left = $page['until'] - $view->now;
        // (Not someone who's new to the test: a copy puts nobody in it)
        $isTheirs = $this->asked !== null && $this->asked !== '' && $left > 0
            && $plugin->assignment->getVisitorVariant($test) === $label
            && self::nameFor($view, $store, $test, $label) === $this->asked;
        $address = $isTheirs ? self::address() : null;
        if ($address === null || !$plugin->cloudflareCheck->hasPassed($address)) {
            return false;
        }
        // (It's counted when their browser reports it, and only then)
        Craft::$app->getCache()->delete(self::countedKey((string) $this->asked));
        $page = (new Mark(Mark::COPY, (int) $test->id, $label, (string) $this->asked, $address))->putIn($page);
        (new Copy($page, $view->before, $left))->putIn($response);

        return true;
    }

    /**
     * The visitor's page as it's sent from here: with the copy to get the next time on it, if there's one, or just
     * with something to report, if only people who are new can get copies
     *
     * @param array<string, mixed> $page As PageStore has it
     * @return array<string, mixed>
     */
    public function withNext(array $page, PageRequest $view, PageStore $store, Test $test, string $label): array
    {
        try {
            $name = self::nameFor($view, $store, $test, $label);
            $isReported = $name !== null || self::isForNew($page, $view, $store, $test);
            $address = $isReported ? self::address() : null;

            return $address === null
                ? $page
                : (new Mark(Mark::NEXT, (int) $test->id, $label, $name ?? Mark::NO_COPY, $address))
                    ->putIn($page, self::visitorId());
        } catch (\Throwable $e) {
            FailOpen::log('Finding a visitor\'s copy at Cloudflare', $e);

            return $page;
        }
    }

    /**
     * Whether people who are new could get copies of a page, and this visitor's browser can say that it was shown
     *
     * @param array<string, mixed> $page As PageStore has it
     */
    private static function isForNew(array $page, PageRequest $view, PageStore $store, Test $test): bool
    {
        return self::visitorId() !== '' && $page['mark'] !== null
            && FirstCopies::obstacle($test) === null
            && FirstCopies::obstaclesOn($store->versions(), $test, $view->now) === [];
    }

    /** '' for someone who hasn't got one */
    private static function visitorId(): string
    {
        return (string) ABTestCraft::getInstance()->assignment->getVisitorId();
    }

    private static function nameFor(PageRequest $view, PageStore $store, Test $test, string $label): ?string
    {
        $visitorId = self::visitorId();

        return $visitorId === '' ? null : Names::forVisitor(
            $store->versions(),
            ReadyPagesService::sharesOf($test),
            $label,
            $view->visitor,
            $visitorId,
        );
    }

    /**
     * The page's own address, if the visitor came through Cloudflare to a host that's connected
     *
     * @param bool $isBare Whether it has to be the address they're at, with nothing after it
     */
    public static function address(bool $isBare = true): ?string
    {
        $request = Craft::$app->getRequest();
        // (Where a password is asked for, a page isn't for everyone)
        $isForAll = $request instanceof Request && !$request->getHeaders()->has('Authorization')
            && !isset($_SERVER['PHP_AUTH_USER']) && !($isBare && str_contains($request->getUrl(), '?'));
        $siteId = (int) Craft::$app->getSites()->getCurrentSite()->id;

        return $isForAll && Connection::isOn()
            ? Address::visited($siteId, $request->getPathInfo(), $request->getUrl())
            : null;
    }

    /**
     * A visitor's browser has shown a page with a Mark on it
     *
     * @param bool $isView Whether they opened the page, and didn't just go back to it
     * @param string $url The address they opened it at
     */
    public function reported(string $mark, bool $isView, string $url): void
    {
        $mark = Mark::read($mark, self::visitorId());
        if ($mark === null) {
            return;
        }
        if ($mark->kind === Mark::FIRST) {
            ABTestCraft::getInstance()->segments->cameTo($url);
        }
        $isRight = $mark->kind === Mark::NEXT || $this->copyShown($mark, $isView);
        // (After that, which can doubt the check. A page that's always there needs it every day too.)
        $hasPassed = Connection::isOn()
            && ABTestCraft::getInstance()->cloudflareCheck->refresh($mark->address, $mark->label);
        if ($mark->kind === Mark::COPY) {
            if (!$isRight || !$hasPassed) {
                $this->take($mark->address);
            }
        } elseif ($mark->kind === Mark::NEXT && $mark->copy !== Mark::NO_COPY && $hasPassed) {
            $path = Address::path($mark->address);
            // (No longer than the cookies that say who they are, which were renewed with the page)
            $days = min(self::REMEMBERED, max(1, ABTestCraft::getInstance()->getSettings()->cookieDuration));
            $this->sendCookie($path, Rules::shape($path) . "~$mark->copy~", time() + $days * 86400);
            // (If they've just asked for it, it was they who got the page from here that was counted)
            Craft::$app->getCache()->delete(self::countedKey($mark->copy));
        }
    }

    /** The same by someone who isn't counted, or not any more: their page comes from the server again */
    public function reportedByOther(string $mark): void
    {
        $mark = Mark::read($mark, '');
        if ($mark === null) {
            return;
        }
        $this->take($mark->address);
        if ($mark->kind === Mark::FIRST && !ABTestCraft::getInstance()->consent->hasConsent()) {
            ABTestCraft::getInstance()->consent->removeCookies();
        }
    }

    /** Whether the view that's about to be counted here was already, as the visitor's browser has reported it */
    public function isReported(): bool
    {
        return $this->asked !== null && $this->asked !== '' && self::isSameView($this->asked, self::HERE);
    }

    /**
     * Whether the other one of the two has just counted this view. When a copy is out of date, Cloudflare still hands
     * it out, and asks for the next one with that visitor's request. This server counts that as a view if it has no
     * copy to give, and their browser reports the old one: whichever comes first. (That can be the report, while this
     * server is still making the page.)
     *
     * @param bool $isLast Whether the other one won't come after this, unless it's here already
     */
    private static function isSameView(string $copy, string $by, bool $isLast = false): bool
    {
        [$cache, $key] = [Craft::$app->getCache(), self::countedKey($copy)];
        $note = [$by, time() + self::SAME_VIEW];
        if (!$isLast && $cache->add($key, $note, self::SAME_VIEW)) {
            return false;
        }
        [$last, $until] = $cache->get($key) ?: [null, 0];
        $last = $until > time() ? $last : null;
        if ($last !== null && $last !== $by && $last !== self::ASKED) {
            $cache->delete($key);

            return true;
        }
        if (!$isLast || $last === self::ASKED) {
            $cache->set($key, $note, self::SAME_VIEW);
        }

        return false;
    }

    private static function countedKey(string $copy): string
    {
        return self::COUNTED . "$copy." . self::visitorId();
    }

    /**
     * A copy was shown: it's counted now, and the visitor's cookies are renewed, as their page does otherwise. (It
     * doesn't put anyone in the test. Someone new has its cookie from the page: JoinScript.)
     *
     * @return bool Whether they can get it again: it was their version, as it is now
     */
    private function copyShown(Mark $mark, bool $isView): bool
    {
        [$label, $isFirst] = [$mark->label, $mark->kind === Mark::FIRST];
        $plugin = ABTestCraft::getInstance();
        $test = $plugin->tests->getTestById($mark->testId);
        if (!$test?->isRunning() || !$test->isVersionActive($label)) {
            return false;
        }
        $theirs = $isFirst
            ? $plugin->assignment->joinReported($test)
            : $plugin->assignment->getOrAssignVariant($test, false, false);
        if ($theirs !== $label) {
            // (Someone new can have opened the page twice at once, and be in the version of the other one)
            if ($theirs !== null && !$isFirst) {
                $plugin->cloudflareCheck->doubt($mark->address);
            }

            return false;
        }
        $isCurrent = !$isFirst && self::isCurrent($mark->address, $test, $label, $mark->copy);
        if ($isView) {
            // (If it's current, they keep its name: the next request with it is another view)
            if ($isFirst || !self::isSameView($mark->copy, self::BROWSER, isLast: $isCurrent)) {
                $plugin->tracking->recordImpression($test, $label);
            }
            if ($mark->copy !== Mark::FROM_HERE) {
                Craft::$app->getCache()->set(self::VIEWS . date('Ymd'), $this->viewsToday() + 1, 2 * 86400);
            }
        }

        return $isCurrent;
    }

    /** Whether nothing on the page changed since a copy was made of it. (Cloudflare isn't told when something does.) */
    private static function isCurrent(string $address, Test $test, string $label, string $copy): bool
    {
        [$request, $cache] = [Craft::$app->getRequest(), Craft::$app->getCache()];
        $site = Craft::$app->getSites()->getSiteById((int) $test->siteId);
        // (As the page's own request had it: the site can go by another scheme than the one it names)
        $key = $site === null || !$request instanceof Request
            ? null
            : PageRequest::keyAt($site, $request->getHostInfo() . Address::path($address));
        if ($key === null) {
            return false;
        }
        $store = new PageStore($cache, Craft::$app->getMutex(), $key, PageRequest::salt(), static fn() => false);
        $known = $store->versions()[$label] ?? null;

        return $known !== null
            && Names::isOf($known, $copy, ReadyPagesService::sharesOf($test), $label, self::visitorId())
            && $known->isCurrent($cache)
            && !OtherCaches::hasMissedOne($cache->get(OtherCaches::LAST_CHANGE));
    }

    public function viewsToday(): int
    {
        return (int) Craft::$app->getCache()->get(self::VIEWS . date('Ymd'));
    }

    /** The visitor's browser forgets the copy for this page: it comes from the server again */
    public function take(string $url): void
    {
        $path = Address::path($url);
        if (Rules::shape($path) !== null) {
            $this->sendCookie($path, '', 1);
        }
    }

    private function sendCookie(string $path, string $value, int $expires): void
    {
        if (!headers_sent()) {
            setcookie(Rules::COOKIE, $value, [
                'expires' => $expires,
                'path' => $path,
                'secure' => Craft::$app->getRequest()->getIsSecureConnection(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    /** @param string $own What belongs there instead */
    private static function withoutName(string $address, string $own, bool $isQuery): string
    {
        [$path, $query] = $isQuery ? ['', $address] : array_pad(explode('?', $address, 2), 2, '');
        $kept = implode('&', array_filter(array_map(
            static fn(string $pair) => explode('=', $pair, 2)[0] === Rules::PARAM ? $own : $pair,
            explode('&', $query),
        ), static fn(string $pair) => $pair !== ''));

        return $path . ($isQuery || $kept === '' ? '' : '?') . $kept;
    }
}
