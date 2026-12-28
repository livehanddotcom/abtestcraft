<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\TemplateEvent;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\Section;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\TestedPages;
use livehand\abtestcraft\helpers\VisitorRequest;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;

/**
 * Pages of a test's own, rendered in the tests' process as a visitor's request would
 */
trait PageRenders
{
    /** @var int[] */
    private array $testIds = [];

    /** @var int[] */
    private array $pageIds = [];

    private function deletePages(): void
    {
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
        TestedPages::forget();
    }

    private function childOf(Entry $page): Entry
    {
        $child = $this->makePage((int) $page->sectionId, (int) $page->typeId, (int) $page->siteId);
        $child->setParentId((int) $page->id);
        $this->assertTrue(Craft::$app->getElements()->saveElement($child));

        return $child;
    }

    /**
     * Runs $probe as a visitor's own site request for $page, with a response of its own
     *
     * @param array<string, string> $query
     */
    private function onSite(Entry $page, callable $probe, array $query = []): void
    {
        $app = Craft::$app;
        $urls = $app->getUrlManager();
        $previous = $urls->getMatchedElement();
        $request = $app->getRequest();
        $response = $app->getResponse();
        $templateCaches = $app->getComponents()['templateCaches'];
        $web = new class extends \craft\web\Request {
            public function getIsSiteRequest(): bool
            {
                return true;
            }

            public function getIsConsoleRequest(): bool
            {
                return false;
            }

            public function getIsCpRequest(): bool
            {
                return false;
            }

            public function getIsPost(): bool
            {
                return false;
            }
        };
        $web->cookieValidationKey = StringHelper::randomString(32);
        $web->setQueryParams($query);
        $web->setUrl('/decider');
        $web->setHostInfo('http://localhost');
        $web->getHeaders()->set('User-Agent', 'Mozilla/5.0');
        $app->set('request', $web);
        $app->set('response', new \craft\web\Response());
        $urls->setMatchedElement($page);
        try {
            $this->assertTrue(VisitorRequest::isOwn());
            $probe(ABTestCraft::getInstance());
        } finally {
            $urls->setMatchedElement($previous);
            $app->set('request', $request);
            $app->set('response', $response);
            $app->set('templateCaches', $templateCaches);
        }
    }

    private function pageEvent(Entry $page): TemplateEvent
    {
        return new TemplateEvent(['template' => 'x', 'variables' => ['entry' => $page], 'output' => '<main>page</main>']);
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
        $admin = User::find()->admin()->status(null)->one();
        if (!$admin) {
            $this->markTestSkipped('Needs an admin user');
        }
        $page = new Entry();
        $page->sectionId = $sectionId;
        $page->typeId = $typeId;
        $page->siteId = $siteId;
        $page->title = 'Decider page ' . StringHelper::randomString(6);
        $page->slug = 'decider-' . strtolower(StringHelper::randomString(8));
        $page->setAuthorIds([(int) $admin->id]);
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
