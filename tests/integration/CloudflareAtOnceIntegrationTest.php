<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use GuzzleHttp\Psr7\Response;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\Setup;
use livehand\abtestcraft\cloudflare\Status;
use livehand\abtestcraft\tests\Support\CloudflareButtons;
use livehand\abtestcraft\tests\Support\FakeCloudflare;
use livehand\abtestcraft\tests\Support\ReplicaBehind;
use Psr\Http\Message\RequestInterface;

/**
 * Two administrators at once, or one in two windows: to connect the site and to check it takes up to half a minute, and
 * what was pressed last counts. And what's left when Cloudflare fails halfway.
 */
class CloudflareAtOnceIntegrationTest extends Unit
{
    use CloudflareButtons;
    use ReplicaBehind;

    private const PHASES = [Setup::REWRITE, Setup::CACHE, Setup::HEADERS];

    private const BY_HAND = ' You can delete ABTestCraft’s rules at Cloudflare, unless another site needs them.';

    /** @dataProvider checks */
    public function testWhoeverDisconnectsDuringACheckIsDisconnected(\Closure $press, bool $wasConnected): void
    {
        if ($wasConnected) {
            $this->press('connect', FakeCloudflare::TOKEN);
        }
        // (All it asks for is right: the rules were there then)
        $zone = $this->zone();
        $zone->meanwhile = function (): void {
            $this->haveInEnvironment(FakeCloudflare::TOKEN);
            self::assertStringStartsWith(self::DISCONNECTED, $this->command('disconnect')[1]);
            $this->haveInEnvironment(null);
        };

        $said = \Closure::bind($press, $this, self::class)();

        self::assertGreaterThan(1, $zone->asked);
        self::assertStringEndsWith(Status::OVERTAKEN, trim($said));
        $this->assertDisconnected();
        self::assertFalse(ABTestCraft::getInstance()->cloudflareCheck->hasPassed('https://' . self::HOST . '/'));

        // That's all it was
        $this->zone();
        self::assertSame(self::CONNECTED, $this->press('connect', FakeCloudflare::TOKEN));
        self::assertNotNull(Connection::since(self::HOST));
    }

    /** @return array<string, array{\Closure, bool}> */
    public static function checks(): array
    {
        $checks = [
            '“Check now”' => fn() => $this->press('check'),
            'its command' => fn() => $this->command('check')[1],
            '“Connect”' => fn() => $this->press('connect', FakeCloudflare::TOKEN),
            'its command, in a deploy' => function (): string {
                $this->haveInEnvironment(FakeCloudflare::TOKEN);

                return $this->command('connect')[1];
            },
        ];
        $cases = [];
        foreach ($checks as $name => $press) {
            $cases["$name of a site that’s connected"] = [$press, true];
            $cases["$name of one that isn’t"] = [$press, false];
        }

        return $cases;
    }

    /** A check that fails is about rules that are gone by then, and no reason to say that the site is connected */
    public function testACheckThatFailsBecauseTheSiteWasDisconnected(): void
    {
        $zone = $this->zone(['rewrite' => false]);
        $zone->meanwhile = fn() => $this->command('disconnect');

        self::assertSame(Status::OVERTAKEN, $this->press('connect', FakeCloudflare::TOKEN));

        self::assertNull(Connection::since(self::HOST));
    }

    /**
     * At any moment while the rules are added. Whoever also has them removed waits until that's done, and then there
     * are none left.
     *
     * @dataProvider waysToConnect
     */
    public function testWhoeverDisconnectsWhileTheRulesAreAddedIsDisconnected(\Closure $connect): void
    {
        for ($at = 1; ; $at++) {
            $this->cloudflare = new FakeCloudflare();
            $asked = 0;
            $this->cloudflare->before = function () use (&$asked, $at): void {
                if (++$asked === $at) {
                    Connection::end(self::HOST);
                }
            };

            $said = trim(\Closure::bind($connect, $this, self::class)());

            if ($asked < $at) {
                break;
            }
            self::assertStringEndsWith(Status::OVERTAKEN, $said, "Request $at");
            self::assertNull(Connection::since(self::HOST), "Request $at");
            if ($at <= 2) {
                self::assertSame([], $this->cloudflare->changes, 'Nobody had begun');
            }
            $removed = Setup::inEachZone(
                FakeCloudflare::TOKEN,
                static fn(Setup $setup, string $host) => $setup->removeRules($host),
            );
            self::assertSame([[self::HOST => 'example.com'], []], $removed);
            $this->assertDisconnected();
        }

        // (Once it took no more requests than that)
        self::assertStringNotContainsString(Status::OVERTAKEN, $said);
        self::assertGreaterThan(12, $at);
        self::assertNotNull(Connection::since(self::HOST));
    }

    /** @return array<string, \Closure[]> */
    public static function waysToConnect(): array
    {
        return [
            'with the button' => [fn(): string => $this->press('connect', FakeCloudflare::TOKEN)],
            'with the command' => [function (): string {
                $this->haveInEnvironment(FakeCloudflare::TOKEN);

                return $this->command('connect')[1];
            }],
        ];
    }

    /** ... and the other way round: the site is connected again before its rules are removed */
    public function testWhoeverConnectsItAgainKeepsTheRules(): void
    {
        $this->haveInEnvironment(FakeCloudflare::TOKEN);
        $removals = [
            [Status::RECONNECTED, fn() => $this->press('disconnect', isRemoval: true)],
            [
                self::DISCONNECTED . "\n" . self::HOST . ': ' . Status::RECONNECTED . "\n",
                fn() => $this->command('disconnect')[1],
            ],
        ];
        foreach ($removals as [$expected, $remove]) {
            $this->press('connect', '');
            $rules = $this->cloudflare->rules;
            $this->cloudflare->before = function (): void {
                $this->cloudflare->before = null;
                $this->command('check');
            };

            self::assertSame($expected, $remove());

            self::assertNotNull(Connection::since(self::HOST));
            self::assertSame($rules, $this->cloudflare->rules);
        }
    }

    /** With a read replica, it can look as if somebody had: what was just written isn't there yet */
    public function testNobodyHasDisconnectedItWhereAReplicaIsBehind(): void
    {
        $this->whileTheReplicaIsBehind(function (): void {
            self::assertSame(self::CONNECTED, $this->press('connect', FakeCloudflare::TOKEN));
            self::assertSame('Checked: Cloudflare works.', $this->press('check'));
            self::assertSame(self::CONNECTED, $this->press('connect', FakeCloudflare::TOKEN), 'And again');
        });
    }

    /** With a token in the environment that's done in the background, whenever a test was changed */
    public function testRenewingTheListDoesntConnectASiteAgain(): void
    {
        $this->haveInEnvironment(FakeCloudflare::TOKEN);
        foreach ([1, 3] as $at) {
            $this->press('connect', '');
            Connection::setPages(self::HOST, ['/over']);
            $this->cloudflare->changes = [];
            $asked = 0;
            $this->cloudflare->before = function () use (&$asked, $at): void {
                if (++$asked === $at) {
                    Connection::end(self::HOST);
                }
            };

            self::assertFalse(Setup::renewList(self::HOST));

            self::assertSame([], $this->cloudflare->changes);
            self::assertNull(Connection::since(self::HOST));
            self::assertNull(Connection::problem(self::HOST), 'Nothing went wrong');
            self::assertFalse(Setup::renewList(self::HOST));
            self::assertGreaterThanOrEqual($at, $asked);
            $this->cloudflare->before = null;
        }
    }

    /** The check has found that the third rule does harm, and it's gone by then, with the others */
    public function testARuleThatIsGoneIsntPutBackToSwitchItOff(): void
    {
        $this->press('connect', FakeCloudflare::TOKEN);
        $this->zone(['losesQuery' => true]);
        $this->cloudflare->before = function (): void {
            $this->cloudflare->before = null;
            $this->cloudflare->rules = [];
            Connection::end(self::HOST);
        };

        self::assertSame([self::HOST => true], Setup::check(FakeCloudflare::TOKEN));

        self::assertNull($this->cloudflare->before, 'It was about to');
        $this->assertDisconnected();
    }

    /** Each change was tried and went well. Then Cloudflare itself has a problem. */
    public function testWhenCloudflareFailsHalfway(): void
    {
        $this->failAt(1);
        self::assertSame('Cloudflare answered 503.', $this->press('connect', FakeCloudflare::TOKEN));
        self::assertSame([], $this->cloudflare->rules);

        $this->failAt(2);
        self::assertSame(
            'Cloudflare answered 503. Only some of ABTestCraft’s rules are in now. Try again, and it adds the others.',
            $this->press('connect', FakeCloudflare::TOKEN),
        );
        self::assertSame([Setup::REWRITE], array_keys($this->cloudflare->rules));
        self::assertNull(Connection::since(self::HOST));

        // As it says
        $this->cloudflare->before = null;
        self::assertSame(self::CONNECTED, $this->press('connect', FakeCloudflare::TOKEN));
        $count = fn() => array_map(fn(string $phase) => count($this->cloudflare->ids($phase)), self::PHASES);
        self::assertSame([2, 1, 1], $count());

        // Those for new visitors are in after that, and it can be seen that they aren't
        $this->cloudflare = new FakeCloudflare();
        $this->failAt(4);
        self::assertSame(
            self::CONNECTED . ' New visitors still get their first page from this server. Cloudflare answered 503.',
            $this->press('connect', FakeCloudflare::TOKEN),
        );
        self::assertSame([1, 1, 1], $count());
        $this->cloudflare->before = null;
        self::assertSame(self::CONNECTED, $this->press('connect', FakeCloudflare::TOKEN));
        self::assertSame([2, 1, 1], $count());

        // The page has no button for it once it's disconnected
        $this->haveInEnvironment(FakeCloudflare::TOKEN);
        $this->failAt(3);
        self::assertSame(
            self::DISCONNECTED . ' Cloudflare answered 503.' . self::BY_HAND,
            $this->press('disconnect', isRemoval: true),
        );
        self::assertSame([0, 1, 1], $count());
    }

    /** Cloudflare answers 503 to this change, counted from 1, and to what comes after it */
    private function failAt(int $change): void
    {
        $changes = 0;
        $this->cloudflare->before = static function (RequestInterface $request) use (&$changes, $change): ?Response {
            $isChange = $request->getMethod() !== 'GET' && $request->getUri()->getQuery() === '';

            return $isChange && ++$changes >= $change ? new Response(503) : null;
        };
    }

    private function assertDisconnected(): void
    {
        self::assertNull(Connection::since(self::HOST));
        self::assertNull(Connection::pages(self::HOST));
        foreach (self::PHASES as $phase) {
            self::assertSame([], $this->cloudflare->ids($phase), $phase);
        }
    }
}
