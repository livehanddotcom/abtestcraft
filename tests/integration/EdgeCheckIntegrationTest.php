<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use livehand\abtestcraft\edge\EdgeCheck;
use livehand\abtestcraft\edge\EdgeCopies;
use livehand\abtestcraft\edge\EdgeOutput;
use livehand\abtestcraft\edge\EdgeRules;
use livehand\abtestcraft\jobs\CheckCloudflareJob;
use Psr\Http\Message\RequestInterface;
use yii\base\Event;
use yii\caching\Cache;
use yii\queue\PushEvent;
use yii\queue\Queue;

require_once dirname(__DIR__) . '/_support/EdgeOutput.php';

/**
 * The check that Cloudflare keeps a page's copies, and keeps them apart, before any visitor gets one
 */
class EdgeCheckIntegrationTest extends Unit
{
    private const PAGE = 'https://www.example.com/pricing';
    private const OTHER_PAGE = 'https://www.example.com/contact';

    private EdgeCheck $check;
    private Cache $cache;
    /** @var string[] Addresses that a check was queued for */
    private array $queued = [];
    private int $asked = 0;

    protected function _before(): void
    {
        $this->cache = Craft::$app->getCache();
        Craft::$app->set('cache', self::cache());
        EdgeOutput::start();
        $this->check = new EdgeCheck(['wait' => 0]);
        $this->zone();
        Event::on(Queue::class, Queue::EVENT_BEFORE_PUSH, $this->catch(...));
    }

    protected function _after(): void
    {
        Event::off(Queue::class, Queue::EVENT_BEFORE_PUSH);
        EdgeOutput::stop();
        Craft::$app->set('cache', $this->cache);
    }

    /** @dataProvider zones */
    public function testWhatIsWrongWithAZone(string $expected, array $faults, string $detail = ''): void
    {
        $this->zone($faults);

        self::assertSame($expected, $this->check->run(self::PAGE));
        self::assertSame($expected, $this->check->run(self::PAGE), 'Also while Cloudflare still has the last one’s');

        self::assertSame($expected === EdgeCheck::PASSED, $this->check->passed(self::PAGE));
        $last = $this->check->last(self::OTHER_PAGE);
        self::assertSame([$expected, self::PAGE], [$last['reason'], $last['address']], 'The site’s last check');
        self::assertStringContainsString($detail, $last['detail']);
        $text = EdgeCheck::explain($expected, $last['detail']);
        self::assertStringContainsString($detail, $text);
        if (!in_array($expected, ['unreachable'], true)) {
            self::assertStringNotContainsString('couldn’t reach', $text, 'It has a text of its own');
        }
    }

    public static function zones(): array
    {
        return [
            'healthy' => [EdgeCheck::PASSED, []],
            'healthy, and a moment to keep it' => [EdgeCheck::PASSED, ['slow' => 2]],
            'not behind Cloudflare' => ['not-cloudflare', ['direct' => true]],
            'a bot challenge' => ['challenged', ['status' => 403], 'HTTP 403'],
            'a challenge that says so' => ['challenged', ['status' => 200, 'mitigated' => true]],
            'a redirect' => ['no-answer', ['status' => 301], 'HTTP 301 https://example.com/pricing'],
            'a page of someone else’s' => ['no-answer', ['status' => 200], 'HTTP 200'],
            'a page that’s gone' => ['no-answer', ['site' => 404], 'HTTP 404'],
            'a site that’s down for maintenance' => ['no-answer', ['site' => 503], 'HTTP 503'],
            'without the first rule' => ['not-rewritten', ['rewrite' => false]],
            'the same, and the web server has a file of the page' => ['not-rewritten', ['rewrite' => false, 'file' => true]],
            'healthy, and the web server has a file of the page' => [EdgeCheck::PASSED, ['file' => true]],
            'without the second rule' => ['not-kept', ['keep' => false]],
            'the query string ignored' => ['mixed', ['mixes' => true]],
            'browsers told to keep pages' => ['browser-ttl', ['browser' => 'max-age=14400'], 'max-age=14400'],
            'everything kept' => ['private-kept', ['keepsAll' => true]],
            'sessions not left alone' => ['session', ['sessions' => false]],
            'the page itself kept for everyone' => ['kept-for-all', ['keepsPage' => true]],
            'healthy, and everyone may get the same page' => [EdgeCheck::PASSED, ['keepsPage' => true, 'isPublic' => true]],
            // Whatever is asked for at the page's address, Cloudflare answers with the page it has
            'nothing but the page kept for everyone' => ['kept-for-all', ['has' => 'private, max-age=14400']],
            'without the first rule, and it has the page of a site that lets it' => ['not-rewritten', ['has' => 'public']],
            'unreachable' => ['unreachable', ['down' => true], 'timed out'],
        ];
    }

    public function testAPassLastsADayAndIsRenewedInTime(): void
    {
        $this->check->run(self::PAGE);
        $this->check->refresh(self::PAGE);
        self::assertSame([], $this->queued);

        EdgeOutput::$later = 86400 + 60;
        self::assertTrue($this->check->passed(self::PAGE), 'Until the new check has run');
        $this->check->refresh(self::PAGE);
        $this->check->refresh(self::PAGE);
        self::assertSame([self::PAGE], $this->queued, 'Once, however many visitors');

        EdgeOutput::$later = 86400 + 3700;
        self::assertFalse($this->check->passed(self::PAGE));
        self::assertFalse($this->check->passed(self::OTHER_PAGE));
    }

    public function testAfterAFailureOtherPagesWaitTooAndThenTheyDont(): void
    {
        $this->zone(['rewrite' => false]);
        $this->check->run(self::PAGE);

        EdgeOutput::$later = 540;
        $this->check->refresh(self::OTHER_PAGE);
        self::assertSame([], $this->queued);
        EdgeOutput::$later = 660;
        $this->check->refresh(self::PAGE);
        $this->check->refresh(self::OTHER_PAGE);
        self::assertSame([self::OTHER_PAGE], $this->queued, 'The page itself after an hour');
        EdgeOutput::$later = 3660;
        $this->check->refresh(self::PAGE);
        self::assertSame([self::OTHER_PAGE, self::PAGE], $this->queued);
    }

    public function testDoubtsStopThePageUntilTheNextCheckAndFiveForADay(): void
    {
        for ($doubts = 1; $doubts <= 5; $doubts++) {
            EdgeOutput::$later = $doubts * 400;
            self::assertSame(EdgeCheck::PASSED, $this->check->run(self::PAGE));
            $this->check->doubt(self::PAGE);
            self::assertFalse($this->check->passed(self::PAGE));
            $this->check->doubt(self::PAGE);
        }
        self::assertSame(array_fill(0, 4, self::PAGE), $this->queued);

        self::assertSame('doubts', $this->check->run(self::PAGE), 'Whatever the check says');
        EdgeOutput::$later = 5 * 400 + 86500;
        self::assertSame(EdgeCheck::PASSED, $this->check->run(self::PAGE));
        self::assertSame(EdgeCheck::PASSED, $this->check->run(self::OTHER_PAGE));
    }

    public function testCheckingForSomeoneWhoHasJustChangedTheRules(): void
    {
        // Other pages failed before, and would wait an hour
        $this->zone(['rewrite' => false]);
        $this->check->run(self::OTHER_PAGE);
        // The new rules are there from the third try on
        $this->zone(['rewrite' => false, 'fixedAfter' => 3]);

        $passed = $this->check->runAll(['www.example.com' => self::PAGE]);

        self::assertSame(['www.example.com' => true], $passed);
        $this->check->refresh(self::OTHER_PAGE);
        self::assertSame([self::OTHER_PAGE], $this->queued);
    }

    public function testCheckingAgainLeavesPagesThatWork(): void
    {
        $this->check->run(self::OTHER_PAGE);

        self::assertSame(['www.example.com' => true], $this->check->runAll(['www.example.com' => self::PAGE]));

        self::assertTrue($this->check->passed(self::OTHER_PAGE));
    }

    public function testWhatNewRulesCannotFixIsNotTriedAgain(): void
    {
        $this->zone(['status' => 403]);
        self::assertSame(['a' => false], $this->check->runAll(['a' => self::PAGE]));
        self::assertSame(1, $this->asked);

        $this->zone(['rewrite' => false]);
        self::assertSame(['a' => false], $this->check->runAll(['a' => self::PAGE]));
        self::assertSame(6, $this->asked, 'Five tries');

        // A slow site: nobody waits for all five
        $slow = $this->check = new EdgeCheck(['wait' => 1, 'most' => 0]);
        $this->zone(['rewrite' => false]);
        self::assertSame(['a' => false], $slow->runAll(['a' => self::PAGE]));
        self::assertSame(8, $this->asked);
    }

    /** Cloudflare with both rules in front of the site, or with something wrong */
    private function zone(array $faults = []): void
    {
        $kept = [];
        $visits = 0;
        $answer = function (RequestInterface $request) use ($faults, &$kept, &$visits) {
            $this->asked++;
            if ($faults['down'] ?? false) {
                throw new ConnectException('Connection timed out after 10001 milliseconds', $request);
            }
            self::assertSame('document', $request->getHeaderLine('Sec-Fetch-Dest'));
            self::assertStringContainsString('bot', $request->getHeaderLine('User-Agent'), 'Nobody’s visit');
            $sent = ($faults['direct'] ?? false) ? [] : ['CF-Ray' => '1-SEA'];
            if (!$request->hasHeader('X-ABTestCraft-Check')) {
                self::assertSame('', $request->getHeaderLine('Cookie'), 'Someone new');
                $isKept = ($faults['keepsPage'] ?? false) && $visits++ > 0;

                return new Response(200, $sent + ['CF-Cache-Status' => $isKept ? 'HIT' : 'DYNAMIC']);
            }
            $page = $request->getUri()->getHost() . $request->getUri()->getPath();
            self::assertSame($page, EdgeCopies::signed($request->getHeaderLine('X-ABTestCraft-Check')));
            if (isset($faults['has'])) {
                return new Response(200, $sent + ['CF-Cache-Status' => 'HIT', 'Cache-Control' => $faults['has']]);
            }
            if (isset($faults['status'])) {
                $sent += ($faults['mitigated'] ?? false) ? ['cf-mitigated' => 'challenge'] : [];

                return new Response($faults['status'], $sent + ['Location' => 'https://example.com/pricing']);
            }
            $cookies = $request->getHeaderLine('Cookie');
            preg_match('/' . EdgeRules::COOKIE . '=\d-?~([^~]+)~/', $cookies, $match);
            $hasRule = ($faults['rewrite'] ?? true) || $this->asked > ($faults['fixedAfter'] ?? PHP_INT_MAX);
            $isOwn = ($faults['sessions'] ?? true) && str_contains($cookies, EdgeRules::personalCookies()[0] . '=');
            $name = $hasRule && !$isOwn ? $match[1] : '';
            if ($name === '' && ($faults['file'] ?? false)) {
                return new Response(200, $sent, '<script>var A=window.ABTestCraft=window.ABTestCraft||{}</script>');
            }
            $of = ($faults['mixes'] ?? false) ? 'one for all' : $name;
            $isKept = str_starts_with($name, 'e') && ($faults['keep'] ?? true) || ($faults['keepsAll'] ?? false);
            $isKept = $isKept && $name !== '' && $this->asked > ($faults['slow'] ?? 0) + 1;
            $said = "$name." . bin2hex(random_bytes(8)) . (($faults['isPublic'] ?? false) ? '' : '.private');
            $new = ['X-ABTestCraft-Check' => $said, 'Cache-Control' => $faults['browser'] ?? 'private, no-cache'] + $sent;

            return new Response($faults['site'] ?? 200, $isKept ? $kept[$of] ??= $new : $new);
        };
        $this->check->setClient(new Client([
            'handler' => static fn(RequestInterface $request) => Create::promiseFor($answer($request)),
        ]));
    }

    private function catch(PushEvent $event): void
    {
        if ($event->job instanceof CheckCloudflareJob) {
            $this->queued[] = $event->job->address;
            $event->handled = true;
        }
    }

    /** One that goes by the tests' clock */
    private static function cache(): Cache
    {
        return new class (['serializer' => false]) extends Cache {
            private array $kept = [];

            private static function now(): int
            {
                return time() + EdgeOutput::$later;
            }

            protected function getValue($key)
            {
                [$value, $until] = $this->kept[$key] ?? [false, 0];

                return $until === 0 || $until > self::now() ? $value : false;
            }

            protected function setValue($key, $value, $duration)
            {
                $this->kept[$key] = [$value, $duration ? self::now() + $duration : 0];

                return true;
            }

            protected function addValue($key, $value, $duration)
            {
                return $this->getValue($key) === false && $this->setValue($key, $value, $duration);
            }

            protected function deleteValue($key)
            {
                unset($this->kept[$key]);

                return true;
            }

            protected function flushValues()
            {
                $this->kept = [];

                return true;
            }
        };
    }
}
