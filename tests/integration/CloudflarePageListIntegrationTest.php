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
use livehand\abtestcraft\cloudflare\Status;
use livehand\abtestcraft\jobs\CheckCloudflareJob;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\tests\Support\CloudflareClock;
use livehand\abtestcraft\tests\Support\FakeCloudflare;
use livehand\abtestcraft\tests\Support\FakeZone;
use livehand\abtestcraft\tests\Support\PageRenders;
use livehand\abtestcraft\tests\Support\ReplicaBehind;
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
    use ReplicaBehind;

    private const HOST = 'www.example.com';

    /** Another site's third rule in the same zone */
    private const OTHER_HOST = 'shop.example.com';

    /** The install's other sites */
    private const OTHER_SITES = 'other.example.org';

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
            array_map(
                static fn(string $host) => Connection::end($host),
                [self::HOST, self::OTHER_HOST, self::OTHER_SITES],
            );
        };
        [$general->omitScriptNameInUrls, $general->addTrailingSlashesToUrls] = [true, false];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $theirs = $site->getBaseUrl(false);
            $this->restore[] = static fn() => $site->setBaseUrl($theirs);
            $site->setBaseUrl('https://' . ($site->primary ? self::HOST : self::OTHER_SITES) . '/');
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
        self::assertSame([], $this->ofMine(PageList::of(self::OTHER_SITES)));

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
        self::assertSame([true, false], array_map(
            static fn(array $pages) => NewVisitorRules::number(self::HOST, $pages)['enabled'],
            [['/'], []],
        ), 'One that’s off doesn’t count towards what a plan allows');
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

        // Neither host's list takes the other's away. (There are no tests there any more: its rule is off.)
        $this->asker()->connect(self::OTHER_HOST);
        self::assertSame([$first['id'], $third['id'], $others], $this->cloudflare->ids(Setup::REWRITE));
        self::assertSame([$first['id'], $third['id']], $this->cloudflare->active(Setup::REWRITE));
        self::assertContains($page, $this->inRule());
    }

    /** A read replica still has a test as it was before it was saved, and a site connected that no longer is */
    public function testWhereAReplicaIsAMomentBehind(): void
    {
        $page = $this->tested(['status' => Test::STATUS_COMPLETED]);
        self::assertSame([], $this->listed());
        $this->whileTheReplicaIsBehind(function () use ($page): void {
            Db::update('{{%abtestcraft_tests}}', ['status' => Test::STATUS_DRAFT], ['id' => $this->testIds]);

            self::assertSame(['example.com', null], $this->asker()->connect(self::HOST));

            self::assertSame([$page], $this->ofMine(Connection::pages(self::HOST)['paths'] ?? []));
            self::assertTrue(PageList::isCurrent(self::HOST));
            Connection::setProblem(self::HOST, 'No room.');
            self::assertSame('No room.', Connection::problem(self::HOST));
        });
        $this->whileTheReplicaIsBehind(function (): void {
            Connection::end(self::HOST);

            self::assertSame(['example.com', null], $this->asker()->removeRules(self::HOST));

            self::assertSame([], $this->cloudflare->ids(Setup::REWRITE));
        });
    }

    /**
     * A site for trying things out is often in the same zone as the live one. That one can be without any pages for new
     * visitors, as it asks them for consent first: those who come back need the others all the same.
     *
     * @dataProvider othersPages
     */
    public function testRemovingLeavesWhatAnotherInstallNeeds(array $pages): void
    {
        $this->tested();
        $this->asker()->connect(self::HOST);
        $theirs = NewVisitorRules::number(self::OTHER_HOST, $pages);
        $others = $this->cloudflare->add(Setup::REWRITE, $theirs);
        [$first] = $this->cloudflare->ids(Setup::REWRITE);
        Connection::end(self::HOST);

        self::assertSame(
            ['example.com (apart from those for shop.example.com)', null],
            $this->asker()->removeRules(self::HOST),
        );

        self::assertSame([$first, $others], $this->cloudflare->ids(Setup::REWRITE));
        self::assertCount(1, $this->cloudflare->ids(Setup::CACHE));
        self::assertCount(1, $this->cloudflare->ids(Setup::HEADERS));

        // ... and that one takes them all, and one that was changed by hand and doesn't say whose it is
        $this->cloudflare->add(Setup::REWRITE, ['expression' => 'true'] + $theirs);
        self::assertSame(['example.com', null], $this->asker()->removeRules(self::OTHER_HOST));
        foreach ([Setup::REWRITE, Setup::CACHE, Setup::HEADERS] as $phase) {
            self::assertSame([], $this->cloudflare->ids($phase));
        }
    }

    public static function othersPages(): array
    {
        return ['with a tested page' => [['/cart']], 'without any' => [[]]];
    }

    public function testTheListFollowsTheTestsAndIsOffAfterTheLast(): void
    {
        $one = $this->tested();
        $this->asker()->connect(self::HOST);
        $id = $this->thirdRule()['id'];
        self::assertSame([[], true], [$this->ofMine(PageList::missing(self::HOST)), PageList::isCurrent(self::HOST)]);

        $other = $this->tested(['status' => Test::STATUS_DRAFT]);
        self::assertSame([$other], $this->ofMine(PageList::missing(self::HOST)));
        self::assertFalse(PageList::isCurrent(self::HOST));
        $mine = array_map(ABTestCraft::getInstance()->tests->getTestById(...), $this->testIds);
        self::assertSame([false, true], array_map(PageList::lacks(...), $mine));
        $this->asker()->connect(self::HOST);
        self::assertSame([$one, $other], $this->ofMine($this->inRule()));
        self::assertSame($id, $this->thirdRule()['id'], 'Changed where it is');
        self::assertTrue(PageList::isCurrent(self::HOST));
        self::assertSame([false, false], array_map(PageList::lacks(...), $mine));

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

        // (This site can have tests of its own) Without any it's there, and does nothing until there's a page for it
        $settings = ABTestCraft::getInstance()->getSettings();
        $this->restore[] = static fn() => $settings->requireConsent = false;
        $settings->requireConsent = true;
        $this->asker()->connect(self::HOST);
        self::assertSame([$id, false], [$this->thirdRule()['id'], $this->thirdRule()['enabled']]);
        self::assertStringContainsString('off', $this->thirdRule()['description']);
        $settings->requireConsent = false;
        $another = $this->tested();
        $this->asker()->connect(self::HOST);
        self::assertSame([$id, true], [$this->thirdRule()['id'], $this->thirdRule()['enabled']]);
        self::assertSame([$another], $this->ofMine($this->inRule()));
    }

    /** One that's forgotten, on a site whose plugin was uninstalled, doesn't cost anything for good */
    public function testTheThirdRuleEndsUnlessItIsRenewed(): void
    {
        $page = $this->tested();
        $test = ABTestCraft::getInstance()->tests->getTestById($this->testIds[0]);
        $this->asker()->connect(self::HOST);
        $until = Connection::pages(self::HOST)['until'];
        $is = static fn() => [
            PageList::isCurrent(self::HOST), PageList::hasEnded(self::HOST), PageList::lacks($test),
            Check::isListed('https://' . self::HOST . $page),
        ];
        CloudflareClock::$later = 140 * 86400;
        self::assertSame([true, false, false, true], $is());

        CloudflareClock::$later = 152 * 86400;
        self::assertSame([false, false, false, true], $is());
        self::assertStringEndsWith('keeps them apart.', $this->said());

        // Nobody did: the page is no longer on it, and the reason is said wherever the site's state is
        CloudflareClock::$later = $until - time();
        $this->zone(['listedAfter' => 100]);
        self::assertSame([false, true, true, false], $is());
        self::assertSame([$page], $this->ofMine(PageList::missing(self::HOST)));
        self::assertStringEndsWith('New visitors get their first page from this server again: Cloudflare’s list of '
            . 'tested pages lasts six months, and they’re over. Connect again.', $this->said());
        $_ENV[Setup::TOKEN] = $_SERVER[Setup::TOKEN] = FakeCloudflare::TOKEN;
        self::assertStringEndsWith('keeps them apart.', $this->said(), 'That’s renewed by itself');
        unset($_ENV[Setup::TOKEN], $_SERVER[Setup::TOKEN]);
        $this->asker()->connect(self::HOST);
        $this->zone();

        self::assertSame([true, false, false, true], $is());
        self::assertStringEndsWith('keeps them apart.', $this->said());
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
        self::assertStringContainsString('allows 1 active URL Rewrite Rules', (string) $problem);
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

    /** One that has expired, say. Nobody looks into the log for that. */
    public function testATokenInTheEnvironmentThatDoesntWorkIsSaid(): void
    {
        $this->tested();
        $this->asker()->connect(self::HOST);
        $_ENV[Setup::TOKEN] = $_SERVER[Setup::TOKEN] = 'cfut_expired_0123456789abcdef';
        $other = $this->tested();
        $job = new CheckCloudflareJob(['address' => 'https://' . self::HOST . '/']);
        $host = static fn() => Status::forSettings()['hosts'][self::HOST];
        self::assertSame([], $host()['missing'], 'It’s about to be renewed');

        $job->execute(null);

        self::assertNotContains($other, $this->inRule());
        self::assertSame([$other], $this->ofMine($host()['missing']));
        $said = 'The list of tested pages at Cloudflare couldn’t be renewed with the token in the site’s environment.';
        self::assertStringContainsString("$said Cloudflare", $host()['text']);
        self::assertStringEndsWith($said, Status::ofHosts(false)[self::HOST]['text'], '“Get help” names no addresses');

        // The right one: it's done the next time, and that's that
        $_ENV[Setup::TOKEN] = $_SERVER[Setup::TOKEN] = FakeCloudflare::TOKEN;
        $job->execute(null);

        self::assertContains($other, $this->inRule());
        self::assertSame([], $host()['missing']);
        self::assertStringNotContainsString($said, $host()['text']);
        self::assertNull(Connection::problem(self::HOST));
    }

    public function testNothingIsRenewedOnceItsDisconnected(): void
    {
        $_ENV[Setup::TOKEN] = $_SERVER[Setup::TOKEN] = FakeCloudflare::TOKEN;
        $this->tested();
        $this->asker()->connect(self::HOST);
        Connection::end(self::HOST);
        $this->asker()->removeRules(self::HOST);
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
        self::assertCount(1, $this->cloudflare->active(Setup::REWRITE));
        self::assertNotNull(Connection::since(self::HOST));
        self::assertNull(Connection::pages(self::HOST));

        // It isn't put in again by itself, and the reason stays, also once the check finds no list there
        $_ENV[Setup::TOKEN] = $_SERVER[Setup::TOKEN] = FakeCloudflare::TOKEN;
        $this->zone(['listedAfter' => 100]);
        (new CheckCloudflareJob(['address' => 'https://' . self::HOST . '/']))->execute(null);
        self::assertCount(1, $this->cloudflare->active(Setup::REWRITE));
        $host = static fn(bool $isDetailed) => Status::ofHosts($isDetailed)[self::HOST];
        $said = 'keeps them apart. New visitors still get their first page from this server: the list of tested pages '
            . 'isn’t in Cloudflare.';
        self::assertStringEndsWith($said, $host(false)['text']);
        self::assertStringContainsString("$said What ads add to a page’s address doesn’t arrive here.", $host(true)['text']);
        self::assertTrue($host(true)['needsRules']);

        // Somebody has seen to it
        $this->zone();
        $this->asker()->connect(self::HOST);
        Setup::check(FakeCloudflare::TOKEN);
        self::assertContains($page, $this->inRule());
        self::assertStringEndsWith('keeps them apart.', $host(true)['text']);
        self::assertFalse($host(true)['needsRules']);
    }

    /** Someone waits for the check of one page. The others don't wait for their next visitor. */
    public function testEachTestedPageIsCheckedInTheBackground(): void
    {
        $running = [$this->tested(), $this->tested()];
        $paused = $this->tested(['status' => Test::STATUS_PAUSED]);
        $address = static fn(string $path) => 'https://' . self::HOST . $path;
        $others = array_values(array_diff(array_map($address, $running), [Setup::hosts()[self::HOST]]));
        $queued = function () use ($address, $running, $paused): array {
            $addresses = array_map(static fn(CheckCloudflareJob $job) => $job->address, $this->queued);
            $this->queued = [];

            return array_values(array_intersect(array_map($address, [...$running, $paused]), $addresses));
        };

        $this->zone(['mixes' => true]);
        Setup::check(isAnew: true);
        self::assertSame([], $queued(), 'Nothing works');

        $this->zone();
        Setup::check();
        self::assertSame($others, $queued());
        array_map(ABTestCraft::getInstance()->cloudflareCheck->run(...), $others);
        Setup::check();
        self::assertSame([], $queued(), 'They were checked');
        Setup::check(isAnew: true);
        self::assertSame($others, $queued());
    }

    /** Whoever puts a token in the environment has ABTestCraft look after the rules, whoever added them */
    public function testRulesAddedByHandAreCompletedWithATokenInTheEnvironment(): void
    {
        $page = $this->tested();
        $first = $this->cloudflare->add(Setup::REWRITE, Rules::rewrite());
        $this->cloudflare->add(Setup::CACHE, Rules::cache());
        Connection::begin(self::HOST);
        $job = new CheckCloudflareJob(['address' => 'https://' . self::HOST . '/']);
        $job->execute(null);
        self::assertSame([], $this->cloudflare->changes, 'Without one they’re its owner’s');

        $_ENV[Setup::TOKEN] = $_SERVER[Setup::TOKEN] = FakeCloudflare::TOKEN;
        $job->execute(null);

        self::assertSame([$first, $this->thirdRule()['id']], $this->cloudflare->ids(Setup::REWRITE));
        self::assertContains($page, $this->inRule());
        self::assertCount(1, $this->cloudflare->ids(Setup::CACHE));
        self::assertCount(1, $this->cloudflare->ids(Setup::HEADERS));
        self::assertTrue(PageList::isCurrent(self::HOST));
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

    /** What the settings page says about the host, once it's checked */
    private function said(): string
    {
        Setup::check();

        return Status::forSettings()['hosts'][self::HOST]['text'];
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
