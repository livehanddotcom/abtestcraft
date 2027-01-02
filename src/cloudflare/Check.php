<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use livehand\abtestcraft\helpers\QueuedJobs;
use livehand\abtestcraft\jobs\CheckCloudflareJob;
use yii\base\Component;

/**
 * Has each page checked at its own address (Probe) before any visitor gets a copy of it, and again every day: the
 * rules an owner adds later can make Cloudflare mix up versions too.
 */
final class Check extends Component
{
    private const CACHE = 'abtestcraft.cloudflare.';

    private const DAY = 86400;

    /** A page that failed is tried again after an hour, and no other page of the site for ten minutes */
    private const RETRY = 3600;
    private const PAUSE = 600;

    /** Visitors shown the wrong version this many times in a day: the page's copies stop, whatever the check says */
    private const DOUBTS = 5;
    public const DOUBTED = 'doubts';

    /** Results that new or changed rules can still turn into a pass once all of Cloudflare has them */
    private const FROM_RULES = [
        'not-rewritten', 'mixed', 'not-kept', 'browser-ttl', 'private-kept', 'session', 'kept-for-all',
        Probe::NOT_LISTED, Probe::QUERY_LOST, 'kept-for-new',
    ];

    /**
     * This many pages of a version for people who are new, over so many seconds, and not one was reported
     * (expectReport()): then something keeps their browsers from it, as it seems. Each is a page from this server, and
     * many more people can have had Cloudflare's copies meanwhile. If it was only bots, little is lost: there are
     * copies again with the first report.
     */
    private const SILENT = 10;
    private const SILENT_FOR = 60;

    /** For so long it's known that visitors' browsers report a version of a page (unreported()) */
    private const REPORTED_FOR = 2 * self::DAY;

    /** Why people who are new don't get copies of a page, besides what a check of it found (obstacleForNew()) */
    public const UNCHECKED = 'unchecked';
    public const UNREPORTED = 'unreported';

    /** Seconds between tries in that case */
    public int $wait = 3;

    /** Seconds after which it doesn't try again: someone's waiting, and a page can be slow */
    public int $most = 25;

    private ?ClientInterface $client = null;

    public function setClient(ClientInterface $client): void
    {
        $this->client = $client;
    }

    /** Whether the page's address passed in the last day (and an hour, for the next check to run) */
    public function hasPassed(string $address): bool
    {
        return self::isPass($this->status($address));
    }

    /**
     * Why people who are new to the site don't get copies of the page (Status::explainForNew()), or null if they can
     *
     * @param string[] $labels The test's versions
     */
    public function obstacleForNew(string $address, array $labels): ?string
    {
        $status = $this->status($address);
        $isPass = self::isPass($status);

        return match (true) {
            // (What the web server says about scripts, it mostly says on every page)
            !$isPass && ($this->last($address)['forNew'] ?? null) === Probe::POLICY => Probe::POLICY,
            !$isPass => self::UNCHECKED,
            $status[2] !== Probe::PASSED => $status[2] ?? self::UNCHECKED,
            $this->unreported($address, $labels) !== [] => self::UNREPORTED,
            default => null,
        };
    }

    /**
     * The versions of a page that visitors' browsers don't report, as far as is known. Until they do, nobody new gets
     * a copy of any version: that leaves counting them to their browsers, and something in one version, or on the way,
     * can stop its reports. It would seem to have few visitors, and the ones who are found later, by what they bought,
     * would make it the winner.
     *
     * @param string[] $labels The test's versions
     * @return string[]
     */
    public function unreported(string $address, array $labels): array
    {
        $reported = Craft::$app->getCache()->get(self::key('reported', $address)) ?: [];
        $isOver = static fn(string $label) => ($reported[$label] ?? 0) <= time() - self::REPORTED_FOR;

        return array_values(array_filter($labels, $isOver));
    }

    /**
     * A visitor's browser reported the page: have it checked in the background, if it's time to
     *
     * @param string $label The version it is of
     * @return bool Whether it has passed
     */
    public function refresh(string $address, string $label): bool
    {
        $cache = Craft::$app->getCache();
        $key = self::key('reported', $address);
        $reported = $cache->get($key) ?: [];
        // (Once an hour is enough)
        if (($reported[$label] ?? 0) <= time() - self::RETRY) {
            $cache->set($key, [$label => time()] + $reported, self::REPORTED_FOR);
        }
        $silent = self::key("silent.$label", $address);
        if ($cache->exists($silent)) {
            $cache->delete($silent);
        }
        [$result, $time, $forNew] = $status = $this->status($address);
        $age = time() - $time;
        $isDue = match (true) {
            $result === null, $age >= self::DAY => true,
            $result !== Probe::PASSED => $age >= self::RETRY,
            // New visitors could get copies too: it's on Cloudflare's list, perhaps only since the check
            $forNew !== Probe::PASSED => self::isListed($address, $age >= self::RETRY ? 0 : $time),
            default => false,
        };
        if ($isDue) {
            $this->queue($address);
        }

        return self::isPass($status);
    }

    /**
     * Someone new gets a page that counts them once their browser reports it
     *
     * @param string $label Its version: one can be silent while browsers report the others
     * @return bool Whether browsers still do. If not, it's as if none had ever reported this version, until one does.
     *         (A firewall can stop their reports. Or the web server says since today which scripts may run.)
     */
    public function expectReport(string $address, string $label): bool
    {
        $cache = Craft::$app->getCache();
        $silent = self::key("silent.$label", $address);
        [$pages, $since] = $cache->get($silent) ?: [0, time()];
        if ($pages < self::SILENT || time() - $since < self::SILENT_FOR) {
            $cache->set($silent, [$pages + 1, $since], self::DAY);

            return true;
        }
        // (refresh() ends the silence)
        $key = self::key('reported', $address);
        $cache->set($key, array_diff_key($cache->get($key) ?: [], [$label => 0]), self::REPORTED_FOR);
        $this->queue($address);

        return false;
    }

    /**
     * It isn't known whether visitors from ads get the same page as others: a check finds out
     *
     * @param string $page What the page is now. As long as it's the same, once a day will do.
     */
    public function again(string $address, string $page): void
    {
        $cache = Craft::$app->getCache();
        $isDone = self::key('again', "$address $page");
        // (A page that's another one every few minutes would never be done)
        if (!$cache->exists($isDone) && $cache->add(self::key('again', $address), 1, self::PAUSE)) {
            $cache->set($isDone, 1, self::DAY);
            $this->queue($address);
        }
    }

    /** Have the page checked in the background, unless that's to happen already or its host has failed just now */
    public function queue(string $address): void
    {
        $cache = Craft::$app->getCache();
        $isPaused = $cache->get(self::key('pause', $address, true));
        // Not another while that one waits, for a queue that has stopped
        if (!$isPaused && $cache->add(self::key('queued', $address), 1, self::RETRY)) {
            QueuedJobs::push(new CheckCloudflareJob(['address' => $address]));
        }
    }

    /** A visitor was shown a copy of this page that isn't theirs: none are handed out until it's checked again */
    public function doubt(string $address): void
    {
        $cache = Craft::$app->getCache();
        if ($this->status($address)[0] !== Probe::PASSED || !$cache->add(self::key('doubted', $address), 1, 60)) {
            return;
        }
        $doubts = (int) $cache->get(self::key(self::DOUBTED, $address)) + 1;
        $cache->set(self::key(self::DOUBTED, $address), $doubts, self::DAY);
        Craft::warning("A visitor was shown another version's copy of $address by Cloudflare", 'abtestcraft');
        if ($doubts >= self::DOUBTS) {
            $this->save($address, self::DOUBTED);

            return;
        }
        $cache->delete(self::key('result', $address));
        $this->queue($address);
    }

    /**
     * Check a page of each host for someone who's waiting, perhaps just after changing the rules: those take a moment
     * to reach all of Cloudflare, so it tries for a quarter of a minute.
     *
     * @param array<string, string> $hosts Host => the address to check (Setup::hosts())
     * @param string[]|null $changed Hosts whose rules were just changed, if that's known: others have nothing to wait
     *        for
     * @return array<string, bool> Host => whether it passed (for people who come back)
     */
    public function runAll(array $hosts, ?array $changed = null): array
    {
        $passed = array_fill_keys(array_keys($hosts), false);
        foreach ($hosts as $address) {
            if (($this->last($address)['result'] ?? null) !== Probe::PASSED) {
                // It can have been wrong for other pages too
                $this->forget();
                break;
            }
        }
        $started = time();
        for ($try = 0; $try < 5 && $hosts !== [] && time() - $started <= $this->most; $try++) {
            sleep($try === 0 ? 0 : $this->wait);
            foreach ($hosts as $host => $address) {
                $result = $this->run($address);
                $passed[$host] = $result === Probe::PASSED;
                // (Not every page is on the list, and needs to be)
                $forNew = self::isListed($address) ? $this->status($address)[2] : null;
                $canChange = $changed === null || in_array($host, $changed, true);
                if (!$canChange || array_intersect([$result, $forNew], self::FROM_RULES) === []) {
                    unset($hosts[$host]);
                }
            }
        }

        return $passed;
    }

    /** Check the page now: Probe::PASSED, or what's wrong (Status::explain()) */
    public function run(string $address): string
    {
        $this->client ??= Craft::createGuzzleClient([
            'timeout' => 10,
            'allow_redirects' => false,
            'http_errors' => false,
        ]);
        $probe = new Probe($address, $this->client);
        [$result, $detail] = self::ask($probe, static fn() => $probe->result());
        [$forNew] = $result === Probe::PASSED ? self::ask($probe, static fn() => $probe->resultForNew()) : [null];
        if ($forNew === Probe::PASSED) {
            try {
                $probe->openWithParameters();
            } catch (GuzzleException) {
                // Visitors from ads get their pages from here until the next check
            }
        }
        $doubts = (int) Craft::$app->getCache()->get(self::key(self::DOUBTED, $address));
        $result = $result === Probe::PASSED && $doubts >= self::DOUBTS ? self::DOUBTED : $result;
        $this->save($address, $result, $detail, $forNew);

        return $result;
    }

    /**
     * @param \Closure(): string $do
     * @return array{0: string, 1: string} What it found, and more about that
     */
    private static function ask(Probe $probe, \Closure $do): array
    {
        try {
            return [$do(), $probe->detail];
        } catch (GuzzleException $e) {
            // Without cURL's link to its error codes
            $why = (string) preg_replace('/ \(see .*$/s', '', $e->getMessage());

            return ['unreachable', mb_strimwidth($why, 0, 200, '…')];
        }
    }

    /**
     * @return array{result: string, time: int, address: string, detail: string, forNew: string|null}|null The last
     *         check on a host
     */
    public function last(string $address): ?array
    {
        $last = Craft::$app->getCache()->get(self::key('last', $address, true));

        return is_array($last) ? $last : null;
    }

    /** Forget every page's result: the zone's rules have changed */
    public function forget(): void
    {
        Craft::$app->getCache()->set(self::CACHE . 'since', bin2hex(random_bytes(4)), 0);
    }

    /** @return array{0: string|null, 1: int, 2: string|null} The page's last result, when, and new visitors' */
    public function status(string $address): array
    {
        $result = Craft::$app->getCache()->get(self::key('result', $address));

        return is_array($result) ? $result : [null, 0, null];
    }

    /** Whether a page is on the list that Cloudflare got from here, at this time or later, and still goes by */
    public static function isListed(string $address, int $since = 0): bool
    {
        $listed = Connection::pages(Address::host($address));

        return $listed !== null && $listed['since'] >= $since && $listed['until'] > time()
            && in_array(Address::path($address), $listed['paths'], true);
    }

    /** @param array{0: string|null, 1: int, 2: string|null} $status */
    private static function isPass(array $status): bool
    {
        return $status[0] === Probe::PASSED && $status[1] > time() - self::DAY - 3600;
    }

    private function save(string $address, string $result, string $detail = '', ?string $forNew = null): void
    {
        $cache = Craft::$app->getCache();
        $cache->delete(self::key('queued', $address));
        $cache->set(self::key('result', $address), [$result, time(), $forNew], self::DAY + 7200);
        $cache->set(self::key('last', $address, true), [
            'result' => $result, 'time' => time(), 'address' => $address, 'detail' => $detail, 'forNew' => $forNew,
        ], self::DAY * 30);
        if ($result === Probe::PASSED) {
            $cache->delete(self::key('pause', $address, true));
        } else {
            $cache->set(self::key('pause', $address, true), 1, self::PAUSE);
        }
    }

    private static function key(string $what, string $address, bool $isForHost = false): string
    {
        $since = Craft::$app->getCache()->get(self::CACHE . 'since');
        $of = $isForHost ? Address::host($address) : $address;

        return self::CACHE . "$what." . sha1("$since $of");
    }
}
