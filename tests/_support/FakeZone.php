<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use livehand\abtestcraft\cloudflare\NewVisitorRules;
use livehand\abtestcraft\cloudflare\Rules;
use livehand\abtestcraft\cloudflare\Seal;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\RequestInterface;

/** A site behind Cloudflare with all of the rules, or with something wrong there, as the plugin's check finds it */
final class FakeZone
{
    /** How many requests came: all of them, and those as someone new to the site */
    public int $asked = 0;
    public int $askedAsNew = 0;

    /** @var int[] Versions of the page that were opened with all that ads can add to its address, counted from 0 */
    public array $versionsOpened = [];

    /** What happens when the first request comes */
    public ?\Closure $meanwhile = null;

    /** @var array<string, array<string, string>> By the copy's name: the headers of the answer that's kept */
    private array $kept = [];

    /** @param array<string, mixed> $faults What's wrong (CloudflareCheckIntegrationTest::zones() and zonesForNew()) */
    public function __construct(private readonly array $faults = [])
    {
    }

    public function client(): Client
    {
        return new Client(['handler' => fn(RequestInterface $request) => Create::promiseFor($this->answer($request))]);
    }

    private function has(string $fault): bool
    {
        return (bool) ($this->faults[$fault] ?? false);
    }

    private function answer(RequestInterface $request): Response
    {
        if ($this->asked++ === 0 && $this->meanwhile !== null) {
            ($this->meanwhile)();
        }
        if ($this->has('down')) {
            throw new ConnectException('Connection timed out after 10001 milliseconds', $request);
        }
        Assert::assertSame('document', $request->getHeaderLine('Sec-Fetch-Dest'));
        $sent = $this->has('direct') ? [] : ['CF-Ray' => '1-SEA'];
        $isAsBot = str_contains($request->getHeaderLine('User-Agent'), 'bot');
        if ($request->getUri()->getQuery() !== '') {
            return $isAsBot ? $this->answerWithVersion($request, $sent) : $this->answerAsNew($request, $sent);
        }
        Assert::assertTrue($isAsBot, 'Nobody’s visit');
        if (!$request->hasHeader('X-ABTestCraft-Check')) {
            Assert::assertSame('', $request->getHeaderLine('Cookie'), 'Someone new');
            $isKept = $this->has('keepsPage') && isset($this->kept['']);
            $this->kept[''] = [];

            return new Response(200, $sent + ['CF-Cache-Status' => $isKept ? 'HIT' : 'DYNAMIC']);
        }
        $page = $request->getUri()->getHost() . $request->getUri()->getPath();
        Assert::assertSame($page, Seal::open($request->getHeaderLine('X-ABTestCraft-Check')));
        if ($this->has('has')) {
            return new Response(200, $sent + ['CF-Cache-Status' => 'HIT', 'Cache-Control' => $this->faults['has']]);
        }
        if ($this->has('status')) {
            $sent += $this->has('mitigated') ? ['cf-mitigated' => 'challenge'] : [];

            return new Response($this->faults['status'], $sent + ['Location' => 'https://example.com/pricing']);
        }

        return $this->page($request->getHeaderLine('Cookie'), $sent);
    }

    /**
     * What the site answers through both rules
     *
     * @param array<string, string> $sent Cloudflare's own headers
     */
    private function page(string $cookies, array $sent): Response
    {
        Assert::assertSame(1, preg_match('/' . Rules::COOKIE . '=\d-?~([^~]+)~/', $cookies, $match), $cookies);
        $hasRule = ($this->faults['rewrite'] ?? true) || $this->asked > ($this->faults['fixedAfter'] ?? PHP_INT_MAX);
        $isLeftAlone = ($this->faults['sessions'] ?? true) && str_contains($cookies, Rules::personalCookies()[0] . '=');
        $name = $hasRule && !$isLeftAlone ? $match[1] : '';
        if ($name === '' && $this->has('file')) {
            return new Response(200, $sent, '<script>var A=window.ABTestCraft=window.ABTestCraft||{}</script>');
        }
        $said = "$name." . bin2hex(random_bytes(8)) . ($this->has('isPublic') ? '' : '.private');
        $new = [
            'X-ABTestCraft-Check' => $said,
            'Cache-Control' => $this->faults['browser'] ?? 'private, no-cache',
        ] + $sent;
        $mayBeKept = $this->has('keepsAll') || (str_starts_with($name, 'e') && ($this->faults['keep'] ?? true));
        $isKept = $mayBeKept && $name !== '' && $this->asked > ($this->faults['slow'] ?? 0) + 1;
        $of = $this->has('mixes') ? 'one for all' : $name;

        return new Response($this->faults['site'] ?? 200, $isKept ? $this->kept[$of] ??= $new : $new);
    }

    /**
     * What someone gets who has no cookies and followed an ad: Cloudflare draws a number for them, if the page is on its
     * list, and the site answers
     *
     * @param array<string, string> $sent Cloudflare's own headers
     */
    private function answerAsNew(RequestInterface $request, array $sent): Response
    {
        $this->askedAsNew++;
        $uri = $request->getUri();
        $page = "{$uri->getHost()}{$uri->getPath()}?{$uri->getQuery()}";
        Assert::assertSame($page, Seal::open($request->getHeaderLine('X-ABTestCraft-Check')));
        Assert::assertSame('', $request->getHeaderLine('Cookie'));
        // The third rule leaves whoever has another parameter than an ad's to the site, and crawlers
        Assert::assertContains(strstr($uri->getQuery(), '=', true), NewVisitorRules::AD_PARAMS);
        if ($this->has('new')) {
            return new Response($this->faults['new'], $sent);
        }
        $sent += $this->has('policy') ? ['Content-Security-Policy' => $this->faults['policy']] : [];
        $isListed = $this->askedAsNew > ($this->faults['listedAfter'] ?? 0);
        $name = $isListed ? 'ra' . ($this->askedAsNew - 1) % 4 : '';
        $has = $name === '' ? null : ($this->faults['hasForNew'] ?? null);
        if ($has !== null) {
            return new Response(200, $sent + ['CF-Cache-Status' => 'HIT'], $has);
        }
        $said = [$name, bin2hex(random_bytes(8)), ...($isListed && !$this->has('losesQuery') ? ['query'] : [])];
        $new = ['X-ABTestCraft-Check' => implode('.', $said)] + $sent;

        return new Response(200, $this->has('keepsForNew') ? $this->kept["new $name"] ??= $new : $new);
    }

    /**
     * One of the versions of the test's page (there are two), when the check asks for it. As a crawler, so that it's
     * always the site that answers.
     *
     * @param array<string, string> $sent Cloudflare's own headers
     */
    private function answerWithVersion(RequestInterface $request, array $sent): Response
    {
        $uri = $request->getUri();
        $sealed = (string) Seal::open($request->getHeaderLine('X-ABTestCraft-Check'));
        $page = preg_quote("{$uri->getHost()}{$uri->getPath()}?{$uri->getQuery()}", '/');
        Assert::assertSame(1, preg_match("/^$page#(\d)\$/D", $sealed, $match), $sealed);
        parse_str($uri->getQuery(), $added);
        Assert::assertSame(NewVisitorRules::AD_PARAMS, array_keys($added));
        Assert::assertNotContains('', $added);
        $this->versionsOpened[] = (int) $match[1];
        if ($this->has('timesOut')) {
            throw new ConnectException('Connection timed out after 10001 milliseconds', $request);
        }
        // (It's nobody's page any more once the test has ended)
        $says = $this->has('isOver') ? [] : [$match[1] + 1 . '/2'];

        return new Response(200, ['X-ABTestCraft-Check' => implode('.', ['', bin2hex(random_bytes(8)), ...$says])] + $sent);
    }
}
