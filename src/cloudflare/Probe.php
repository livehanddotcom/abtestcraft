<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use GuzzleHttp\ClientInterface;
use livehand\abtestcraft\readypages\KnownNames;
use livehand\abtestcraft\services\VisitorFilterService;
use Psr\Http\Message\ResponseInterface;

/**
 * Proves, at a page's own address, that Cloudflare keeps the copies of its versions and keeps them apart: the zone has
 * the owner's other rules too.
 *
 * It asks for the page as a browser would, through Cloudflare, and the site answers with the page, as to any bot. The
 * plugin adds a header (ProbeVisit): which copy the request asked for, and a number that's new in each answer. So an
 * answer that comes twice was kept. Never anything but the page itself: an owner's rule can have Cloudflare keep any of
 * these answers at the page's own address, for everyone.
 */
final class Probe
{
    public const PASSED = 'passed';

    /** The page isn't on the list of those whose new visitors get copies (resultForNew()) */
    public const NOT_LISTED = 'not-listed';

    /** What was added to its address doesn't get to the site */
    public const QUERY_LOST = 'query-lost';

    /** Browsers don't run the script that a new visitor's copy needs, or don't let it report to the site */
    public const POLICY = 'policy';

    /** What it adds to the address as an ad would: one of NewVisitorRules::AD_PARAMS */
    private const QUERY = '?utm_content=abtestcraft-check';

    /** ... and as the name of a campaign or the ID of a click, when it adds all of them */
    private const WORD = 'addedbyabtestcraft';
    private const ID = 'Cj0KCQiA7t3rBhCJARIsAabtestcraft';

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
        [, $number, $says] = self::read($once);
        if (self::read($this->ask($private))[1] === $number) {
            return 'private-kept';
        }

        // Someone with a session gets their own page (the cookie is empty, as there's no such session)
        $session = Rules::personalCookies()[0];
        if (self::read($this->ask($one, "; $session="))[0] === $one) {
            return 'session';
        }

        // At its own address: does Cloudflare have the page for everyone, when the site says it's only for one visitor?
        if (in_array(ProbeVisit::IS_PRIVATE, $says, true)) {
            $this->open();
            if (self::isFromCache($this->open())) {
                return 'kept-for-all';
            }
        }

        return self::PASSED;
    }

    /**
     * The same for people who are new, once the page has passed: Cloudflare draws a number for them, if it has the page
     * on its list (NewVisitorRules). Visitors get what it keeps under a number, so it may keep none of these answers.
     */
    public function resultForNew(): string
    {
        $answers = [];
        // (One more than there are numbers: by then, one was drawn twice)
        for ($try = 0; $try <= FirstVisit::NUMBERS; $try++) {
            $answer = $this->open([
                ProbeVisit::HEADER => ProbeVisit::seal($this->address, self::QUERY),
                'User-Agent' => VisitorFilterService::OWN_AGENT_AS_VISITOR,
            ], self::QUERY);
            [$asked, $number, $says] = self::read($answer);
            if ($answer->getStatusCode() !== 200 || ($asked === null && !self::isFromCache($answer))) {
                return $this->withoutAnswer($answer, $asked);
            }
            $policies = $answer->getHeader('Content-Security-Policy');
            if (!PagePolicy::allowsReports((string) $answer->getBody(), $policies, $this->address)) {
                return self::POLICY;
            }
            if ($asked === null) {
                // Not from the site: a copy that a visitor's request made. Or somebody's page, which it may not have.
                if (JoinScript::isIn((string) $answer->getBody())) {
                    continue;
                }

                return 'kept-for-new';
            }
            if ($asked === '') {
                return self::NOT_LISTED;
            }
            if (!in_array(ProbeVisit::HAS_QUERY, $says, true)) {
                return self::QUERY_LOST;
            }
            if (isset($answers[$asked])) {
                return $answers[$asked] === $number ? 'kept-for-new' : self::PASSED;
            }
            $answers[$asked] = $number;
        }

        return self::PASSED;
    }

    /**
     * Open the page in each of its test's versions, with all that ads can add to its address. That tells the site
     * whether it's the same page then (SeenPages::isSameWith()): a form can have a part of its address in a field.
     * Past the rules, so that it's always the site that answers.
     */
    public function openWithParameters(): void
    {
        $values = array_map(
            static fn(string $name) => $name . '=' . (KnownNames::clickId($name) === null ? self::WORD : self::ID),
            NewVisitorRules::AD_PARAMS,
        );
        $query = '?' . implode('&', $values);
        for ($version = 0, $all = 1; $version < $all; $version++) {
            $says = self::read($this->open([
                ProbeVisit::HEADER => ProbeVisit::seal($this->address, $query, $version),
            ], $query))[2];
            preg_match('~/(\d+)~', implode(' ', $says), $match);
            $all = (int) ($match[1] ?? 0);
        }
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
            return ProbeVisit::isPrivate($answer->getHeaderLine('Cache-Control')) ? 'kept-for-all' : 'not-rewritten';
        }

        // Where the web server hands out a page cache's files by itself, it only does for the page's own address
        return $status === 200 && str_contains((string) $answer->getBody(), 'window.ABTestCraft')
            ? 'not-rewritten' : 'no-answer';
    }

    /** A name no version has: those start with "c". An answer to "e" says it can be kept, to "f" that it can't. */
    private static function newName(string $kind): string
    {
        return $kind . substr(bin2hex(random_bytes(10)), 1);
    }

    /** Open the page as someone in a test, whose cookie has a copy's name */
    private function ask(string $name, string $cookies = ''): ResponseInterface
    {
        $shape = Rules::shape(Address::path($this->address));

        return $this->open([
            ProbeVisit::HEADER => ProbeVisit::seal($this->address),
            'Cookie' => Rules::COOKIE . "=$shape~$name~; _abtestcraft_on=1$cookies",
        ]);
    }

    /** @param array<string, string> $headers */
    private function open(array $headers = [], string $query = ''): ResponseInterface
    {
        return $this->client->request('GET', $this->address . $query, ['headers' => $headers + [
            'User-Agent' => VisitorFilterService::OWN_AGENT,
            'Accept' => 'text/html',
            'Sec-Fetch-Dest' => 'document',
        ]]);
    }

    /**
     * @return array{0: string|null, 1: string, 2: string[]} What the site said: the copy, null when it didn't get to
     *         say anything; the number; and what it saw
     */
    private static function read(ResponseInterface $response): array
    {
        $said = explode('.', $response->getHeaderLine(ProbeVisit::HEADER));

        return isset($said[1]) ? [$said[0], $said[1], array_slice($said, 2)] : [null, '', []];
    }

    /** Whether Cloudflare had the page already */
    private static function isFromCache(ResponseInterface $response): bool
    {
        $status = strtoupper($response->getHeaderLine('cf-cache-status'));

        return in_array($status, ['HIT', 'EXPIRED', 'REVALIDATED', 'STALE', 'UPDATING'], true);
    }
}
