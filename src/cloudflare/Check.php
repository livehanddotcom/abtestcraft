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
    ];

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
     * Have the page checked in the background, if it's time to
     *
     * @return bool Whether it has passed
     */
    public function refresh(string $address): bool
    {
        [$result, $time] = $status = $this->status($address);
        $age = time() - $time;
        if ($result === null || $age >= ($result === Probe::PASSED ? self::DAY : self::RETRY)) {
            $cache = Craft::$app->getCache();
            $isPaused = $cache->get(self::key('pause', $address, true));
            // Not another while that one waits, for a queue that has stopped
            if (!$isPaused && $cache->add(self::key('queued', $address), 1, self::RETRY)) {
                QueuedJobs::push(new CheckCloudflareJob(['address' => $address]));
            }
        }

        return self::isPass($status);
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
            $this->save($address, self::DOUBTED, '');

            return;
        }
        $cache->delete(self::key('result', $address));
        $this->refresh($address);
    }

    /**
     * Check a page of each host for someone who's waiting, perhaps just after changing the rules: those take a moment
     * to reach all of Cloudflare, so it tries for a quarter of a minute.
     *
     * @param array<string, string> $hosts Host => the address to check (Setup::hosts())
     * @return array<string, bool> Host => whether it passed
     */
    public function runAll(array $hosts): array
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
                if (!in_array($result, self::FROM_RULES, true)) {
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
        try {
            [$result, $detail] = [$probe->result(), $probe->detail];
        } catch (GuzzleException $e) {
            // Without cURL's link to its error codes
            $why = (string) preg_replace('/ \(see .*$/s', '', $e->getMessage());
            [$result, $detail] = ['unreachable', mb_strimwidth($why, 0, 200, '…')];
        }
        $doubts = (int) Craft::$app->getCache()->get(self::key(self::DOUBTED, $address));
        $result = $result === Probe::PASSED && $doubts >= self::DOUBTS ? self::DOUBTED : $result;
        $this->save($address, $result, $detail);

        return $result;
    }

    /** @return array{result: string, time: int, address: string, detail: string}|null The last check on a host */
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

    /** @return array{0: string|null, 1: int} The page's last result, and when */
    public function status(string $address): array
    {
        $result = Craft::$app->getCache()->get(self::key('result', $address));

        return is_array($result) ? $result : [null, 0];
    }

    /** @param array{0: string|null, 1: int} $status */
    private static function isPass(array $status): bool
    {
        return $status[0] === Probe::PASSED && $status[1] > time() - self::DAY - 3600;
    }

    private function save(string $address, string $result, string $detail): void
    {
        $cache = Craft::$app->getCache();
        $cache->delete(self::key('queued', $address));
        $cache->set(self::key('result', $address), [$result, time()], self::DAY + 7200);
        $cache->set(self::key('last', $address, true), [
            'result' => $result, 'time' => time(), 'address' => $address, 'detail' => $detail,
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
