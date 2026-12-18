<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\Section;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FormAnswer;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\services\VisitorFilterService;

/**
 * Phase 1 (docs/internal/edge-p1/DESIGN.md, section 9.2): VersionDecider's decide() writes nothing, whatever the
 * request; commit() writes the visitor's part and gives the final decision. In-process, with the request's answers
 * (prefetch, editor preview, excluded, Blitz's generator) set directly.
 */
class VersionDeciderIntegrationTest extends Unit
{
    /** @var int[] */
    private array $testIds = [];

    /** @var int[] */
    private array $pageIds = [];

    private ?User $admin = null;

    /** @var array<string, object> The plugin's services this test replaced */
    private array $replaced = [];

    private object $filter;

    private object $pageCache;

    protected function _before(): void
    {
        $this->admin = User::find()->admin()->status(null)->one();
        if (!$this->admin) {
            $this->markTestSkipped('Needs an admin user');
        }
        $this->filter = new class extends VisitorFilterService {
            public bool $prefetch = false;
            public ?string $preview = null;
            public bool $exclude = false;

            public function isPrefetchRequest(): bool
            {
                return $this->prefetch;
            }

            public function getEditorPreviewVariant(?Test $test = null): ?string
            {
                return $this->preview;
            }

            public function shouldExcludeRequest(): bool
            {
                return $this->exclude;
            }
        };
        $this->pageCache = new class extends PageCacheService {
            public bool $generator = false;

            public function isCacheGeneratorRequest(): bool
            {
                return $this->generator;
            }
        };
        $plugin = ABTestCraft::getInstance();
        foreach (['visitorFilter' => $this->filter, 'pageCache' => $this->pageCache] as $id => $service) {
            $this->replaced[$id] = $plugin->get($id);
            $plugin->set($id, $service);
        }
        $this->forgetCookies();
    }

    protected function _after(): void
    {
        $plugin = ABTestCraft::getInstance();
        $plugin->assignment->forgetUncountedVisitors();
        foreach ($this->replaced as $id => $service) {
            $plugin->set($id, $service);
        }
        foreach ($this->testIds as $id) {
            DailyStatsRecord::deleteAll(['testId' => $id]);
            VisitorRecord::deleteAll(['testId' => $id]);
            GoalRecord::deleteAll(['testId' => $id]);
            TestRecord::deleteAll(['id' => $id]);
        }
        foreach (array_reverse($this->pageIds) as $id) {
            $page = Entry::find()->id($id)->site('*')->status(null)->one();
            if ($page) {
                Craft::$app->getElements()->deleteElement($page, true);
            }
        }
        PageCacheService::forgetTestedPages();
        $this->forgetCookies();
    }

    /**
     * Every outcome of a running test's page, in the order they're checked; none of them writes anything
     */
    public function testDecidingWritesNothing(): void
    {
        [$page, $test] = $this->runningTest();
        $decider = ABTestCraft::getInstance()->decider;
        $written = fn() => [$_COOKIE, $this->rows($test)];
        $kind = function (string $why) use ($decider, $page, $written): string {
            $before = $written();
            $decision = $decider->decide($page);
            $this->assertSame($before, $written(), "{$why}: nothing written");
            $this->assertTrue($decision->excluded, "{$why}: kept out of shared caches");

            return $decision->kind;
        };

        // Each answer wins over the ones after it
        $this->pageCache->generator = $this->filter->prefetch = $this->filter->exclude = true;
        $this->filter->preview = Test::VARIANT_VARIANT;
        $this->assertSame(Decision::GENERATOR, $kind('Blitz\'s generator'));
        $this->pageCache->generator = false;
        $this->assertSame(Decision::REFUSED, $kind('A prefetch'));
        $this->filter->prefetch = false;
        $this->assertSame(Decision::EDITOR_PREVIEW, $kind('An editor\'s preview'));
        $this->filter->preview = null;
        $this->assertSame(Decision::EXCLUDED, $kind('A bot'));
        $this->filter->exclude = false;

        // Someone new, then someone in the test, answering a form: still nothing until commit()
        $_COOKIE[FormAnswer::COOKIE] = (string) $test->id;
        $this->assertSame(Decision::VISITOR, $kind('Someone new'));
        $new = $decider->decide($page);
        $this->assertFalse($new->mayJoin, 'Not on a form\'s answer');
        $this->assertTrue($new->isFormAnswer);
        $this->assertSame((string) $test->id, $_COOKIE[FormAnswer::COOKIE] ?? null, 'The form answer is still there');

        unset($_COOKIE[FormAnswer::COOKIE]);
        $joined = $decider->commit($decider->decide($page));
        $this->assertSame([Decision::IN_TEST, Test::VARIANT_VARIANT, true], [$joined->kind, $joined->version, $joined->counted]);
        $this->assertSame(Decision::VISITOR, $kind('Someone in the test'));
        $back = $decider->decide($page);
        $this->assertTrue($back->visitor?->hasRow);
        $this->assertSame(Test::VARIANT_VARIANT, $back->visitor?->rowVersion);
    }

    /**
     * What commit() turns a visitor into
     */
    public function testCommittingAVisitor(): void
    {
        [$page, $test] = $this->runningTest();
        $decider = ABTestCraft::getInstance()->decider;
        $cookie = "_abtestcraft_{$test->siteId}_{$test->handle}";

        // Someone new, on a form's answer: not joining, and the answer is used up
        $_COOKIE[FormAnswer::COOKIE] = (string) $test->id;
        $notJoining = $decider->commit($decider->decide($page));
        $this->assertSame([Decision::NOT_JOINING, null, false], [$notJoining->kind, $notJoining->version, $notJoining->counted]);
        $this->assertArrayNotHasKey(FormAnswer::COOKIE, $_COOKIE);
        $this->assertArrayNotHasKey($cookie, $_COOKIE);
        $this->assertSame(0, $this->rows($test));

        // Their next view: they join
        $joined = $decider->commit($decider->decide($page));
        $this->assertSame([Decision::IN_TEST, Test::VARIANT_VARIANT, true], [$joined->kind, $joined->version, $joined->counted]);
        $this->assertSame(1, $this->rows($test));
        $this->assertStringStartsWith('variant.', $_COOKIE[$cookie]);

        // Their version switched off: the original, uncounted, with their cookies kept
        Db::update('{{%abtestcraft_variants}}', ['disabledAt' => Db::prepareDateForDb(new DateTime())], ['testId' => $test->id]);
        ABTestCraft::getInstance()->variants->forget((int) $test->id);
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $off = $decider->commit($decider->decide($page));
        $this->assertSame([Decision::SWITCHED_OFF, null, false], [$off->kind, $off->version, $off->counted]);
        $this->assertStringStartsWith('variant.', $_COOKIE[$cookie]);
        $this->assertSame(1, $this->rows($test));
    }

    /**
     * Two requests of one new visitor decided at once (the page and a second tab): the second commit gets the
     * version the first one stored, whatever the split would have given it
     */
    public function testTheSecondOfTwoParallelCommitsGetsTheFirstsVersion(): void
    {
        [$page, $test] = $this->runningTest();
        $decider = ABTestCraft::getInstance()->decider;
        $_COOKIE['_abtestcraft_vid'] = StringHelper::UUID();
        $first = $decider->decide($page);
        $second = $decider->decide($page);
        $this->assertFalse($second->visitor?->hasRow);

        $this->assertSame(Test::VARIANT_VARIANT, $decider->commit($first)->version);
        // The split now sends everyone new to the original
        Db::update('{{%abtestcraft_variants}}', ['trafficShare' => 0], ['testId' => $test->id]);
        ABTestCraft::getInstance()->variants->forget((int) $test->id);
        $late = $second->with(['test' => ABTestCraft::getInstance()->tests->getTestById((int) $test->id)]);

        $this->assertSame(Test::VARIANT_VARIANT, $decider->commit($late)->version);
        $this->assertSame(1, $this->rows($test));
    }

    /**
     * An ended test's winner shown to everyone: the winner, and the page can be cached
     */
    public function testAWinnerShownToEveryone(): void
    {
        [$page, $test] = $this->runningTest();
        $tests = ABTestCraft::getInstance()->tests;
        $this->assertTrue($tests->completeTest($tests->getTestById((int) $test->id), Test::VARIANT_VARIANT, true));
        $decider = ABTestCraft::getInstance()->decider;

        $decision = $decider->decide($page);
        $this->assertSame([Decision::WINNER, Test::VARIANT_VARIANT, false, false], [$decision->kind, $decision->version, $decision->excluded, $decision->counted]);
        $this->assertSame($decision, $decider->commit($decision), 'Nothing to commit');

        $this->filter->preview = Test::VARIANT_CONTROL;
        $this->assertSame(Decision::EDITOR_ORIGINAL, $decider->decide($page)->kind);
    }

    /**
     * @return array{0: Entry, 1: Test} A running test that sends everyone new to its variant
     */
    private function runningTest(): array
    {
        $site = Craft::$app->getSites()->getPrimarySite();
        $found = null;
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $siteSettings = $section->getSiteSettings()[$site->id] ?? null;
            if ($section->type !== Section::TYPE_STRUCTURE || !$siteSettings?->hasUrls) {
                continue;
            }
            foreach ($section->getEntryTypes() as $type) {
                if ($type->hasTitleField) {
                    $found = [$section, $type];
                    break 2;
                }
            }
        }
        if (!$found) {
            $this->markTestSkipped('Needs a structure section with URLs and an entry type with a title field');
        }
        [$section, $type] = $found;
        $page = $this->makePage((int) $section->id, (int) $type->id, (int) $site->id);
        $variant = $this->makePage((int) $section->id, (int) $type->id, (int) $site->id);

        $test = new Test();
        $test->siteId = (int) $page->siteId;
        $test->name = 'Decider test ' . StringHelper::randomString(6);
        $test->handle = 'decider' . StringHelper::randomString(8);
        $test->controlEntryId = (int) $page->id;
        $test->variantType = Test::VARIANT_TYPE_ENTRY;
        $test->getFirstVariant()->entryId = (int) $variant->id;
        $test->goalType = Goal::TYPE_PHONE;
        $tests = ABTestCraft::getInstance()->tests;
        if (!$tests->saveTest($test)) {
            $this->fail('Couldn\'t save the test: ' . json_encode($test->getErrors()));
        }
        $this->testIds[] = (int) $test->id;
        $goal = new GoalRecord();
        $goal->testId = $test->id;
        $goal->goalType = Goal::TYPE_PHONE;
        $goal->isEnabled = true;
        $goal->save(false);
        $this->assertTrue($tests->startTest($test));
        Db::update('{{%abtestcraft_variants}}', ['trafficShare' => 100], ['testId' => $test->id]);
        ABTestCraft::getInstance()->variants->forget((int) $test->id);

        return [$page, $tests->getTestById((int) $test->id)];
    }

    private function makePage(int $sectionId, int $typeId, int $siteId): Entry
    {
        $page = new Entry();
        $page->sectionId = $sectionId;
        $page->typeId = $typeId;
        $page->siteId = $siteId;
        $page->title = 'Decider page ' . StringHelper::randomString(6);
        $page->slug = 'decider-' . strtolower(StringHelper::randomString(8));
        $page->setAuthorIds([(int) $this->admin->id]);
        $page->enabled = true;
        if (!Craft::$app->getElements()->saveElement($page)) {
            $this->fail('Couldn\'t save a page: ' . json_encode($page->getErrors()));
        }
        $this->pageIds[] = (int) $page->id;

        return Entry::find()->id($page->id)->siteId($siteId)->status(null)->one();
    }

    private function rows(Test $test): int
    {
        return (int) VisitorRecord::find()->where(['testId' => $test->id])->count();
    }

    private function forgetCookies(): void
    {
        foreach (array_keys($_COOKIE) as $name) {
            if (str_starts_with((string) $name, '_abtestcraft_')) {
                unset($_COOKIE[$name]);
            }
        }
    }
}
