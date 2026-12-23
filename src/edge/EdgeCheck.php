<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use craft\web\Application;
use craft\web\Request;
use craft\web\Response;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use livehand\abtestcraft\helpers\QueuedJobs;
use livehand\abtestcraft\jobs\CheckCloudflareJob;
use Psr\Http\Message\ResponseInterface;
use yii\base\Component;

/**
 * Proves, at a page's own address, that Cloudflare keeps the copies of its versions and keeps them apart, before any
 * visitor gets one, and again every day: the zone has the owner's other rules too, and they change.
 *
 * It asks for the page as a browser would, through Cloudflare. The plugin answers these requests itself, before the
 * site does anything, with what reached the server and a number that's new in each answer. So an answer that comes
 * twice was kept.
 */
final class EdgeCheck extends Component
{
    public const PASSED = 'passed';
    /** On its requests, signed for the page they're for. On its answers: the copy asked for, and the number. */
    private const HEADER = 'X-ABTestCraft-Check';
    private const CACHE = 'abtestcraft.edge.';

    private const DAY = 86400;
    /** A page that failed is tried again after an hour, and no other page of the site for ten minutes */
    private const RETRY = 3600;
    private const PAUSE = 600;
    /** Visitors shown the wrong version this many times in a day: the page's copies stop, whatever the check says */
    private const DOUBTS = 5;

    /** Results that new or changed rules can still turn into a pass once all of Cloudflare has them */
    private const FROM_RULES = ['not-rewritten', 'mixed', 'not-kept', 'browser-ttl', 'private-kept', 'session'];
    /** @var int Seconds between tries in that case */
    public int $wait = 3;

    /** Whether the page's address passed in the last day (and an hour, for the next check to run) */
    public function passed(string $address): bool
    {
        [$reason, $time] = $this->status($address);

        return $reason === self::PASSED && $time > time() - self::DAY - 3600;
    }

    /** Check the page in the background, if it's time to */
    public function refresh(string $address): void
    {
        [$reason, $time] = $this->status($address);
        $age = time() - $time;
        if ($reason !== null && $age < ($reason === self::PASSED ? self::DAY : self::RETRY)) {
            return;
        }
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
        if ($this->status($address)[0] !== self::PASSED || !$cache->add(self::key('doubted', $address), 1, 60)) {
            return;
        }
        $doubts = (int) $cache->get(self::key('doubts', $address)) + 1;
        $cache->set(self::key('doubts', $address), $doubts, self::DAY);
        Craft::warning("A visitor was shown another version's copy of $address by Cloudflare", 'abtestcraft');
        if ($doubts >= self::DOUBTS) {
            $this->save($address, 'doubts', '');

            return;
        }
        $cache->delete(self::key('result', $address));
        $this->refresh($address);
    }

    /**
     * Check a page of each host for someone who's waiting, perhaps just after changing the rules: those take a moment
     * to reach all of Cloudflare, so it tries for a quarter of a minute.
     *
     * @param array<string, string> $hosts Host => the address to check (EdgeSetup::hosts())
     * @return array<string, bool> Host => whether it passed
     */
    public function runAll(array $hosts): array
    {
        $passed = array_fill_keys(array_keys($hosts), false);
        foreach ($hosts as $address) {
            if (($this->last($address)['reason'] ?? null) !== self::PASSED) {
                // It can have been wrong for other pages too
                $this->forget();
                break;
            }
        }
        for ($try = 0; $try < 5 && $hosts !== []; $try++) {
            sleep($try === 0 ? 0 : $this->wait);
            foreach ($hosts as $host => $address) {
                $reason = $this->run($address);
                $passed[$host] = $reason === self::PASSED;
                if (!in_array($reason, self::FROM_RULES, true)) {
                    unset($hosts[$host]);
                }
            }
        }

        return $passed;
    }

    /** Check the page now: PASSED, or why not (see explain()) */
    public function run(string $address): string
    {
        $detail = '';
        try {
            $reason = $this->findProblem($address, $detail) ?? self::PASSED;
        } catch (GuzzleException $e) {
            $reason = 'unreachable';
            // Without cURL's link to its error codes
            $detail = mb_strimwidth((string) preg_replace('/ \(see .*$/s', '', $e->getMessage()), 0, 200, '…');
        }
        $doubts = (int) Craft::$app->getCache()->get(self::key('doubts', $address));
        if ($reason === self::PASSED && $doubts >= self::DOUBTS) {
            $reason = 'doubts';
        }
        $this->save($address, $reason, $detail);

        return $reason;
    }

    private function findProblem(string $address, string &$detail): ?string
    {
        [$one, $other, $private] = [self::newName('e'), self::newName('e'), self::newName('f')];

        // Does the first rule put the copy's name in the address?
        $answer = $this->ask($address, $one);
        [$asked, $number] = self::read($answer);
        if (!$answer->hasHeader('cf-ray')) {
            return 'not-cloudflare';
        }
        if ($asked === null) {
            $status = $answer->getStatusCode();
            $detail = trim("HTTP $status " . $answer->getHeaderLine('Location'));
            $isStopped = $answer->hasHeader('cf-mitigated') || in_array($status, [403, 429, 503], true);

            return $isStopped ? 'challenged' : 'no-answer';
        }
        if ($asked !== $one) {
            return 'not-rewritten';
        }

        // Is it kept, and apart from another? It can take a moment to be there, and it can be a later answer that is.
        $this->ask($address, $other);
        $numbers = [$number];
        for ($try = 0, $isKept = false; $try < 4 && !$isKept && $asked === $one; $try++) {
            usleep($try * 400_000);
            $answer = $this->ask($address, $one);
            [$asked, $number] = self::read($answer);
            $isKept = in_array($number, $numbers, true);
            $numbers[] = $number;
        }
        if ($asked !== $one || self::read($this->ask($address, $other))[0] !== $other) {
            return 'mixed';
        }
        if (!$isKept) {
            return 'not-kept';
        }

        // What the server says about browsers, and about pages that are only for one visitor
        $once = $this->ask($address, $private);
        foreach ([$answer, $once] as $sent) {
            if (!str_contains(strtolower($sent->getHeaderLine('Cache-Control')), 'no-cache')) {
                $detail = $sent->getHeaderLine('Cache-Control');

                return 'browser-ttl';
            }
        }
        if (self::read($once)[1] === self::read($this->ask($address, $private))[1]) {
            return 'private-kept';
        }

        // Someone with a session gets their own page
        $session = EdgeRules::personalCookies()[0];

        return self::read($this->ask($address, $one, "; $session=1"))[0] === '' ? null : 'session';
    }

    /** Answer one of the check's own requests, if this is one, before the site does */
    public function answer(Request $request): bool
    {
        $seal = $request->getHeaders()->get(self::HEADER);
        if (!is_string($seal)) {
            return false;
        }
        $page = EdgeCopies::hostOf((string) $request->getHostInfo()) . EdgeCopies::pathOf($request->getUrl());
        if (EdgeCopies::signed($seal) !== $page) {
            return false;
        }
        $asked = $_GET[EdgeRules::PARAM] ?? '';
        $asked = is_string($asked) && preg_match('/^[ef][a-f0-9]{19}$/D', $asked) === 1 ? $asked : '';
        // As the app starts, before Blitz or a page answers
        Craft::$app->on(Application::EVENT_INIT, static function () use ($asked) {
            $response = new Response(['format' => Response::FORMAT_RAW, 'content' => 'ABTestCraft check']);
            $response->getHeaders()->set('Content-Type', 'text/html; charset=UTF-8')->set('X-Robots-Tag', 'noindex')
                ->set(self::HEADER, "$asked." . bin2hex(random_bytes(8)));
            if (str_starts_with($asked, 'e')) {
                EdgeCopies::letCloudflareKeep($response);
            } else {
                $response->getHeaders()->set('Cache-Control', 'private, no-cache')->set(EdgeCopies::HEADER, 'no-store');
            }
            Craft::$app->end(0, $response);
        }, null, false);

        return true;
    }

    /** @return array{reason: string, time: int, address: string, detail: string}|null The site's last check */
    public function last(string $address): ?array
    {
        $last = Craft::$app->getCache()->get(self::key('last', $address, true));

        return is_array($last) ? $last : null;
    }

    /** @return array<string, array{isPassed: bool, text: string, time: int, address: string}|null> Last checks */
    public function hosts(): array
    {
        return array_map(function (string $address) {
            $last = $this->last($address);

            return $last === null ? null : [
                'isPassed' => $last['reason'] === self::PASSED,
                'text' => self::explain($last['reason'], $last['detail']),
                'time' => $last['time'],
                'address' => $last['address'],
            ];
        }, EdgeSetup::hosts());
    }

    /** What a result means, and what to do about it */
    public static function explain(string $reason, string $detail = ''): string
    {
        $answer = $detail === '' ? '' : " ($detail)";
        $again = 'Add the rules again';

        return match ($reason) {
            self::PASSED => 'It works: Cloudflare keeps a copy of each version, and keeps them apart.',
            'not-cloudflare' => 'The check didn’t go through Cloudflare. In Cloudflare’s DNS settings, this host has '
                . 'to be proxied (the orange cloud). If it is, this server finds the host by itself, for example with '
                . 'its hosts file.',
            'challenged' => "Cloudflare or a firewall stopped the check$answer, most likely as a bot. In Cloudflare, "
                . 'add an IP Access Rule that allows this server’s IP address.',
            'no-answer' => "Something else answered$answer. The site’s base URL has to be the address visitors end up "
                . 'at, with no redirect or login in front of it.',
            'not-rewritten' => "Cloudflare doesn’t use the first rule. $again. If it’s there, another URL Rewrite Rule "
                . 'after it changes the query string too: the last one wins.',
            'not-kept' => "The first rule works, but Cloudflare doesn’t keep the copies. $again, and make sure the "
                . 'second is the last one under Cache Rules and Development Mode is off.',
            'mixed' => 'Cloudflare gives visitors of one version the copy of another. Something in Cloudflare ignores '
                . 'the query string: a cache rule or page rule after ABTestCraft’s, or the zone’s Caching Level.',
            'browser-ttl' => "Cloudflare tells browsers to keep tested pages$answer. In the second rule, Browser TTL "
                . 'has to be “Respect origin”, and the rule has to be the last one under Cache Rules.',
            'private-kept' => 'Cloudflare also keeps pages that are only for one visitor. The second rule has to be '
                . 'the last one under Cache Rules, and to use the site’s own cache-control header.',
            'session' => "Visitors with a session, such as a login or a cart, would get a shared copy. $again: "
                . 'the first one doesn’t know the site’s session cookie.',
            'doubts' => 'Visitors were shown another version than theirs, so this page’s copies are off for a day.',
            default => "This server couldn’t reach the page$answer.",
        };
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

    private function save(string $address, string $reason, string $detail): void
    {
        $cache = Craft::$app->getCache();
        $cache->delete(self::key('queued', $address));
        $cache->set(self::key('result', $address), [$reason, time()], self::DAY + 7200);
        $cache->set(self::key('last', $address, true), [
            'reason' => $reason, 'time' => time(), 'address' => $address, 'detail' => $detail,
        ], self::DAY * 30);
        if ($reason === self::PASSED) {
            $cache->delete(self::key('pause', $address, true));
        } else {
            $cache->set(self::key('pause', $address, true), 1, self::PAUSE);
        }
    }

    private static function key(string $what, string $address, bool $forSite = false): string
    {
        $since = Craft::$app->getCache()->get(self::CACHE . 'since');
        $of = $forSite ? EdgeCopies::hostOf($address) : $address;

        return self::CACHE . "$what." . sha1("$since $of");
    }

    /** A name no version has: those start with "c". An answer to "e" says it can be kept, to "f" that it can't. */
    private static function newName(string $kind): string
    {
        return $kind . substr(bin2hex(random_bytes(10)), 1);
    }

    private function ask(string $address, string $name, string $cookies = ''): ResponseInterface
    {
        $path = EdgeCopies::pathOf($address);

        return $this->client()->request('GET', $address, [
            'headers' => [
                self::HEADER => EdgeCopies::sign(EdgeCopies::hostOf($address) . $path),
                'User-Agent' => 'ABTestCraft check (bot)',
                'Accept' => 'text/html',
                'Sec-Fetch-Dest' => 'document',
                'Cookie' => EdgeRules::COOKIE . '=' . EdgeRules::shape($path) . "~$name~; _abtestcraft_on=1$cookies",
            ],
        ]);
    }

    /** @return array{0: string|null, 1: string} The copy that was asked for ('' for none), and the answer's number */
    private static function read(ResponseInterface $response): array
    {
        $header = $response->getHeaderLine(self::HEADER);

        return str_contains($header, '.') ? explode('.', $header, 2) : [null, ''];
    }

    private ?Client $client = null;

    public function setClient(Client $client): void
    {
        $this->client = $client;
    }

    private function client(): Client
    {
        return $this->client ??= Craft::createGuzzleClient([
            'timeout' => 10,
            'allow_redirects' => false,
            'http_errors' => false,
        ]);
    }
}
