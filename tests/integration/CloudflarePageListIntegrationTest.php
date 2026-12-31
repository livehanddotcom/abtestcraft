<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\Json;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Api;
use livehand\abtestcraft\cloudflare\Check;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\NewVisitorRules;
use livehand\abtestcraft\cloudflare\PageList;
use livehand\abtestcraft\cloudflare\Probe;
use livehand\abtestcraft\cloudflare\Rules;
use livehand\abtestcraft\cloudflare\Setup;
use livehand\abtestcraft\jobs\CheckCloudflareJob;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\tests\Support\CloudflareClock;
use livehand\abtestcraft\tests\Support\FakeCloudflare;
use livehand\abtestcraft\tests\Support\FakeZone;
use livehand\abtestcraft\tests\Support\PageRenders;
use yii\base\Event;
use yii\caching\ArrayCache;
use yii\queue\PushEvent;
use yii\queue\Queue;

require_once dirname(__DIR__) . '/_support/CloudflareClock.php';

/**
 * Cloudflare's list of tested pages: which are on it, how it gets into the third rule, and who keeps it right
 */
class CloudflarePageListIntegrationTest extends Unit
{
    use PageRenders;

    private const HOST = 'www.example.com';

    /** Another site's third rule in the same zone */
    private const OTHER_HOST = 'shop.example.com';

    private FakeCloudflare $cloudflare;
    /** @var \Closure[] */
    private array $restore = [];
    /** @var CheckCloudflareJob[] */
    private array $queued = [];

    protected function _before(): void
    {
        $plugin = ABTestCraft::getInstance();
        $general = Craft::$app->getConfig()->getGeneral();
        $was = [
            $general->omitScriptNameInUrls, $general->addTrailingSlashesToUrls, Craft::$app->getCache(),
            $plugin->cloudflareCheck,
        ];
        $this->restore[] = static function () use ($general, $plugin, $was) {
            [$general->omitScriptNameInUrls, $general->addTrailingSlashesToUrls] = $was;
            Craft::$app->set('cache', $was[2]);
            $plugin->set('cloudflareCheck', $was[3]);
            Craft::$container->clear(Api::class);
            array_map(static fn(string $host) => Connection::end($host), [self::HOST, self::OTHER_HOST]);
        };
        [$general->omitScriptNameInUrls, $general->addTrailingSlashesToUrls] = [true, false];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $theirs = $site->getBaseUrl(false);
            $this->restore[] = static fn() => $site->setBaseUrl($theirs);
            $site->setBaseUrl('https://' . ($site->primary ? self::HOST : 'other.example.org') . '/');
        }
        Craft::$app->set('cache', new ArrayCache());
        $this->cloudflare = new FakeCloudflare();
        Craft::$container->set(
            Api::class,
            fn($container, array $params) => new Api($params[0], $this->cloudflare->client()),
        );
        $plugin->set('cloudflareCheck', new Check(['wait' => 0]));
        $this->zone();
        Event::on(Queue::class, Queue::EVENT_BEFORE_PUSH, $this->catch(...));
    }

    protected function _after(): void
    {
        unset($_ENV[Setup::TOKEN], $_SERVER[Setup::TOKEN]);
        CloudflareClock::$later = 0;
        $this->deletePages();
        Event::off(Queue::class, Queue::EVENT_BEFORE_PUSH);
        array_map(static fn(\Closure $restore) => $restore(), array_reverse($this->restore));
        $this->restore = [];
    }

    /** The ones of every test that isn't over, so that nobody has to think of Cloudflare when it starts */
    public function testWhichPagesAreOnIt(): void
    {
        $draft = $this->tested(['status' => Test::STATUS_DRAFT, 'dateCreated' => '2026-12-01 00:00:00']);
        $running = $this->tested(['dateCreated' => '2026-11-01 00:00:00']);
        $below = self::path($this->childOf(Entry::find()->uri(ltrim($running, '/'))->one()));
        $belowNow = self::path($this->childOf(Entry::find()->uri(ltrim($draft, '/'))->one()));
        $paused = $this->tested(['status' => Test::STATUS_PAUSED]);
        $notListed = [
            'over' => $this->tested(['status' => Test::STATUS_COMPLETED]),
            'in the trash' => $this->tested(['dateDeleted' => Db::prepareDateForDb(new \DateTime())]),
            'for phones' => $this->tested(['targeting' => Json::encode(['device' => 'mobile'])]),
            'a split that can’t be shared out' => $this->tested(share: 10),
        ];

        $listed = $this->listed();

        self::assertSame([], array_intersect($notListed, $listed));
        // Running tests' own pages first, then other tests', then what's below them
        self::assertSame([$running, $paused, $draft, $below, $belowNow], $listed);
        self::assertSame([], $this->ofMine(PageList::of(self::OTHER_HOST)));
        self::assertSame([], $this->ofMine(PageList::of('other.example.org')));

        // Whoever has to be asked first gets their page from the server
        $settings = ABTestCraft::getInstance()->getSettings();
        $this->restore[] = static fn() => $settings->requireConsent = false;
        $settings->requireConsent = true;
        self::assertSame([], $this->listed());
    }

    /** "Change this page" is about one page: those below it are as they always are */
    public function testPagesBelowOneWithADraftArentOnIt(): void
    {
        $page = $this->tested();
        $below = self::path($this->childOf(Entry::find()->uri(ltrim($page, '/'))->one()));
        self::assertSame([$page, $below], $this->listed());

        Db::update('{{%abtestcraft_tests}}', ['variantType' => Test::VARIANT_TYPE_DRAFT], ['id' => $this->testIds]);

        self::assertSame([$page], $this->listed());
    }

    public function testOnlyAsManyAsTheRuleHasRoomFor(): void
    {
        $paths = array_map(static fn(int $i) => "/pages/a-page-with-a-name/number-$i", range(1, 300));

        $when = NewVisitorRules::numberWhen(self::HOST, $paths);

        $listed = NewVisitorRules::pathsIn($when);
        self::assertLessThanOrEqual(4096, strlen($when));
        self::assertGreaterThan(4096 - 50, strlen($when));
        self::assertSame(array_slice($paths, 0, count($listed)), $listed, 'The first ones');
        self::assertGreaterThan(80, count($listed));
        self::assertSame([], NewVisitorRules::pathsIn(NewVisitorRules::numberWhen(self::HOST, [])));
        self::assertSame(['/'], NewVisitorRules::pathsIn(NewVisitorRules::numberWhen(self::HOST, ['/'])));
    }

    public function testConnectingPutsTheListInAndLeavesOthers(): void
    {
        $page = $this->tested();
        $others = $this->cloudflare->add(Setup::REWRITE, NewVisitorRules::number(self::OTHER_HOST, ['/cart']));

        self::assertSame(['example.com', null], $this->asker()->connect(self::HOST));

        [$other, $first, $third] = $this->cloudflare->rules[Setup::REWRITE];
        self::assertSame($others, $other['id']);
        self::assertSame(Rules::rewrite()['expression'], $first['expression']);
        self::assertContains($page, NewVisitorRules::pathsIn($third['expression']));
        self::assertStringContainsString('http.host eq "www.example.com"', $third['expression']);
        // The fourth before the third, or the site wouldn't know for a moment what ads add
        $phases = array_map(
            static fn(string $change) => preg_match('~set-(\w+)/rules~', $change, $match) === 1 ? $match[1] : 'new',
            $this->cloudflare->changes,
        );
        self::assertSame([Setup::REWRITE, 'new', 'new', Setup::REWRITE], $phases);
        $known = Connection::pages(self::HOST);
        self::assertContains($page, $known['paths']);
        self::assertEqualsWithDelta(180 * 86400, $known['until'] - time(), 86400 + 5);
        self::assertStringContainsString("http.request.timestamp.sec lt {$known['until']}", $third['expression']);

        // Nothing to do the second time
        $this->cloudflare->changes = [];
        $this->asker()->connect(self::HOST);
        self::assertSame([], $this->cloudflare->changes);

        // Neither host's list takes the other's away
        $this->asker()->connect(self::OTHER_HOST);
        self::assertCount(2, $this->cloudflare->ids(Setup::REWRITE), 'No tests there any more');
        self::assertContains($page, $this->inRule());
        $this->asker()->removeRules(self::HOST);
        self::assertSame([], $this->cloudflare->ids(Setup::REWRITE));
        self::assertSame([], $this->cloudflare->ids(Setup::HEADERS));
    }

    public function testTheListFollowsTheTestsAndGoesWithTheLast(): void
    {
        $one = $this->tested();
        $this->asker()->connect(self::HOST);
        $id = $this->thirdRule()['id'];
        self::assertSame([[], true], [$this->ofMine(PageList::missing(self::HOST)), PageList::isCurrent(self::HOST)]);

        $other = $this->tested(['status' => Test::STATUS_DRAFT]);
        self::assertSame([$other], $this->ofMine(PageList::missing(self::HOST)));
        self::assertFalse(PageList::isCurrent(self::HOST));
        $this->asker()->connect(self::HOST);
        self::assertSame([$one, $other], $this->ofMine($this->inRule()));
        self::assertSame($id, $this->thirdRule()['id'], 'Changed where it is');
        self::assertTrue(PageList::isCurrent(self::HOST));

        // A page below one that's listed isn't missed, though there's room for it
        $below = self::path($this->childOf(Entry::find()->uri(ltrim($one, '/'))->one()));
        self::assertSame([], $this->ofMine(PageList::missing(self::HOST)));
        self::assertFalse(PageList::isCurrent(self::HOST));

        Db::update('{{%abtestcraft_tests}}', ['status' => Test::STATUS_COMPLETED], ['id' => $this->testIds]);
        self::assertSame([], $this->ofMine(PageList::missing(self::HOST)));
        self::assertFalse(PageList::isCurrent(self::HOST));
        $this->asker()->connect(self::HOST);
        self::assertSame([], array_intersect([$one, $other, $below], $this->inRule()));
        self::assertTrue(PageList::isCurrent(self::HOST));
    }

    /** One that's forgotten, on a site whose plugin was uninstalled, doesn't cost anything for good */
    public function testTheThirdRuleEndsUnlessItIsRenewed(): void
    {
        $this->tested();
        $this->asker()->connect(self::HOST);
        $until = Connection::pages(self::HOST)['until'];
        CloudflareClock::$later = 140 * 86400;
        self::assertTrue(PageList::isCurrent(self::HOST));

        CloudflareClock::$later = 152 * 86400;
        self::assertFalse(PageList::isCurrent(self::HOST));
        $this->asker()->connect(self::HOST);

        self::assertTrue(PageList::isCurrent(self::HOST));
        self::assertGreaterThan($until + 150 * 86400, Connection::pages(self::HOST)['until']);
    }

    /** The owner's own rules come first, and another page rule of theirs after ours is moved in front of it */
    public function testARuleAfterTheListIsMovedInFrontOfIt(): void
    {
        $this->tested();
        $this->asker()->connect(self::HOST);
        $own = $this->cloudflare->add(Setup::REWRITE, [
            'expression' => 'http.request.uri.path eq "/old"', 'action' => 'rewrite', 'enabled' => true,
            'action_parameters' => ['uri' => ['path' => ['value' => '/new']]],
        ]);

        $this->asker()->connect(self::HOST);

        self::assertSame($own, $this->cloudflare->ids(Setup::REWRITE)[0]);
        self::assertCount(3, $this->cloudflare->ids(Setup::REWRITE));
    }

    /** The first two do without it: whoever comes back gets their copies */
    public function testNoRoomForTheThird(): void
    {
        $this->tested();
        $this->cloudflare->most = 1;

        [$zone, $problem] = $this->asker()->connect(self::HOST);

        self::assertSame('example.com', $zone);
        self::assertStringStartsWith('New visitors still get their first page from this server. ', (string) $problem);
        self::assertStringContainsString('exceeded maximum number of rules', (string) $problem);
        self::assertCount(1, $this->cloudflare->ids(Setup::REWRITE));
        self::assertSame([], $this->cloudflare->ids(Setup::HEADERS), 'Both or neither');
        self::assertNotNull(Connection::since(self::HOST));
        self::assertNull(Connection::pages(self::HOST));
        self::assertSame([[], true], [PageList::missing(self::HOST), PageList::isCurrent(self::HOST)], 'Not known');
    }

    /** With the token in the environment nobody has to do anything when a test is added */
    public function testATokenInTheEnvironmentKeepsItRight(): void
    {
        $this->tested();
        $this->asker()->connect(self::HOST);
        $tests = ABTestCraft::getInstance()->tests;
        $other = $this->tested(['status' => Test::STATUS_PAUSED]);
        $test = $tests->getTestById(end($this->testIds));
        self::assertSame([], $this->queued, 'Without one, the settings page says so');

        $_ENV[Setup::TOKEN] = $_SERVER[Setup::TOKEN] = FakeCloudflare::TOKEN;
        $test->name .= ' again';
        self::assertTrue($tests->saveTest($test));

        self::assertCount(1, $this->queued);
        self::assertSame(self::HOST, parse_url($this->queued[0]->address, PHP_URL_HOST));
        $zone = $this->zone();
        $this->queued[0]->execute(null);
        self::assertContains($other, $this->inRule());
        self::assertTrue(PageList::isCurrent(self::HOST));
        self::assertGreaterThan(0, $zone->asked, 'And the page is checked with it');

        // Any other change is nothing to do with the list
        $test->name .= ' and again';
        self::assertTrue($tests->saveTest($test));
        self::assertCount(1, $this->queued);

        // A page that moved: the day's check of any page notices
        $page = Entry::find()->id($test->controlEntryId)->status(null)->one();
        $page->slug .= '-moved';
        self::assertTrue(Craft::$app->getElements()->saveElement($page));
        $this->queued[0]->execute(null);
        self::assertContains(self::path($page), $this->inRule());
        self::assertNotContains($other, $this->inRule());
    }

    public function testNothingIsRenewedOnceItsDisconnected(): void
    {
        $_ENV[Setup::TOKEN] = $_SERVER[Setup::TOKEN] = FakeCloudflare::TOKEN;
        $this->tested();
        $this->asker()->connect(self::HOST);
        $this->asker()->removeRules(self::HOST);
        Connection::end(self::HOST);
        $this->cloudflare->changes = $this->queued = [];

        $this->tested();
        $job = new CheckCloudflareJob(['address' => 'https://' . self::HOST . '/']);
        $job->execute(null);

        self::assertSame([[], []], [$this->queued, $this->cloudflare->changes]);
    }

    /** What ads add is what their owners go by: rather no copies than visits without it */
    public function testTheListIsTakenOutWhereItsParametersAreLost(): void
    {
        $page = $this->tested();
        $this->asker()->connect(self::HOST);
        self::assertContains($page, $this->inRule());
        $zone = $this->zone(['losesQuery' => true]);

        self::assertSame([true], array_values(array_intersect_key(
            Setup::check(FakeCloudflare::TOKEN),
            [self::HOST => 1],
        )), 'Whoever comes back gets their copies');

        self::assertGreaterThan(0, $zone->askedAsNew);
        self::assertSame(Probe::QUERY_LOST, ABTestCraft::getInstance()->cloudflareCheck
            ->last('https://' . self::HOST . '/')['forNew']);
        self::assertCount(1, $this->cloudflare->ids(Setup::REWRITE));
        self::assertNotNull(Connection::since(self::HOST));
        self::assertNull(Connection::pages(self::HOST), 'It isn’t put in again by itself');
    }

    /**
     * A page with a test
     *
     * @param array<string, mixed> $set The test's columns that are other than a running test's for everyone
     * @param int $share Of the visitors, for the variant
     * @return string The page's path
     */
    private function tested(array $set = [], int $share = 50): string
    {
        [$page, $test] = $this->runningTest();
        if ($set !== []) {
            Db::update('{{%abtestcraft_tests}}', $set, ['id' => $test->id]);
        }
        Db::update('{{%abtestcraft_variants}}', ['trafficShare' => $share], ['testId' => $test->id]);
        ABTestCraft::getInstance()->variants->forget((int) $test->id);

        return self::path($page);
    }

    private static function path(Entry $page): string
    {
        return "/$page->uri";
    }

    /** @return string[] The pages made here that are on the list (this site can have more tests) */
    private function listed(): array
    {
        return $this->ofMine(PageList::of(self::HOST));
    }

    /**
     * @param string[] $paths
     * @return string[]
     */
    private function ofMine(array $paths): array
    {
        $mine = array_map(self::path(...), Entry::find()->id($this->pageIds)->status(null)->all());

        return array_values(array_intersect($paths, $mine));
    }

    /** @return array<string, mixed>|null This host's, as it's in Cloudflare */
    private function thirdRule(): ?array
    {
        $rules = array_filter(
            $this->cloudflare->rules[Setup::REWRITE],
            static fn(array $rule) => str_contains($rule['expression'], NewVisitorRules::ofHost(self::HOST)),
        );
        self::assertLessThanOrEqual(1, count($rules));

        return array_pop($rules);
    }

    /** @return string[] The pages in it */
    private function inRule(): array
    {
        return NewVisitorRules::pathsIn($this->thirdRule()['expression'] ?? '');
    }

    private function asker(): Setup
    {
        return new Setup(new Api(FakeCloudflare::TOKEN, $this->cloudflare->client()));
    }

    /** Cloudflare in front of the site, for the check */
    private function zone(array $faults = []): FakeZone
    {
        $zone = new FakeZone($faults);
        ABTestCraft::getInstance()->cloudflareCheck->setClient($zone->client());

        return $zone;
    }

    private function catch(PushEvent $event): void
    {
        if ($event->job instanceof CheckCloudflareJob) {
            $this->queued[] = $event->job;
            $event->handled = true;
        }
    }
}
