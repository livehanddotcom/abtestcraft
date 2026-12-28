<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\elements\Asset;
use craft\events\InvalidateElementCachesEvent;
use craft\helpers\FileHelper;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\readypages\CacheTags;
use livehand\abtestcraft\readypages\OtherCaches;
use livehand\abtestcraft\services\StateService;
use livehand\abtestcraft\tests\Support\ReadyVisits;
use yii\caching\ArrayCache;
use yii\caching\CacheInterface;
use yii\caching\FileCache;

/**
 * Tested pages kept ready (ReadyPagesService) on servers that don't share Craft's cache, and with commands that have
 * none or can't write to it: what changes there is seen here at once too
 */
final class ReadyPagesCachesIntegrationTest extends Unit
{
    use ReadyVisits;

    private function changeTable(): void
    {
        // (Not in a page view, which this would be taken for)
        $_SERVER['REQUEST_METHOD'] = 'POST';
        try {
            $sql = 'UPDATE ' . self::TABLE . " SET [[hours]] = 'second'";
            Craft::$app->getDb()->createCommand($sql)->execute();
        } finally {
            unset($_SERVER['REQUEST_METHOD']);
        }
    }

    /** @dataProvider changes */
    public function testAChangeOnAnotherServerIsSeenAtOnce(\Closure $change, string $before, string $after): void
    {
        $this->keepReady();
        $this->pages['draft'] = $this->variantDraft('Our variant');
        $test = $this->createTest(['trafficSplit' => 100, 'variantDraftId' => (int) $this->pages['draft']->draftId]);
        $this->showTable('first');
        $this->assertStringContainsString($before, $this->makeReady()['body']);
        $this->assertTrue(self::isReady($this->visit(1)));

        $this->elsewhere(fn() => $change->call($this, $test));
        foreach ([2, 3] as $who) {
            $response = $this->visit($who);
            $this->assertFalse(self::isReady($response));
            $this->assertStringContainsString($after, $response['body']);
        }
        $this->later(61);
        $this->visit(4);
        $ready = $this->visit(5);
        $this->assertTrue(self::isReady($ready));
        $this->assertStringContainsString($after, $ready['body']);
    }

    /** @return array<string, array{\Closure, string, string}> */
    public static function changes(): array
    {
        $title = static fn(string $title) => "<h1 id=\"page-title\">$title</h1>";
        $edit = function (): void {
            $this->pages['draft']->title = 'Edited';
            $this->assertTrue(Craft::$app->getElements()->saveElement($this->pages['draft']));
        };

        return [
            'an edit' => [$edit, $title('Our variant'), $title('Edited')],
            'an edit in a transaction' => [
                function () use ($edit): void {
                    $transaction = Craft::$app->getDb()->beginTransaction();
                    $edit->call($this);
                    $transaction->commit();
                },
                $title('Our variant'),
                $title('Edited'),
            ],
            "a table of the site's own" => [
                fn() => $this->changeTable(),
                '<p id="extra">first</p>',
                '<p id="extra">second</p>',
            ],
            "the test's goals" => [
                fn(Test $test) => ABTestCraft::getInstance()->goals->saveGoalsForTest($test, [
                    ['goalType' => Goal::TYPE_EMAIL, 'isEnabled' => true],
                ]),
                '"goals":{"phone"',
                '"goals":{"email"',
            ],
        ];
    }

    /**
     * Each of the other caches' pages would be made again
     */
    public function testWhatVisitorsDontSeeIsntTold(): void
    {
        $this->keepReady();
        $this->pages['draft'] = $this->variantDraft('Our variant');
        $this->createTest(['trafficSplit' => 100, 'variantDraftId' => (int) $this->pages['draft']->draftId]);
        $guide = $this->guidePage('Another page');
        $this->makeReady();

        $this->elsewhere(function () use ($guide): void {
            // An editor writes, and Craft saves what they have so far
            $writing = Craft::$app->getDrafts()->createDraft($guide, null, provisional: true);
            $writing->title = 'What they have so far';
            $this->assertTrue(Craft::$app->getElements()->saveElement($writing));
            Craft::$app->getRevisions()->createRevision($guide);
        });
        $hasEvent = property_exists(InvalidateElementCachesEvent::class, 'element');
        $this->assertSame($hasEvent, self::isReady($this->visit(1)), '(Before 5.2 Craft doesn\'t say which draft it is)');

        $this->elsewhere(fn() => $this->changeTitle((int) $guide->id, 'Now they saved it'));
        $this->assertFalse(self::isReady($this->visit(2)), 'It could be on the page');
    }

    /**
     * A command run by a user who mayn't change the files of the web server's
     */
    public function testAChangeTheCacheCantBeToldIsSeenAtOnce(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->showTable('first');
        $this->makeReady();
        $ours = Craft::$app->getCache();
        $readOnly = new class (['cachePath' => $ours->cachePath, 'keyPrefix' => $ours->keyPrefix]) extends FileCache {
            protected function setValue($key, $value, $duration)
            {
                return false;
            }
        };
        usleep(1_100_000);
        $changes = [
            'Edited' => fn() => $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited'),
            'second' => $this->changeTable(...),
        ];
        foreach ($changes as $new => $change) {
            $this->assertTrue(self::isReady($this->visit(1)));
            $this->elsewhere($change, $readOnly);
            $response = $this->visit(2);
            $this->assertFalse(self::isReady($response));
            $this->assertStringContainsString(">$new<", $response['body']);
            $this->visit(3);
            $this->later(61);
            $this->visit(4);
        }
    }

    /**
     * A page few people open has long run out in the cache when the next one comes, and is stored there once more.
     * (Before Yii 2.0.52, Craft's file cache can't read it in the same request: it's not a cache that keeps nothing.)
     */
    public function testAPageThatRanOutInTheCacheIsKeptAgain(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));

        $this->later(7200);
        $isPage = static fn(string $file) => str_contains((string) file_get_contents($file), '"isCompressed"');
        $files = array_filter(FileHelper::findFiles(Craft::$app->getCache()->cachePath), $isPage);
        $this->assertNotSame([], $files);
        array_map(static fn(string $file) => touch($file, time() - 10), $files);

        $this->assertFalse(self::isReady($this->visit(2)));
        $this->assertTrue(self::isReady($this->visit(3)));
        $new = ['DNT: 1'];
        $this->assertFalse(self::isReady($this->visit(4, headers: $new)), 'Nobody like them has been seen');
        $this->assertTrue(self::isReady($this->visit(5, headers: $new)), 'It still learns who else gets the page');
    }

    /** Whether a server's cache missed a change, as the next view of a ready page there would find out */
    private function hasMissedOne(CacheInterface $cache): bool
    {
        $this->elsewhere(static function () use ($cache, &$hasMissedOne, &$isDropped): void {
            $before = CacheTags::timeOf(OtherCaches::TAG);
            $hasMissedOne = OtherCaches::hasMissedOne($cache->get(OtherCaches::LAST_CHANGE));
            $isDropped = CacheTags::timeOf(OtherCaches::TAG) !== $before;
        }, $cache);
        $this->assertSame($hasMissedOne, $isDropped);

        return $hasMissedOne;
    }

    /**
     * One change is enough to drop its pages, once
     */
    public function testACacheNoticesWhatOnlyOthersWereTold(): void
    {
        $this->keepReady();
        $caches = ['a' => self::cacheWithPages(), 'b' => self::cacheWithPages(), 'none' => new ArrayCache()];
        array_map($this->hasMissedOne(...), array_slice($caches, 0, 2));
        $told = [
            ['a', ['b']],
            ['a', ['b']],
            ['b', ['a']],
            ['none', ['a', 'b']],
            ['none', ['a', 'b']],
            ['b', ['a']],
        ];
        foreach ($told as [$by, $missedBy]) {
            $this->elsewhere(static fn() => OtherCaches::tell(), $caches[$by]);
            foreach (['a', 'b'] as $name) {
                $isMissed = in_array($name, $missedBy, true);
                $this->assertSame($isMissed, $this->hasMissedOne($caches[$name]), "$by was told, not $name?");
                $this->assertFalse($this->hasMissedOne($caches[$name]));
            }
        }
        $this->elsewhere(static fn() => OtherCaches::tell(isToldHere: false), $caches['b']);
        $this->assertTrue($this->hasMissedOne($caches['a']));
        $this->assertTrue($this->hasMissedOne($caches['b']), 'It couldn\'t be told either');

        $this->elsewhere(fn() => $this->assertSame(
            gethostname() . ' (cli)',
            OtherCaches::lastMissed()['by'] ?? null,
        ), $caches['b']);
    }

    /**
     * Its own change isn't the only one it needs to know
     */
    public function testACacheThatWasToldStillNoticesWhatItMissedBefore(): void
    {
        $this->keepReady();
        [$a, $b] = [self::cacheWithPages(), self::cacheWithPages()];
        array_map($this->hasMissedOne(...), [$a, $b]);
        $this->elsewhere(static fn() => OtherCaches::tell(), $a);
        $this->elsewhere(function (): void {
            $before = CacheTags::timeOf(OtherCaches::TAG);
            OtherCaches::tell();
            $this->assertNotSame($before, CacheTags::timeOf(OtherCaches::TAG));
        }, $b);
        $this->assertFalse($this->hasMissedOne($b));
        $this->assertTrue($this->hasMissedOne($a));
    }

    /** The one before the last change: its name was in the database until then, and this cache knew it */
    public function testABackupThatsPutBackIsNoticed(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $title = fn(string $title) => $this->changeTitle((int) $this->pages['variant-page']->id, $title);
        $title('Before');
        $state = ABTestCraft::getInstance()->state;
        $backup = $state->get(OtherCaches::LAST_CHANGE);
        // (That's more than a moment ago)
        Craft::$app->getCache()->delete(OtherCaches::keyOfNew($backup));
        $title('After');
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));

        $state->set(OtherCaches::LAST_CHANGE, $backup);
        $this->assertFalse(self::isReady($this->visit(2)));
        $this->visit(3);
        $this->later(61);
        $this->visit(4);
        $this->assertTrue(self::isReady($this->visit(5)));
    }

    public function testChangesOnTwoServersAtTheSameTimeAreBothNoticed(): void
    {
        $this->keepReady();
        [$a, $b] = [self::cacheWithPages(), self::cacheWithPages()];
        array_map($this->hasMissedOne(...), [$a, $b]);
        // B's change gets its name just after A read the last one
        $this->meanwhile(fn() => $this->elsewhere(static fn() => OtherCaches::tell(), $b), function () use ($a): void {
            $this->elsewhere(function (): void {
                $before = CacheTags::timeOf(OtherCaches::TAG);
                OtherCaches::tell();
                $this->assertNotSame($before, CacheTags::timeOf(OtherCaches::TAG), 'B\'s change');
            }, $a);
        });
        $this->assertFalse($this->hasMissedOne($a));
        $this->assertTrue($this->hasMissedOne($b), 'A\'s change');
    }

    /**
     * ... and on one server nobody missed anything: two orders in a shop, or two processes of an import
     *
     * @dataProvider moments
     */
    public function testChangesOnOneServerAtTheSameTimeArentMissed(bool $isWhileLooking): void
    {
        $this->keepReady();
        $another = static fn() => OtherCaches::tell();
        $cache = new class () extends ArrayCache {
            public ?\Closure $beforeWriting = null;

            public function set($key, $value, $duration = null, $dependency = null)
            {
                if ($key === OtherCaches::LAST_CHANGE) {
                    [$do, $this->beforeWriting] = [$this->beforeWriting, null];
                    $do?->__invoke();
                }

                return parent::set($key, $value, $duration, $dependency);
            }
        };
        $cache->set(CacheTags::keys($cache, [OtherCaches::TAG])[0], microtime());
        $other = self::cacheWithPages();
        array_map($this->hasMissedOne(...), [$cache, $other]);

        $this->elsewhere(function () use ($cache, $another, $isWhileLooking): void {
            $before = CacheTags::timeOf(OtherCaches::TAG);
            if ($isWhileLooking) {
                $this->meanwhile($another, $another);
            } else {
                $cache->beforeWriting = $another;
                $another();
            }
            $this->assertSame($before, CacheTags::timeOf(OtherCaches::TAG), 'Its pages were dropped');
            $this->assertNull(OtherCaches::lastMissed());
            $last = ABTestCraft::getInstance()->state->get(OtherCaches::LAST_CHANGE);
            $this->assertSame([$last], $cache->get(OtherCaches::LAST_CHANGE));

            // Someone opens a page: what the cache knows is read first, and then the database
            $known = $cache->get(OtherCaches::LAST_CHANGE);
            $another();
            $this->assertFalse(OtherCaches::hasMissedOne($known));
        }, $cache);
        $this->assertTrue($this->hasMissedOne($other), 'Another server still did');
    }

    /** @return array<string, array{bool}> */
    public static function moments(): array
    {
        return ['as it looks what the last one was' => [true], 'as it writes down its own' => [false]];
    }

    /** Something else happens right after the last change's name was read once */
    private function meanwhile(\Closure $something, \Closure $do): void
    {
        $plugin = ABTestCraft::getInstance();
        $state = $plugin->state;
        $plugin->set('state', new class ($something) extends StateService {
            public function __construct(private ?\Closure $meanwhile)
            {
                parent::__construct();
            }

            public function get(string $key): ?string
            {
                $value = parent::get($key);
                [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
                $meanwhile?->__invoke();

                return $value;
            }
        });
        try {
            $do();
        } finally {
            $plugin->set('state', $state);
        }
    }

    /**
     * What changed is only said to this server's cache. Others only know that something did.
     */
    public function testWhatIsntOnThePageOnlyDropsItWhenItsOnAnotherServer(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $change = static fn() => Craft::$app->getElements()->invalidateCachesForElementType(Asset::class);
        $change();
        $this->assertTrue(self::isReady($this->visit(1)));

        $this->elsewhere($change);
        $this->assertFalse(self::isReady($this->visit(2)));
    }
}
