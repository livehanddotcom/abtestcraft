<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use livehand\abtestcraft\cloudflare\Rules;
use livehand\abtestcraft\cloudflare\Seal;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\RequestInterface;

/** A site behind Cloudflare with both rules, or with something wrong there, as the plugin's check finds it */
final class FakeZone
{
    /** How many requests came */
    public int $asked = 0;

    /** @var array<string, array<string, string>> By the copy's name: the headers of the answer that's kept */
    private array $kept = [];

    /** @param array<string, mixed> $faults What's wrong (CloudflareCheckIntegrationTest::zones()) */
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
        $this->asked++;
        if ($this->has('down')) {
            throw new ConnectException('Connection timed out after 10001 milliseconds', $request);
        }
        Assert::assertSame('document', $request->getHeaderLine('Sec-Fetch-Dest'));
        Assert::assertStringContainsString('bot', $request->getHeaderLine('User-Agent'), 'Nobody’s visit');
        $sent = $this->has('direct') ? [] : ['CF-Ray' => '1-SEA'];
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
}
