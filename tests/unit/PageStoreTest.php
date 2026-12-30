<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\readypages\Fingerprint;
use livehand\abtestcraft\readypages\KnownVersion;
use livehand\abtestcraft\readypages\OtherCaches;
use livehand\abtestcraft\readypages\PageStore;
use livehand\abtestcraft\readypages\Sources;
use livehand\abtestcraft\readypages\Visitor;
use yii\caching\ArrayCache;
use yii\caching\CacheInterface;
use yii\caching\FileCache;
use yii\caching\TagDependency;
use yii\helpers\FileHelper;
use yii\mutex\Mutex;

/**
 * Ready pages in a cache: given out only while everything they were made from is as it was.
 */
final class PageStoreTest extends Unit
{
    private const TRAITS = ['device' => 'Mac'];

    private ArrayCache $cache;

    /** @var string[] */
    private array $files = [];

    /** Whether something changed that only another server's cache was told of */
    private bool $hasMissedChange = false;

    protected function _before(): void
    {
        $this->cache = new ArrayCache();
    }

    protected function _after(): void
    {
        array_map('unlink', array_filter($this->files, 'is_file'));
    }

    private function store(?CacheInterface $cache = null, bool $isBusy = false): PageStore
    {
        $mutex = new class ($isBusy) extends Mutex {
            public $autoRelease = false;

            public function __construct(private readonly bool $isBusy)
            {
                parent::__construct();
            }

            protected function acquireLock($name, $timeout = 0)
            {
                return !$this->isBusy;
            }

            protected function releaseLock($name)
            {
                return true;
            }
        };

        return new PageStore($cache ?? $this->cache, $mutex, 'key', 'salt', fn() => $this->hasMissedChange);
    }

    private function file(string $content = 'a template'): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'abtc');
        file_put_contents($file, $content);

        return $this->files[] = $file;
    }

    /** Two visitors get a page: from then on it's there for others */
    private function share(
        PageStore $store,
        string $html = 'page',
        array $tags = ['element::1'],
        array $files = [],
        ?int $now = null,
        string $label = 'control',
    ): void {
        $now ??= time();
        TagDependency::invalidate($this->cache, array_values(array_filter(
            [OtherCaches::TAG, ...$tags],
            fn(string $tag) => $this->cache->get($this->cache->buildKey([TagDependency::class, $tag])) === false,
        )));
        foreach (['ann' => $now - 60, 'bob' => $now] as $by => $at) {
            $store->change($label, function (KnownVersion $known) use ($store, $html, $tags, $files, $by, $at, $now, $label): bool {
                $known->sources = Sources::of($this->cache, $tags, $files, microtime(true) + 1, $known->sources);
                $place = $known->seen->learn(new Fingerprint(md5($html)), new Visitor(self::TRAITS, [$by], 'network'), $at);
                if ($place !== null) {
                    $seen = $known->seen->keepUntil($place, $now + 1800, $now);
                    $this->assertTrue($store->keep($label, $place, ['html' => $html, 'values' => []], $seen, $now));
                }

                return true;
            });
        }
    }

    private function html(PageStore $store, ?int $now = null, string $label = 'control', array $traits = self::TRAITS): ?string
    {
        return $store->pageFor($label, new Visitor($traits, ['someone'], 'network'), $now ?? time())['html'] ?? null;
    }

    public function testAPageIsThereForVisitorsLikeThoseWhoGotIt(): void
    {
        $this->assertNull($this->html($this->store()));
        $this->share($this->store());

        $this->assertSame('page', $this->html($this->store()));
        $this->assertNull($this->html($this->store(), label: 'variant'), 'Only of its version');
        $this->assertNull($this->html($this->store(), traits: ['device' => 'iPhone']));
    }

    /**
     * A version some visitors get at once while another is made for them would look like the better one
     */
    public function testAVisitorHasAPageInEachVersionOrInNone(): void
    {
        $now = time();
        $isReady = fn(array $labels, array $traits = self::TRAITS, int $later = 0): bool => $this->store()
            ->isReadyInEach($labels, new Visitor($traits, ['someone'], 'network'), $now + $later);
        $this->share($this->store());
        $this->assertTrue($isReady(['control']));
        $this->assertFalse($isReady(['control', 'variant']));
        $this->assertFalse($isReady([]));

        $this->share($this->store(), 'another page', label: 'variant');
        $this->assertTrue($isReady(['control', 'variant']));
        $this->assertFalse($isReady(['control', 'variant', 'variant_b']));
        $this->assertFalse($isReady(['control', 'variant'], ['device' => 'iPhone']));
        // (The first time, it's kept for five minutes)
        $this->assertTrue($isReady(['control', 'variant'], later: 359), 'Due, and one visitor has it made again');
        $this->assertFalse($isReady(['control', 'variant'], later: 360), 'Nobody did');
    }

    /** One that a visitor has made just before a price ends shows that price: whoever comes next has it made again */
    public function testAPageThatsDueAgainASecondLaterIsTheNextVisitorsTurn(): void
    {
        $now = time();
        $this->share($this->store());
        $until = $now + 300;
        $this->assertNull($this->html($this->store(), $until), 'The first one has it made');
        $this->assertSame('page', $this->html($this->store(), $until), 'And nobody else');
        $this->store()->change('control', function (KnownVersion $known) use ($until): bool {
            $known->seen->keepUntil(0, $until + 1, $until);

            return true;
        });
        $this->assertSame('page', $this->html($this->store(), $until));
        $this->assertNull($this->html($this->store(), $until + 1));
        $this->assertSame('page', $this->html($this->store(), $until + 1));
    }

    public function testNoneIsWatchedWhileAnyVersionIsLeftAlone(): void
    {
        $now = time();
        $isWorthIt = fn(array $labels, array $traits = self::TRAITS): bool => $this->store()
            ->isWorthWatchingInEach($labels, new Visitor($traits, ['someone'], 'network'), $now);
        $this->assertTrue($isWorthIt(['control', 'variant']), 'Nothing is known yet');
        $this->share($this->store());
        $this->store()->change('variant', function (KnownVersion $known) use ($now): bool {
            $known->seen->pause('differs', $now);

            return true;
        });

        $this->assertTrue($isWorthIt(['control']));
        $this->assertFalse($isWorthIt(['control', 'variant']));
        $this->share($this->store(), label: 'variant');
        $this->assertFalse($isWorthIt(['control', 'variant']));

        // What's known already goes on being sent, and made again
        $this->store()->change('control', function (KnownVersion $known) use ($now): bool {
            $known->seen->pause('differs', $now);

            return true;
        });
        $this->assertTrue($isWorthIt(['control']));
        $this->assertFalse($isWorthIt(['control'], ['device' => 'iPhone']));
    }

    public function testALongPageComesBackAsItWas(): void
    {
        $html = str_repeat("<p>Ünïcode \0 and all</p>\n", 5000);
        $this->share($this->store(), $html);

        $this->assertSame($html, $this->html($this->store()));
        $this->assertLessThan(20_000, strlen($this->cache->get('key.control.0')['html']));
    }

    /**
     * What one visitor got, to tell what differs in the next one's page
     */
    public function testTheLastPageOfAVersionIsKept(): void
    {
        $this->assertNull($this->store()->lastPage('control'));
        $last = ['who' => 'hash', 'page' => str_repeat("<p>Ünïcode \0 and all</p>\n", 100)];
        $this->store()->keepLastPage('control', $last);
        $this->assertSame($last, $this->store()->lastPage('control'));
        $this->assertNull($this->store()->lastPage('variant'));
    }

    public function testAnEditDropsItAtOnce(): void
    {
        $this->share($this->store(), tags: ['element', 'element::1', 'element::2']);
        TagDependency::invalidate($this->cache, 'element::3');
        $this->assertSame('page', $this->html($this->store()), 'Something else');

        TagDependency::invalidate($this->cache, 'element::2');
        $this->assertNull($this->html($this->store()));
        $known = $this->store()->versions()['control'];
        $this->assertSame([], $known->seen->pages());
        $this->assertNull($known->sources);
    }

    /**
     * With a cache on each server, only the database says so
     */
    public function testAnEditOnAServerWithAnotherCacheDropsIt(): void
    {
        $this->share($this->store());
        $this->assertSame('page', $this->html($this->store()));

        $this->hasMissedChange = true;
        $this->assertNull($this->html($this->store()));
        $this->hasMissedChange = false;
        $this->assertNull($this->html($this->store()));
        $this->assertSame([], $this->store()->versions()['control']->seen->pages());
        $this->share($this->store());
        $this->assertSame('page', $this->html($this->store()));
    }

    public function testATagTheCacheLostCountsAsAnEdit(): void
    {
        $this->share($this->store(), tags: ['element::1', 'element::2']);
        $this->cache->delete($this->cache->buildKey([TagDependency::class, 'element::2']));
        $this->assertNull($this->html($this->store()));
    }

    /**
     * The page was being made from the old text while an editor saved the new one
     */
    public function testWhatChangedWhileAPageWasMadeIsNoticed(): void
    {
        $of = fn(float $since) => Sources::of($this->cache, ['element::1', 'element::2'], [], $since, null);
        TagDependency::invalidate($this->cache, [OtherCaches::TAG, 'element::1', 'element::2']);
        $this->assertNotNull($of(microtime(true) + 0.01));
        $this->assertNull($of(microtime(true) - 1), 'Changed since');

        $this->cache->flush();
        $this->assertNull($of(microtime(true) + 1), 'No telling when they last changed');
        $this->assertNotNull($of(microtime(true) + 1), 'From now on there is');
    }

    public function testAPageKnowsEverythingThatWasEverOnIt(): void
    {
        $since = microtime(true) + 1;
        TagDependency::invalidate($this->cache, [OtherCaches::TAG, 'element::1', 'element::2', 'element::3']);
        $sources = Sources::of($this->cache, ['element::1', 'element::2'], [], $since, null);
        $sources = Sources::of($this->cache, ['element::2', 'element::3'], [], $since, $sources);
        $this->assertCount(4, $sources->keys($this->cache));

        $read = fn(?Sources $sources) => $sources->isCurrent($this->cache->multiGet($sources->keys($this->cache)));
        $sources = Sources::fromArray(unserialize(serialize($sources->toArray())));
        $this->assertTrue($read($sources));
        TagDependency::invalidate($this->cache, 'element::1');
        $this->assertFalse($read($sources));
    }

    public function testANewTemplateDropsIt(): void
    {
        $template = $this->file();
        $this->share($this->store(), files: [$template, '/no/such/file']);
        $this->assertSame('page', $this->html($this->store()));

        // Copied again with the same content, as deploying does
        touch($template, time() + 60);
        $this->assertSame('page', $this->html($this->store()));

        file_put_contents($template, 'another one');
        $this->assertNull($this->html($this->store()));
    }

    /** Some tools that build servers give every file of every version the same time */
    public function testFilesWithAMadeUpTimeGoByWhatIsInThem(): void
    {
        $template = $this->file();
        file_put_contents($template, 'Save 10%');
        touch($template, 315532800);
        $this->share($this->store(), files: [$template]);
        $this->assertSame('page', $this->html($this->store()));

        file_put_contents($template, 'Save 20%');
        touch($template, 315532800);
        $this->assertNull($this->html($this->store()));
    }

    public function testAnotherServerLooksInTheFilesOnceThenAtTheirTimes(): void
    {
        $file = $this->file();
        $this->share($this->store(), files: [$file]);
        $state = $this->cache->get('key');
        $times = $state['control']['sources']['times'];
        $this->assertCount(1, $times);
        // Made on another server, with other times on its files
        $state['control']['sources']['times'] = ['those of the other server'];
        $this->cache->set('key', $state);

        $this->assertSame('page', $this->html($this->store()));
        $this->assertSame(
            ['those of the other server', ...$times],
            $this->cache->get('key')['control']['sources']['times'],
        );

        $state['control']['sources']['contents'] = 'other files';
        $this->cache->set('key', $state);
        $this->assertNull($this->html($this->store()), 'This server runs another version of the site');
    }

    public function testOneVisitorHasItMadeAgainWhileOthersGetTheOldOne(): void
    {
        $now = time();
        $this->share($this->store(), now: $now);
        $this->assertSame('page', $this->html($this->store(), $now + 299));

        $first = $this->store();
        $this->assertNull($this->html($first, $now + 300));
        $this->assertSame('page', $this->html($this->store(), $now + 301));
        $this->assertNull($this->html($this->store(), $now + 400), 'But not for long');

        $others = $this->store();
        $this->assertSame('page', $this->html($others, $now + 301));
        $others->endTurn();
        $this->assertSame('page', $this->html($this->store(), $now + 301), "It wasn't theirs");
        $first->endTurn();
        $this->assertNull($this->html($this->store(), $now + 301), 'Nothing new came of it: the next one has it made');
    }

    public function testAPageTheCacheDroppedIsStoredAgain(): void
    {
        $this->share($this->store());
        $this->cache->delete('key.control.0');
        $this->assertNull($this->html($this->store()));
        $this->share($this->store());
        $this->assertSame('page', $this->html($this->store()));
    }

    /** PHP remembers what it last knew of a file, and Yii before 2.0.52 leaves it at that */
    public function testAPageThatRanOutCanBeReadOnceItIsStoredAgain(): void
    {
        $cache = new class (['cachePath' => sys_get_temp_dir() . '/abtc-' . uniqid()]) extends FileCache {
            protected function setValue($key, $value, $duration)
            {
                $file = $this->getCacheFile($key);
                FileHelper::createDirectory(dirname($file));

                return (is_file($file) && fileowner($file) < 0) || (file_put_contents($file, $value) && touch($file, time() + $duration));
            }

            public function runOut(string $key): void
            {
                touch($this->getCacheFile($this->buildKey($key)), time() - 1);
            }
        };
        $keep = fn() => $this->store($cache)
            ->keep('control', 0, ['html' => 'page', 'values' => []], ['id' => 'x', 'until' => time() + 60], time());
        try {
            $this->assertTrue($keep());
            $cache->runOut('key.control.0');
            $this->assertTrue($keep());
        } finally {
            FileHelper::removeDirectory($cache->cachePath);
        }
    }

    public function testACacheThatCutsALongPageOffIsNoticed(): void
    {
        $cache = new class extends ArrayCache {
            protected function setValue($key, $value, $duration)
            {
                $value[0]['html'] = substr($value[0]['html'] ?? '', 0, 4);

                return parent::setValue($key, $value, $duration);
            }
        };
        $cache->serializer = false;
        $page = ['html' => 'a long page', 'values' => []];
        $this->assertFalse($this->store($cache)->keep('control', 0, $page, ['id' => 'x', 'until' => time() + 60], time()));
    }

    public function testNothingIsChangedWhileAnotherRequestDoes(): void
    {
        $this->store(isBusy: true)->change('control', function (): bool {
            $this->fail('Two at once would lose what one of them learned');
        });
        $this->store()->change('control', static fn(): bool => false);
        $this->assertFalse($this->cache->get('key'), 'Nothing new, nothing written');
        $this->store()->change('control', static fn(KnownVersion $known): bool => $known->noteRefused('cookie x'));
        $this->assertSame(['refused' => ['cookie x']], $this->store()->versions()['control']->notes);
    }
}
