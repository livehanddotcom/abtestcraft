<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use craft\web\Request;
use craft\web\Response;
use GuzzleHttp\ClientInterface;
use livehand\abtestcraft\helpers\LastHandler;
use livehand\abtestcraft\services\VisitorFilterService;
use Psr\Http\Message\ResponseInterface;
use yii\base\Event;

/**
 * Proves, at a page's own address, that Cloudflare keeps the copies of its versions and keeps them apart: the zone has
 * the owner's other rules too.
 *
 * It asks for the page as a browser would, through Cloudflare, and the site answers with the page, as to any bot. The
 * plugin adds a header: which copy the request asked for, and a number that's new in each answer. So an answer that
 * comes twice was kept. Never anything but the page itself: an owner's rule can have Cloudflare keep any of these
 * answers at the page's own address, for everyone.
 */
final class Probe
{
    public const PASSED = 'passed';

    /**
     * On its requests, signed for the page they're for. On the answers: the copy that was asked for, the number, and
     * whether the site says the page is only for one visitor
     */
    private const HEADER = 'X-ABTestCraft-Check';

    /** How long Cloudflare may keep an answer: for the check, and then it's gone from wherever a zone has put it */
    private const KEPT = 'public, max-age=30, stale-if-error=0';

    /** More about the problem that was found, if there's more to say: what Cloudflare answered */
    public string $detail = '';

    public function __construct(private readonly string $address, private readonly ClientInterface $client)
    {
    }

    /** What's wrong (Status::explain()), or PASSED */
    public function result(): string
    {
        [$one, $other, $private] = [self::newName('e'), self::newName('e'), self::newName('f')];

        // Does the first rule put the copy's name in the address?
        $answer = $this->ask($one);
        [$asked, $number] = self::read($answer);
        if (!$answer->hasHeader('cf-ray')) {
            return 'not-cloudflare';
        }
        if ($answer->getStatusCode() !== 200 || $asked === null) {
            return $this->withoutAnswer($answer, $asked);
        }
        if ($asked !== $one) {
            // Another copy: one that's still there from the last check
            return $asked === '' ? 'not-rewritten' : 'mixed';
        }

        // Is it kept, and apart from another? It can take a moment to be there, and it can be a later answer that is.
        $this->ask($other);
        $numbers = [$number];
        for ($try = 0, $isKept = false; $try < 4 && !$isKept && $asked === $one; $try++) {
            usleep($try * 400_000);
            $answer = $this->ask($one);
            [$asked, $number] = self::read($answer);
            $isKept = in_array($number, $numbers, true);
            $numbers[] = $number;
        }
        if ($asked !== $one || self::read($this->ask($other))[0] !== $other) {
            return 'mixed';
        }
        if (!$isKept) {
            return 'not-kept';
        }

        // What the server says about browsers, and about pages that are only for one visitor
        $once = $this->ask($private);
        foreach ([$answer, $once] as $sent) {
            if (!str_contains(strtolower($sent->getHeaderLine('Cache-Control')), 'no-cache')) {
                $this->detail = $sent->getHeaderLine('Cache-Control');

                return 'browser-ttl';
            }
        }
        [, $number, $isPrivate] = self::read($once);
        if (self::read($this->ask($private))[1] === $number) {
            return 'private-kept';
        }

        // Someone with a session gets their own page (the cookie is empty, as there's no such session)
        $session = Rules::personalCookies()[0];
        if (self::read($this->ask($one, "; $session="))[0] === $one) {
            return 'session';
        }

        // Someone new: does Cloudflare have the page for them, when the site says it's only for one visitor?
        if ($isPrivate) {
            $this->ask();
            if (self::isFromCache($this->ask())) {
                return 'kept-for-all';
            }
        }

        return self::PASSED;
    }

    /** The first answer isn't the page as the plugin gives it to a check: why not? */
    private function withoutAnswer(ResponseInterface $answer, ?string $asked): string
    {
        $status = $answer->getStatusCode();
        $this->detail = trim("HTTP $status " . $answer->getHeaderLine('Location'));
        if ($asked !== null) {
            return 'no-answer';
        }
        if ($answer->hasHeader('cf-mitigated') || in_array($status, [403, 429, 503], true)) {
            return 'challenged';
        }
        if ($status === 200 && self::isFromCache($answer)) {
            // No copy: the page itself, as Cloudflare has it for everyone
            return self::isPrivate($answer->getHeaderLine('Cache-Control')) ? 'kept-for-all' : 'not-rewritten';
        }

        // Where the web server hands out a page cache's files by itself, it only does for the page's own address
        return $status === 200 && str_contains((string) $answer->getBody(), 'window.ABTestCraft')
            ? 'not-rewritten' : 'no-answer';
    }

    /**
     * Whether this is one of the check's own requests. The site answers with the page, and answer() adds to it. Asked
     * before anything reads the request, so that nothing on the page can depend on it.
     */
    public static function isAsking(Request $request): bool
    {
        $seal = $request->getHeaders()->get(self::HEADER);
        $page = is_string($seal) ? Seal::open($seal) : null;
        if ($page === null || $page !== self::pageOf($request->getHostInfo() . $request->getUrl())) {
            return false;
        }
        $request->getHeaders()->remove(self::HEADER);
        unset($_SERVER['HTTP_' . strtoupper(strtr(self::HEADER, '-', '_'))]);
        $asked = $_GET[Rules::PARAM] ?? '';
        $asked = is_string($asked) && preg_match('/^[ef][a-f0-9]{19}$/D', $asked) === 1 ? $asked : '';
        Event::on(Response::class, Response::EVENT_AFTER_PREPARE, static function (Event $event) use ($asked): void {
            $response = $event->sender;
            if ($response instanceof Response) {
                LastHandler::add(
                    $response,
                    'Answering the Cloudflare check',
                    static fn() => self::answer($response, $asked),
                );
            }
        });

        return true;
    }

    /** The page, for the check. What it says about caching is only changed at the address of a copy. */
    private static function answer(Response $response, string $asked): void
    {
        $headers = $response->getHeaders();
        $isPrivate = self::isPrivate(implode(',', (array) $headers->get('Cache-Control', [], false)));
        if (str_starts_with($asked, 'e') && $response->getStatusCode() === 200) {
            Caching::allow($response, self::KEPT);
        } elseif ($asked !== '') {
            $headers->set('Cache-Control', 'private, no-cache')->set(Caching::HEADER, 'no-store');
        }
        $headers->set(self::HEADER, "$asked." . bin2hex(random_bytes(8)) . ($isPrivate ? '.private' : ''));
    }

    /** A name no version has: those start with "c". An answer to "e" says it can be kept, to "f" that it can't. */
    private static function newName(string $kind): string
    {
        return $kind . substr(bin2hex(random_bytes(10)), 1);
    }

    /** Open the page with a copy's name, or as someone who's new */
    private function ask(?string $name = null, string $cookies = ''): ResponseInterface
    {
        $shape = Rules::shape(Address::path($this->address));

        return $this->client->request('GET', $this->address, ['headers' => [
            'User-Agent' => VisitorFilterService::OWN_AGENT,
            'Accept' => 'text/html',
            'Sec-Fetch-Dest' => 'document',
        ] + ($name === null ? [] : [
            self::HEADER => Seal::on(self::pageOf($this->address)),
            'Cookie' => Rules::COOKIE . "=$shape~$name~; _abtestcraft_on=1$cookies",
        ])]);
    }

    /** What the seal is on: it only holds for this page */
    private static function pageOf(string $url): string
    {
        return Address::host($url) . Address::path($url);
    }

    /** @return array{0: string|null, 1: string, 2: bool} What answer() said: null when it didn't get to */
    private static function read(ResponseInterface $response): array
    {
        $said = explode('.', $response->getHeaderLine(self::HEADER));

        return isset($said[1]) ? [$said[0], $said[1], ($said[2] ?? '') === 'private'] : [null, '', false];
    }

    /** Whether Cloudflare had the page already */
    private static function isFromCache(ResponseInterface $response): bool
    {
        $status = strtoupper($response->getHeaderLine('cf-cache-status'));

        return in_array($status, ['HIT', 'EXPIRED', 'REVALIDATED', 'STALE', 'UPDATING'], true);
    }

    /** Whether a page's Cache-Control says it's only for one visitor */
    private static function isPrivate(string $caching): bool
    {
        return preg_match('/\b(private|no-store)\b/i', $caching) === 1;
    }
}
