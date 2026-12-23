<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use livehand\abtestcraft\edge\CloudflareApi;
use livehand\abtestcraft\edge\CloudflareException;
use livehand\abtestcraft\edge\EdgeRules;
use livehand\abtestcraft\edge\EdgeSetup;
use livehand\abtestcraft\tests\Support\FakeCloudflare;
use Psr\Http\Message\RequestInterface;

/**
 * Adding the two rules to a zone in Cloudflare, among its owner's own
 */
class EdgeSetupIntegrationTest extends Unit
{
    private const OWN_REWRITE = [
        'expression' => 'http.request.uri.path eq "/old"', 'action' => 'rewrite', 'enabled' => true,
        'action_parameters' => ['uri' => ['path' => ['value' => '/new']]],
    ];
    /** What README has recommended for a CDN that caches pages, and what mustn't be taken for one of ours */
    private const OWN_CACHE = [
        'expression' => 'http.cookie contains "_abtestcraft_on=1"', 'action' => 'set_cache_settings', 'enabled' => true,
        'action_parameters' => ['cache' => false],
    ];

    private FakeCloudflare $cloudflare;

    protected function _before(): void
    {
        $this->cloudflare = new FakeCloudflare();
    }

    public function testBothRulesGoAfterTheOwnersOwn(): void
    {
        $rewrite = $this->cloudflare->add(EdgeSetup::REWRITE, self::OWN_REWRITE);
        $cache = $this->cloudflare->add(EdgeSetup::CACHE, self::OWN_CACHE);
        $before = $this->cloudflare->rules;

        self::assertSame('example.com', $this->edge()->connect('www.example.com'));

        self::assertSame([$rewrite, 'rule3'], $this->cloudflare->ids(EdgeSetup::REWRITE));
        self::assertSame([$cache, 'rule4'], $this->cloudflare->ids(EdgeSetup::CACHE));
        self::assertSame($before[EdgeSetup::REWRITE][0], $this->cloudflare->rules[EdgeSetup::REWRITE][0]);
        self::assertSame($before[EdgeSetup::CACHE][0], $this->cloudflare->rules[EdgeSetup::CACHE][0]);
        $this->assertHasBothRules();
    }

    public function testAZoneWithoutAnyRulesYet(): void
    {
        $this->edge()->connect('example.com');

        $this->assertHasBothRules();
        self::assertSame(
            ['POST /zones/zone-example.com/rulesets', 'POST /zones/zone-example.com/rulesets'],
            $this->cloudflare->changes,
        );
    }

    public function testAZoneWhoseRulesWereAllRemoved(): void
    {
        $this->cloudflare->rules = [EdgeSetup::REWRITE => [], EdgeSetup::CACHE => []];

        $this->edge()->connect('example.com');

        $this->assertHasBothRules();
    }

    public function testASecondTimeChangesNothing(): void
    {
        $this->edge()->connect('example.com');
        $this->cloudflare->changes = [];

        $this->edge()->connect('www.example.com');

        self::assertSame([], $this->cloudflare->changes);
    }

    public function testARuleThatIsOffChangedOrNotTheLastIsPutRight(): void
    {
        $changes = [
            static fn(array $rule) => ['enabled' => false] + $rule,
            static fn(array $rule) => ['expression' => $rule['expression'] . ' and http.host eq "x"'] + $rule,
            static fn(array $rule) => ['action_parameters' => $rule['action_parameters'] + ['extra' => 1]] + $rule,
        ];
        foreach ([EdgeSetup::REWRITE => self::OWN_REWRITE, EdgeSetup::CACHE => self::OWN_CACHE] as $phase => $own) {
            foreach ($changes as $change) {
                $this->cloudflare = new FakeCloudflare();
                $this->edge()->connect('example.com');
                $id = $this->cloudflare->rules[$phase][0]['id'];
                $this->cloudflare->rules[$phase][0] = $change($this->cloudflare->rules[$phase][0]);
                $this->edge()->connect('example.com');
                self::assertSame([$id], $this->cloudflare->ids($phase));
                $this->assertHasBothRules();
            }
            $later = $this->cloudflare->add($phase, $own);
            $this->edge()->connect('example.com');
            self::assertSame([$later, $id], $this->cloudflare->ids($phase), 'Moved after the later rule');
            $this->assertHasBothRules();
        }
    }

    public function testOneOfTwoCopiesOfARuleGoes(): void
    {
        $this->edge()->connect('example.com');
        $own = $this->cloudflare->add(EdgeSetup::REWRITE, self::OWN_REWRITE);
        $again = $this->cloudflare->add(EdgeSetup::REWRITE, EdgeRules::rewrite());

        $this->edge()->connect('example.com');

        self::assertSame([$own, $again], $this->cloudflare->ids(EdgeSetup::REWRITE));
    }

    public function testASiteInTheSameZoneWithAnotherSessionCookie(): void
    {
        $general = Craft::$app->getConfig()->getGeneral();
        $original = $general->phpSessionName;
        try {
            $this->edge()->connect('example.com');
            $general->phpSessionName = 'ShopSession';
            $this->edge()->connect('shop.example.com');
            $rule = $this->cloudflare->rules[EdgeSetup::REWRITE][0]['expression'];
            self::assertStringContainsString("not http.cookie contains \"$original=\"", $rule);
            self::assertStringContainsString('not http.cookie contains "ShopSession="', $rule);
            self::assertCount(1, $this->cloudflare->ids(EdgeSetup::REWRITE));

            // Neither takes the other's away again
            $this->cloudflare->changes = [];
            $this->edge()->connect('shop.example.com');
            $general->phpSessionName = $original;
            $this->edge()->connect('example.com');
            self::assertSame([], $this->cloudflare->changes);
        } finally {
            $general->phpSessionName = $original;
        }
    }

    public function testRemovingLeavesTheOwnersOwn(): void
    {
        $rewrite = $this->cloudflare->add(EdgeSetup::REWRITE, self::OWN_REWRITE);
        $cache = $this->cloudflare->add(EdgeSetup::CACHE, self::OWN_CACHE);
        $this->edge()->connect('example.com');

        self::assertSame('example.com', $this->edge()->disconnect('www.example.com'));

        self::assertSame([$rewrite], $this->cloudflare->ids(EdgeSetup::REWRITE));
        self::assertSame([$cache], $this->cloudflare->ids(EdgeSetup::CACHE));
        $this->cloudflare->changes = [];
        $this->edge()->disconnect('example.com');
        self::assertSame([], $this->cloudflare->changes);
    }

    /** An owner whose rule would mix up our copies can leave them out of it, by the same names our rules use */
    public function testARuleThatLeavesOurCopiesAloneIsTheOwners(): void
    {
        $not = 'not starts_with(http.request.uri.query, "__abtc=") and not http.cookie contains "_abtestcraft_copy="';
        $own = [
            EdgeSetup::REWRITE => ['expression' => $not] + self::OWN_REWRITE,
            EdgeSetup::CACHE => ['expression' => "http.host eq \"example.com\" and $not"] + self::OWN_CACHE,
        ];
        foreach ($own as $phase => $rule) {
            $first = $this->cloudflare->add($phase, $rule);
            $this->edge()->connect('example.com');
            $last = $this->cloudflare->add($phase, $rule);
            $before = $this->cloudflare->rules[$phase];

            $this->edge()->connect('example.com');
            self::assertCount(3, $this->cloudflare->rules[$phase]);
            $this->assertHasBothRules();
            $this->edge()->disconnect('example.com');

            self::assertSame([$first, $last], $this->cloudflare->ids($phase));
            self::assertSame([$before[0], $before[2]], $this->cloudflare->rules[$phase]);
        }
    }

    /** Pasted into Cloudflare's own form, which has its own ideas about spaces and brackets, and no description */
    public function testRulesAddedByHandAreOurs(): void
    {
        $rewrite = ['description' => 'Rule 1', 'expression' => EdgeRules::rewriteWhen()] + EdgeRules::rewrite();
        $cache = ['description' => 'Rule 2', 'expression' => str_replace([' and ', '('], ["\n  and ", '(('], EdgeRules::cacheWhen())];
        $ids = [
            $this->cloudflare->add(EdgeSetup::REWRITE, $rewrite),
            $this->cloudflare->add(EdgeSetup::CACHE, $cache + EdgeRules::cache()),
        ];

        $this->edge()->connect('example.com');
        self::assertSame($ids, [...$this->cloudflare->ids(EdgeSetup::REWRITE), ...$this->cloudflare->ids(EdgeSetup::CACHE)]);
        $this->edge()->disconnect('example.com');

        self::assertSame([], [...$this->cloudflare->ids(EdgeSetup::REWRITE), ...$this->cloudflare->ids(EdgeSetup::CACHE)]);
    }

    public function testATokenThatCanOnlySeeOnePhaseChangesNothing(): void
    {
        $this->cloudflare->hidden = [EdgeSetup::CACHE];

        $message = $this->problem(fn() => $this->edge()->connect('example.com'));

        self::assertStringContainsString('three permissions', $message);
        self::assertSame([], $this->cloudflare->changes);
        self::assertSame([], $this->cloudflare->rules);
    }

    /** @dataProvider refusals */
    public function testBothRulesAreAddedOrNeither(\Closure $prepare, string $expected): void
    {
        $prepare($this->cloudflare);
        $before = $this->cloudflare->rules;

        $message = $this->problem(fn() => $this->edge()->connect('example.com'));

        self::assertStringContainsString($expected, $message);
        self::assertSame([], $this->cloudflare->changes);
        self::assertSame($before, $this->cloudflare->rules);
    }

    public static function refusals(): array
    {
        return [
            'no room for the second' => [
                static function (FakeCloudflare $cloudflare) {
                    $cloudflare->most = 2;
                    $cloudflare->add(EdgeSetup::CACHE, self::OWN_CACHE);
                    $cloudflare->add(EdgeSetup::CACHE, self::OWN_CACHE);
                },
                'exceeded maximum number of rules in the phase http_request_cache_settings: 3 out of 2',
            ],
            'the second can only be read' => [
                static fn(FakeCloudflare $cloudflare) => $cloudflare->readOnly = [EdgeSetup::CACHE],
                'three permissions',
            ],
        ];
    }

    public function testEachChangeIsTriedFirst(): void
    {
        $expected = [];
        foreach (['connect', 'disconnect'] as $action) {
            $this->edge()->$action('example.com');
            self::assertCount(2, $this->cloudflare->changes);
            self::assertSame($this->cloudflare->changes, $this->cloudflare->trials);
            $expected[] = $this->cloudflare->changes;
            [$this->cloudflare->changes, $this->cloudflare->trials] = [[], []];
        }
        self::assertStringStartsWith('POST ', $expected[0][0]);
        self::assertStringStartsWith('DELETE ', $expected[1][0]);
    }

    public function testBothRulesAreRemovedOrNeither(): void
    {
        $this->edge()->connect('example.com');
        $this->cloudflare->changes = [];
        $this->cloudflare->readOnly = [EdgeSetup::CACHE];

        $this->problem(fn() => $this->edge()->disconnect('example.com'));

        self::assertSame([], $this->cloudflare->changes);
        $this->assertHasBothRules();
    }

    public function testTheNearestDomainThatIsAZone(): void
    {
        $this->cloudflare = new FakeCloudflare(['example.co.uk' => 'active', 'shop.example.co.uk' => 'pending']);
        self::assertSame('example.co.uk', $this->edge()->connect('eu.shop.example.co.uk:8443'));

        $message = $this->problem(fn() => $this->edge()->connect('www.example.org'));
        self::assertStringContainsString('can’t see a Cloudflare zone for www.example.org', $message);
    }

    public function testProblemsAreExplainedWithoutTheToken(): void
    {
        $answers = [
            'refused the token' => FakeCloudflare::error(403, 10000, 'Authentication error'),
            'has expired' => FakeCloudflare::error(401, 1000, 'The token has expired'),
            'Invalid request headers' => FakeCloudflare::error(400, 6003, 'Invalid request headers'),
            'too many requests' => FakeCloudflare::error(429, 971, 'Please wait'),
            'answered 502' => new Response(502, [], '<html>Bad gateway</html>'),
            'maximum number of rules' => FakeCloudflare::error(400, 20217, 'exceeded maximum number of rules'),
        ];
        foreach ($answers as $expected => $answer) {
            $this->cloudflare->before = static fn() => $answer;
            self::assertStringContainsString($expected, $this->problem(fn() => $this->edge()->connect('example.com')));
        }
        $this->cloudflare->before = static function (RequestInterface $request) {
            throw new ConnectException('Failed with ' . $request->getHeaderLine('Authorization'), $request);
        };
        self::assertStringContainsString(
            'Couldn’t reach Cloudflare',
            $this->problem(fn() => $this->edge()->connect('example.com')),
        );
        self::assertSame([], $this->cloudflare->changes);
    }

    private function edge(): EdgeSetup
    {
        return new EdgeSetup(new CloudflareApi(FakeCloudflare::TOKEN, $this->cloudflare->client()));
    }

    private function problem(\Closure $work): string
    {
        try {
            $work();
        } catch (CloudflareException $e) {
            self::assertStringNotContainsString(FakeCloudflare::TOKEN, (string) $e);

            return $e->getMessage();
        }
        self::fail('Nothing went wrong');
    }

    private function assertHasBothRules(): void
    {
        foreach ([EdgeSetup::REWRITE => EdgeRules::rewrite(), EdgeSetup::CACHE => EdgeRules::cache()] as $phase => $rule) {
            $last = $this->cloudflare->rules[$phase][array_key_last($this->cloudflare->rules[$phase])];
            self::assertEquals($rule, array_intersect_key($last, $rule));
        }
        self::assertSame([], preg_grep('/^PUT/', $this->cloudflare->changes), 'That replaces the owner’s rules');
    }
}
