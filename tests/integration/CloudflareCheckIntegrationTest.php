<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use livehand\abtestcraft\cloudflare\Check;
use livehand\abtestcraft\cloudflare\Probe;
use livehand\abtestcraft\cloudflare\Status;
use livehand\abtestcraft\jobs\CheckCloudflareJob;
use livehand\abtestcraft\tests\Support\CloudflareClock;
use livehand\abtestcraft\tests\Support\FakeZone;
use yii\base\Event;
use yii\caching\Cache;
use yii\queue\PushEvent;
use yii\queue\Queue;

require_once dirname(__DIR__) . '/_support/CloudflareClock.php';

/**
 * The check that Cloudflare keeps a page's copies, and keeps them apart, before any visitor gets one
 */
class CloudflareCheckIntegrationTest extends Unit
{
    private const PAGE = 'https://www.example.com/pricing';
    private const OTHER_PAGE = 'https://www.example.com/contact';

    private Check $check;
    private Cache $cache;
    /** @var string[] Addresses that a check was queued for */
    private array $queued = [];

    protected function _before(): void
    {
        $this->cache = Craft::$app->getCache();
        Craft::$app->set('cache', self::cache());
        $this->check = new Check(['wait' => 0]);
        $this->zone();
        Event::on(Queue::class, Queue::EVENT_BEFORE_PUSH, $this->catch(...));
    }

    protected function _after(): void
    {
        Event::off(Queue::class, Queue::EVENT_BEFORE_PUSH);
        CloudflareClock::$later = 0;
        Craft::$app->set('cache', $this->cache);
    }

    /** @dataProvider zones */
    public function testWhatIsWrongWithAZone(string $expected, array $faults, string $detail = ''): void
    {
        $this->zone($faults);

        self::assertSame($expected, $this->check->run(self::PAGE));
        self::assertSame($expected, $this->check->run(self::PAGE), 'Also while Cloudflare still has the last one’s');

        self::assertSame($expected === Probe::PASSED, $this->check->hasPassed(self::PAGE));
        $last = $this->check->last(self::OTHER_PAGE);
        self::assertSame([$expected, self::PAGE], [$last['result'], $last['address']], 'The site’s last check');
        self::assertStringContainsString($detail, $last['detail']);
        $text = Status::explain($expected, $last['detail']);
        self::assertStringContainsString($detail, $text);
        if (!in_array($expected, ['unreachable'], true)) {
            self::assertStringNotContainsString('couldn’t reach', $text, 'It has a text of its own');
        }
    }

    public static function zones(): array
    {
        return [
            'healthy' => [Probe::PASSED, []],
            'healthy, and a moment to keep it' => [Probe::PASSED, ['slow' => 2]],
            'not behind Cloudflare' => ['not-cloudflare', ['direct' => true]],
            'a bot challenge' => ['challenged', ['status' => 403], 'HTTP 403'],
            'a challenge that says so' => ['challenged', ['status' => 200, 'mitigated' => true]],
            'a redirect' => ['no-answer', ['status' => 301], 'HTTP 301 https://example.com/pricing'],
            'a page of someone else’s' => ['no-answer', ['status' => 200], 'HTTP 200'],
            'a page that’s gone' => ['no-answer', ['site' => 404], 'HTTP 404'],
            'a site that’s down for maintenance' => ['no-answer', ['site' => 503], 'HTTP 503'],
            'without the first rule' => ['not-rewritten', ['rewrite' => false]],
            'the same, and the web server has a file of the page' => ['not-rewritten', ['rewrite' => false, 'file' => true]],
            'healthy, and the web server has a file of the page' => [Probe::PASSED, ['file' => true]],
            'without the second rule' => ['not-kept', ['keep' => false]],
            'the query string ignored' => ['mixed', ['mixes' => true]],
            'browsers told to keep pages' => ['browser-ttl', ['browser' => 'max-age=14400'], 'max-age=14400'],
            'everything kept' => ['private-kept', ['keepsAll' => true]],
            'sessions not left alone' => ['session', ['sessions' => false]],
            'the page itself kept for everyone' => ['kept-for-all', ['keepsPage' => true]],
            'healthy, and everyone may get the same page' => [Probe::PASSED, ['keepsPage' => true, 'isPublic' => true]],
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

        CloudflareClock::$later = 86400 + 60;
        self::assertTrue($this->check->hasPassed(self::PAGE), 'Until the new check has run');
        $this->check->refresh(self::PAGE);
        $this->check->refresh(self::PAGE);
        self::assertSame([self::PAGE], $this->queued, 'Once, however many visitors');

        CloudflareClock::$later = 86400 + 3700;
        self::assertFalse($this->check->hasPassed(self::PAGE));
        self::assertFalse($this->check->hasPassed(self::OTHER_PAGE));
    }

    public function testAfterAFailureOtherPagesWaitTooAndThenTheyDont(): void
    {
        $this->zone(['rewrite' => false]);
        $this->check->run(self::PAGE);

        CloudflareClock::$later = 540;
        $this->check->refresh(self::OTHER_PAGE);
        self::assertSame([], $this->queued);
        CloudflareClock::$later = 660;
        $this->check->refresh(self::PAGE);
        $this->check->refresh(self::OTHER_PAGE);
        self::assertSame([self::OTHER_PAGE], $this->queued, 'The page itself after an hour');
        CloudflareClock::$later = 3660;
        $this->check->refresh(self::PAGE);
        self::assertSame([self::OTHER_PAGE, self::PAGE], $this->queued);
    }

    public function testDoubtsStopThePageUntilTheNextCheckAndFiveForADay(): void
    {
        for ($doubts = 1; $doubts <= 5; $doubts++) {
            CloudflareClock::$later = $doubts * 400;
            self::assertSame(Probe::PASSED, $this->check->run(self::PAGE));
            $this->check->doubt(self::PAGE);
            self::assertFalse($this->check->hasPassed(self::PAGE));
            $this->check->doubt(self::PAGE);
        }
        self::assertSame(array_fill(0, 4, self::PAGE), $this->queued);

        self::assertSame('doubts', $this->check->run(self::PAGE), 'Whatever the check says');
        CloudflareClock::$later = 5 * 400 + 86500;
        self::assertSame(Probe::PASSED, $this->check->run(self::PAGE));
        self::assertSame(Probe::PASSED, $this->check->run(self::OTHER_PAGE));
    }

    public function testCheckingForSomeoneWhoHasJustChangedTheRules(): void
    {
        // Other pages failed before, and would wait an hour
        $this->zone(['rewrite' => false]);
        $this->check->run(self::OTHER_PAGE);
        // The new rules are there from the third try on
        $this->zone(['rewrite' => false, 'fixedAfter' => 2]);

        $passed = $this->check->runAll(['www.example.com' => self::PAGE]);

        self::assertSame(['www.example.com' => true], $passed);
        $this->check->refresh(self::OTHER_PAGE);
        self::assertSame([self::OTHER_PAGE], $this->queued);
    }

    public function testCheckingAgainLeavesPagesThatWork(): void
    {
        $this->check->run(self::OTHER_PAGE);

        self::assertSame(['www.example.com' => true], $this->check->runAll(['www.example.com' => self::PAGE]));

        self::assertTrue($this->check->hasPassed(self::OTHER_PAGE));
    }

    public function testWhatNewRulesCannotFixIsNotTriedAgain(): void
    {
        $zone = $this->zone(['status' => 403]);
        self::assertSame(['a' => false], $this->check->runAll(['a' => self::PAGE]));
        self::assertSame(1, $zone->asked);

        $zone = $this->zone(['rewrite' => false]);
        self::assertSame(['a' => false], $this->check->runAll(['a' => self::PAGE]));
        self::assertSame(5, $zone->asked, 'Five tries');

        // A slow site: nobody waits for all five
        $this->check = new Check(['wait' => 1, 'most' => 0]);
        $zone = $this->zone(['rewrite' => false]);
        self::assertSame(['a' => false], $this->check->runAll(['a' => self::PAGE]));
        self::assertSame(2, $zone->asked);
    }

    /** Cloudflare with both rules in front of the site, or with something wrong */
    private function zone(array $faults = []): FakeZone
    {
        $zone = new FakeZone($faults);
        $this->check->setClient($zone->client());

        return $zone;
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
                return time() + CloudflareClock::$later;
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
