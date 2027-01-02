<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use livehand\abtestcraft\cloudflare\Check;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\GivenCopies;
use livehand\abtestcraft\cloudflare\JoinScript;
use livehand\abtestcraft\cloudflare\Probe;
use livehand\abtestcraft\cloudflare\Status;
use livehand\abtestcraft\jobs\CheckCloudflareJob;
use livehand\abtestcraft\tests\Support\CloudflareClock;
use livehand\abtestcraft\tests\Support\FakeZone;
use yii\base\Event;
use yii\caching\Cache;
use yii\db\Transaction;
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

    private const HOST = 'www.example.com';

    /** Those of the page's test */
    private const VERSIONS = ['control', 'variant'];

    private Check $check;
    private Cache $cache;
    private Transaction $transaction;
    /** @var string[] Addresses that a check was queued for */
    private array $queued = [];

    protected function _before(): void
    {
        $this->transaction = Craft::$app->getDb()->beginTransaction();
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
        $this->transaction->rollBack();
    }

    /** Visitors' browsers report each version of a page */
    private function report(string $page = self::PAGE): void
    {
        foreach (self::VERSIONS as $version) {
            $this->check->refresh($page, $version);
        }
    }

    private function obstacle(string $page = self::PAGE): ?string
    {
        return $this->check->obstacleForNew($page, self::VERSIONS);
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

    /** @dataProvider zonesForNew */
    public function testWhatIsWrongForPeopleWhoAreNew(string $expected, array $faults): void
    {
        $zone = $this->zone($faults);
        // Its visitors' browsers report the page
        $this->report();

        self::assertSame(Probe::PASSED, $this->check->run(self::PAGE), 'Those who come back get their copies');

        self::assertSame($expected, $this->check->last(self::PAGE)['forNew']);
        self::assertSame($expected === Probe::PASSED ? null : $expected, $this->obstacle());
        self::assertLessThanOrEqual(5, $zone->askedAsNew);
        self::assertSame($expected === Probe::PASSED ? [0, 1] : [], $zone->versionsOpened);
        if ($expected !== Probe::PASSED) {
            self::assertNotSame(Status::explainForNew('anything else'), Status::explainForNew($expected));
        }
    }

    public static function zonesForNew(): array
    {
        $copy = JoinScript::REPORTS;

        return [
            'healthy' => [Probe::PASSED, []],
            'a script may be in the page' => [Probe::PASSED, ['policy' => "script-src 'self' 'unsafe-inline'"]],
            'it mayn’t' => ['policy', ['policy' => "script-src 'self'"]],
            'not on the list' => [Probe::NOT_LISTED, ['listedAfter' => 100]],
            'without the fourth rule' => [Probe::QUERY_LOST, ['losesQuery' => true]],
            'everything kept' => ['kept-for-new', ['keepsForNew' => true]],
            'it has somebody’s page under a number' => ['kept-for-new', ['hasForNew' => '<html>Hello Ann</html>']],
            'it has the copies that visitors got' => [Probe::PASSED, ['hasForNew' => "<html><script>$copy</script></html>"]],
            'a bot challenge for all but good bots' => ['challenged', ['new' => 403]],
        ];
    }

    /** A copy leaves counting its visitors to their browsers: one has to have reported the page */
    public function testNobodyNewGetsACopyOfAPageThatWasNeverReported(): void
    {
        $this->check->run(self::PAGE);
        self::assertSame(Check::UNREPORTED, $this->obstacle());
        self::assertSame(Check::UNCHECKED, $this->obstacle(self::OTHER_PAGE));

        $this->report();
        self::assertNull($this->obstacle());

        // With the next check there, but no report any more
        CloudflareClock::$later = 86400;
        $this->check->run(self::PAGE);
        self::assertNull($this->obstacle());
        CloudflareClock::$later = 2 * 86400 + 60;
        self::assertSame(Check::UNREPORTED, $this->obstacle());
        $this->check->run(self::PAGE);
        self::assertSame(Check::UNREPORTED, $this->obstacle());
        CloudflareClock::$later = 3 * 86400 + 3700;
        self::assertSame(Check::UNCHECKED, $this->obstacle());
    }

    /** Something in one version can stop its reports, and the others' say nothing about that */
    public function testNobodyNewGetsACopyUntilEachVersionWasReported(): void
    {
        $this->check->run(self::PAGE);
        $this->check->refresh(self::PAGE, 'control');
        self::assertSame(['variant'], $this->check->unreported(self::PAGE, self::VERSIONS));
        self::assertSame(Check::UNREPORTED, $this->obstacle());
        self::assertNull($this->check->obstacleForNew(self::PAGE, ['control']), 'A test that shows no other');

        $this->check->refresh(self::PAGE, 'variant');
        self::assertNull($this->obstacle());
    }

    /** For two days after the last report, not after the first */
    public function testItStaysKnownForAsLongAsBrowsersReport(): void
    {
        foreach ([0, 1, 30, 76, 123] as $hours) {
            CloudflareClock::$later = $hours * 3600 + 60;
            $this->report();
            $this->check->run(self::PAGE);
            self::assertNull($this->obstacle(), "After $hours hours");
        }
        CloudflareClock::$later += 47 * 3600;
        $this->check->refresh(self::PAGE, 'control');
        $this->check->run(self::PAGE);
        self::assertNull($this->obstacle());
        CloudflareClock::$later += 7200;
        self::assertSame(['variant'], $this->check->unreported(self::PAGE, self::VERSIONS));
    }

    /** People who are new leave counting them to their browser. Once those of one version don't any more, this counts. */
    public function testOneVersionThatNobodyReportsStopsTheCopiesOfAll(): void
    {
        $this->check->run(self::PAGE);
        $this->report();
        for ($i = 0; $i < 10; $i++) {
            CloudflareClock::$later = $i * 7;
            self::assertTrue($this->check->expectReport(self::PAGE, 'control'));
            self::assertTrue($this->check->expectReport(self::PAGE, 'variant'));
            $this->check->refresh(self::PAGE, 'control');
        }
        self::assertSame([null, []], [$this->obstacle(), $this->queued]);

        self::assertFalse($this->check->expectReport(self::PAGE, 'variant'));
        self::assertSame([self::PAGE], $this->queued, 'It can say why');
        self::assertSame(['variant'], $this->check->unreported(self::PAGE, self::VERSIONS));
        $this->check->refresh(self::PAGE, 'control');
        self::assertSame(Check::UNREPORTED, $this->obstacle(), 'The other version’s reports don’t end that');

        $this->check->refresh(self::PAGE, 'variant');
        self::assertNull($this->obstacle());
        self::assertTrue($this->check->expectReport(self::PAGE, 'variant'));
    }

    /** The check opens each version with what ads add. If that fails, it's only not known whether it's the same page. */
    public function testAVersionThatCouldntBeOpenedChangesNothing(): void
    {
        foreach (['timesOut', 'isOver'] as $fault) {
            $zone = $this->zone([$fault => true]);
            self::assertSame(Probe::PASSED, $this->check->run(self::PAGE));
            self::assertSame([[0], Probe::PASSED], [$zone->versionsOpened, $this->check->last(self::PAGE)['forNew']]);
        }
    }

    /** ... which is asked when someone from an ad comes: once for each state the page is in, and not all the time */
    public function testAPageIsCheckedAgainOnceItHasChanged(): void
    {
        $again = function (string $page, int $later): array {
            CloudflareClock::$later = $later;
            $this->check->again(self::PAGE, $page);
            [$queued, $this->queued] = [$this->queued, []];
            if ($queued !== []) {
                $this->check->run(self::PAGE);
            }

            return $queued;
        };
        self::assertSame([self::PAGE], $again('one', 0));
        self::assertSame([], $again('one', 700));
        self::assertSame([self::PAGE], $again('two', 700));
        self::assertSame([], $again('three', 900), 'It has only just been checked');
        self::assertSame([self::PAGE], $again('three', 1400));
        self::assertSame([], $again('one', 86000));
        self::assertSame([self::PAGE], $again('one', 87000), 'Once a day will do');
    }

    public function testAPageThatFailsIsntCheckedForPeopleWhoAreNew(): void
    {
        $zone = $this->zone(['mixes' => true]);
        $this->report();

        $this->check->run(self::PAGE);

        self::assertSame([0, null], [$zone->askedAsNew, $this->check->last(self::PAGE)['forNew']]);
        self::assertSame(Check::UNCHECKED, $this->obstacle());
    }

    /** A web server that says which scripts may run mostly says so on every page */
    public function testAPolicyIsExpectedOnPagesThatArentCheckedYet(): void
    {
        $this->zone(['policy' => "script-src 'self'"]);
        $this->check->run(self::PAGE);
        self::assertSame(Probe::POLICY, $this->obstacle(self::OTHER_PAGE));
        self::assertSame(Check::UNCHECKED, $this->obstacle('https://shop.example.com/'));

        $this->zone();
        $this->report(self::OTHER_PAGE);
        $this->check->run(self::OTHER_PAGE);

        self::assertNull($this->obstacle(self::OTHER_PAGE));
        self::assertSame(Probe::POLICY, $this->obstacle());
    }

    /** A page's copies are there for eleven minutes after the last one was given, and for as long as it goes on */
    public function testHowLongCopiesCanBeOut(): void
    {
        $canBeOut = static function (int $later): array {
            CloudflareClock::$later = $later;

            return [GivenCopies::canBeOut(self::PAGE, false), GivenCopies::canBeOut(self::PAGE, true)];
        };
        self::assertSame([false, false], $canBeOut(0));
        GivenCopies::note(self::PAGE, false);
        self::assertSame([true, false], $canBeOut(660));
        GivenCopies::note(self::PAGE, false);
        self::assertSame([true, false], $canBeOut(1320));
        self::assertSame([false, false], $canBeOut(1441));
    }

    public function testAPageIsCheckedAgainOnceItIsOnTheList(): void
    {
        $this->zone(['listedAfter' => 1]);
        $this->check->run(self::PAGE);
        CloudflareClock::$later = 60;
        $this->report();
        Connection::setPages(self::HOST, ['/contact']);
        $this->report();
        self::assertSame([], $this->queued, 'It isn’t on it');

        Connection::setPages(self::HOST, ['/pricing', '/contact']);
        $this->report();
        self::assertSame([self::PAGE], $this->queued, 'At once');
        self::assertSame(Probe::PASSED, $this->check->run(self::PAGE));
        self::assertNull($this->obstacle());
        CloudflareClock::$later = 7200;
        $this->report();
        self::assertSame([self::PAGE], $this->queued, 'It works');
    }

    public function testWhatIsWrongForNewVisitorsOfAPageOnTheListIsCheckedEveryHour(): void
    {
        Connection::setPages(self::HOST, ['/pricing']);
        CloudflareClock::$later = 60;
        $this->zone(['losesQuery' => true]);
        $this->check->run(self::PAGE);

        CloudflareClock::$later = 3600;
        $this->report();
        self::assertSame([], $this->queued);
        CloudflareClock::$later = 3700;
        $this->report();
        self::assertSame([self::PAGE], $this->queued);
    }

    public function testAPassLastsADayAndIsRenewedInTime(): void
    {
        $this->check->run(self::PAGE);
        $this->report();
        self::assertSame([], $this->queued);

        CloudflareClock::$later = 86400 + 60;
        self::assertTrue($this->check->hasPassed(self::PAGE), 'Until the new check has run');
        $this->report();
        $this->report();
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
        $this->report(self::OTHER_PAGE);
        self::assertSame([], $this->queued);
        CloudflareClock::$later = 660;
        $this->report();
        $this->report(self::OTHER_PAGE);
        self::assertSame([self::OTHER_PAGE], $this->queued, 'The page itself after an hour');
        CloudflareClock::$later = 3660;
        $this->report();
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

        $passed = $this->check->runAll([self::HOST => self::PAGE]);

        self::assertSame([self::HOST => true], $passed);
        $this->report(self::OTHER_PAGE);
        self::assertSame([self::OTHER_PAGE], $this->queued);
    }

    /** The list of pages takes as long to get to all of Cloudflare as a rule */
    public function testCheckingForSomeoneWhosePagesWereJustListed(): void
    {
        $zone = $this->zone(['listedAfter' => 2]);
        self::assertSame([self::HOST => true], $this->check->runAll([self::HOST => self::PAGE]));
        self::assertSame(1, $zone->askedAsNew, 'It doesn’t have to be on the list');

        Connection::setPages(self::HOST, ['/pricing']);
        self::assertSame([self::HOST => true], $this->check->runAll([self::HOST => self::PAGE]));
        self::assertSame(Probe::PASSED, $this->check->last(self::PAGE)['forNew']);
    }

    public function testCheckingAgainLeavesPagesThatWork(): void
    {
        $this->check->run(self::OTHER_PAGE);

        self::assertSame([self::HOST => true], $this->check->runAll([self::HOST => self::PAGE]));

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

        $hosts = ['a' => self::PAGE, 'b' => self::OTHER_PAGE];
        $zone = $this->zone(['rewrite' => false]);
        self::assertSame(['a' => false, 'b' => false], $this->check->runAll($hosts, ['b']));
        self::assertSame(1 + 5, $zone->asked, 'Only one of them has new rules');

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
