<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\behaviors\CustomFieldBehavior;
use craft\controllers\ElementsController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\DraftEvent;
use craft\events\ElementEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Addresses;
use craft\fields\Dropdown;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\Site;
use craft\services\Drafts;
use craft\services\Elements;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\OpenDraftForm;
use livehand\abtestcraft\helpers\UpdateTime;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\services\TestsService;
use livehand\abtestcraft\services\VariantRepairsService;
use yii\base\ActionEvent;
use yii\base\Controller;
use yii\base\Event;
use yii\base\InlineAction;
use yii\db\Expression;

/**
 * Pages with blocks, tests whose variant is a draft of such a page, and what editors do to them. All of it is deleted
 * after each test
 */
trait TestedPages
{
    /** @var int[] */
    private array $testIds = [];

    /** @var int[] Pages made for these tests (their drafts go with them) */
    private array $pageIds = [];

    private ?User $admin = null;

    /** @var \Closure[] What a test changed besides, put back after it */
    private array $undo = [];

    private bool $hasFormEvents = false;

    protected function _before(): void
    {
        $this->admin = User::find()->admin()->status(null)->one();
        if (!$this->admin) {
            $this->markTestSkipped('Needs an admin user');
        }
    }

    protected function _after(): void
    {
        foreach ($this->testIds as $id) {
            TestRecord::deleteAll(['id' => $id]);
        }
        foreach ($this->pageIds as $id) {
            foreach (Entry::find()->draftOf($id)->site('*')->status(null)->unique()->all() as $draft) {
                Craft::$app->getElements()->deleteElement($draft, true);
            }
            $page = Entry::find()->id($id)->site('*')->status(null)->one();
            if ($page) {
                Craft::$app->getElements()->deleteElement($page, true);
            }
            ABTestCraft::getInstance()->state->delete(TestsService::ONCE_TESTED_KEY . $id);
        }
        while ($this->undo) {
            array_pop($this->undo)();
        }
    }

    /** @return array<string, array{int}> For tests of what Craft does once for each language of a page */
    public static function languages(): array
    {
        return ['one language' => [1], 'two languages' => [2]];
    }

    /** With two, the pages this test makes from here on are on a second site too, and so is all that's in them */
    private function useLanguages(int $languages): void
    {
        if ($languages === 1) {
            return;
        }
        $sites = Craft::$app->getSites();
        $primary = $sites->getPrimarySite();
        $secondId = current(array_diff($sites->getAllSiteIds(), [$primary->id]));
        if (!$secondId) {
            // A single-site install (CI's, say): a temporary second site
            $made = new Site([
                'groupId' => $primary->groupId,
                'name' => 'Second site',
                'handle' => 'abtcSecond' . StringHelper::randomString(6),
                'language' => 'de',
                'hasUrls' => true,
                'baseUrl' => 'https://second-site.example.test/',
                'primary' => false,
            ]);
            $this->assertTrue($sites->saveSite($made), 'Second site: ' . json_encode($made->getErrors()));
            $this->undo[] = fn() => $sites->deleteSite($made);
            $secondId = $made->id;
        }
        // (Craft remembers that the install had one site, and then leaves the site out of its entry queries)
        Craft::$app->getIsMultiSite(true, true);
        // Craft asks the section which sites an entry is on. Changed in memory only
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $settings = $section->getSiteSettings();
            if (isset($settings[$primary->id]) && !isset($settings[$secondId])) {
                $second = clone $settings[$primary->id];
                [$second->id, $second->siteId] = [null, (int) $secondId];
                $section->setSiteSettings([...array_values($settings), $second]);
                $this->undo[] = fn() => $section->setSiteSettings(array_values($settings));
            }
        }
    }

    /**
     * A page that has one language gets another, as when its section does. Craft then saves it again, and its drafts
     *
     * @param \Closure(Entry): void|null $meanwhile What happens to the page in that language before the drafts get it
     * @return Entry The page in that language
     */
    private function addLanguage(Entry $page, ?\Closure $meanwhile = null): Entry
    {
        if ((new Query())->from(Table::ELEMENTS_SITES)->where(['elementId' => $page->id])->count() > 1) {
            $this->markTestSkipped('Needs a section that\'s on one site only');
        }
        $in = fn(mixed $siteId) => Entry::find()->siteId($siteId)->status(null);
        $this->useLanguages(2);
        $drafts = $in($page->siteId)->draftOf($page->id)->provisionalDrafts(null)->orderBy('elements.id')->all();
        $other = null;
        foreach ([$in($page->siteId)->id($page->id)->one(), ...$drafts] as $entry) {
            $entry->setScenario(Element::SCENARIO_ESSENTIALS);
            $entry->resaving = true;
            $isSaved = Craft::$app->getElements()->saveElement($entry, updateSearchIndex: false);
            $this->assertTrue($isSaved, json_encode($entry->getErrors()));
            if ($other === null) {
                $other = $in(['not', $page->siteId])->id($page->id)->one();
                if ($meanwhile !== null) {
                    RequestEnd::reach();
                    Clock::nextSecond();
                    $meanwhile($other);
                }
            }
        }
        RequestEnd::reach();
        Clock::nextSecond();

        return $in($other->siteId)->id($page->id)->one();
    }

    /**
     * A page with a group (X: Y1, Y2, Y3) and a block after it (K)
     *
     * @return array{page: Entry, matrix: string, inner: string, revision: Entry, group: \Closure, item: \Closure, blocks: \Closure}
     */
    private function pageWithAGroup(): array
    {
        [$page, $matrix] = $this->makeVersionedPage(true);
        [$groupType, $inner, $itemType] = $this->nestedMatrix($matrix);
        $item = fn(string $title) => ['type' => $itemType, 'enabled' => true, 'title' => $title, 'fields' => []];
        $group = fn(string $title, ?array $items) => ['type' => $groupType, 'enabled' => true, 'title' => $title, 'fields' => $items === null ? [] : [$inner => $items]];
        $blocks = function(Entry $owner) use ($matrix, $inner): array {
            $out = [];
            foreach ($owner->getFieldValue($matrix)->status(null)->all() as $b) {
                $out[$b->title] = array_map(fn(Entry $y) => $y->title, $b->getFieldValue($inner)->status(null)->all());
            }
            return $out;
        };
        Clock::nextSecond();
        $page->setFieldValue($matrix, ['sortOrder' => ['new1', 'new2'], 'entries' => [
            'new1' => $group('X', ['sortOrder' => ['new1', 'new2', 'new3'], 'entries' => ['new1' => $item('Y1'), 'new2' => $item('Y2'), 'new3' => $item('Y3')]]),
            'new2' => $group('K', null),
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();
        $this->makeBlocksOlder($page, compact('matrix', 'inner'));
        Clock::nextSecond();

        return compact('page', 'matrix', 'inner', 'revision', 'group', 'item', 'blocks');
    }

    /**
     * The same, and a running test on it
     *
     * @param \Closure(array<string, mixed>): void|null $before What happens to the page before there's a test
     * @return array{page: Entry, test: Test, matrix: string, inner: string, revision: Entry, group: \Closure, item: \Closure, blocks: \Closure}
     */
    private function testOnAPageWithAGroup(int $variants = 1, ?\Closure $before = null): array
    {
        ['page' => $page] = $on = $this->pageWithAGroup();
        if ($before !== null) {
            $before($on);
            RequestEnd::reach();
            Clock::nextSecond();
        }
        $test = $this->newTest($page);
        if ($variants === 2) {
            $test->setVariants([...$test->getVariants(), new \livehand\abtestcraft\models\Variant([
                'key' => 'variant2', 'sortOrder' => 1, 'createDraft' => true, 'trafficShare' => 33,
            ])]);
        }
        $test->status = Test::STATUS_RUNNING;
        $test->startedAt = new \DateTime('-1 day');
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
        $this->testIds[] = (int) $test->id;
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();

        return compact('page', 'test') + $on;
    }

    /**
     * A test whose variant has changed Y1 in the group X, and has its own copy of X
     *
     * @return array<string, mixed> See testOnAPageWithAGroup(). And `groupIn`: X on the page or in the variant
     */
    private function testWithItsOwnGroup(): array
    {
        $on = $this->testOnAPageWithAGroup();
        ['test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $groupIn = fn(Entry $owner): Entry => $this->blocksOf($owner, $matrix)[0];
        $ids = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($groupIn($on['page']), $inner));
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], [
            'X' => $group('X', ['sortOrder' => $ids, 'entries' => [$ids[0] => $item('Y1 (variant)')]]),
        ]);
        $this->assertNotSame((int) $groupIn($on['page'])->id, (int) $groupIn($test->getVariantEntry())->id);

        return $on + compact('groupIn');
    }

    /**
     * @param \Closure(array<string, mixed>): void|null $before See testOnAPageWithAGroup()
     * @return array<string, mixed> See testOnAPageWithAGroup()
     */
    private function testWithSlideouts(int $languages = 1, int $variants = 1, ?\Closure $before = null): array
    {
        if (!method_exists(ElementsController::class, 'actionSaveNestedElementForDerivative')) {
            $this->markTestSkipped('Craft 5.5 and later have this');
        }
        if (!$this->hasFormEvents) {
            $this->hasFormEvents = true;
            // (the plugin does this for requests of the control panel only)
            OpenDraftForm::registerEvents();
        }
        $this->useLanguages($languages);

        return $this->testOnAPageWithAGroup($variants, $before);
    }

    /**
     * For the rest of the test, as if the site is still to be updated from 1.11.0, and has had that for a day (it may
     * have been made a minute ago)
     */
    private function beforeTheUpdate(): void
    {
        $this->get110At('-1 day');
        [$state, $key] = [ABTestCraft::getInstance()->state, VariantRepairsService::REPAIRED_KEY];
        $value = $state->get($key);
        $state->delete($key);
        $this->undo[] = fn() => $value === null ? $state->delete($key) : $state->set($key, $value);
    }

    /** For the rest of the test, as if the site was updated to 1.11.1 at some time */
    private function updateAt(string $time): void
    {
        $date = (string) Db::prepareDateForDb(new \DateTime($time));
        ABTestCraft::getInstance()->state->set(VariantRepairsService::REPAIRED_KEY, $date);
    }

    /** For the rest of the test, as if the site got ABTestCraft 1.10.0 at some time */
    private function get110At(string $time): void
    {
        $row = ['track' => 'plugin:abtestcraft', 'name' => 'm261210_000001_orders_revenue_index'];
        $before = (new Query())->select(['applyTime'])->from('{{%migrations}}')->where($row)->scalar();
        $record = function (string $date) use ($row): void {
            Db::upsert('{{%migrations}}', $row + ['applyTime' => $date], ['applyTime' => $date]);
        };
        $record((string) Db::prepareDateForDb(new \DateTime($time)));
        $this->undo[] = fn() => $before === false ? Db::delete('{{%migrations}}', $row) : $record((string) $before);
    }

    /** Someone else who edits pages and variants */
    private function anotherAdmin(): User
    {
        $name = 'abtc' . StringHelper::randomString(8);
        $user = new User(['username' => $name, 'email' => "{$name}@example.test", 'admin' => true, 'active' => true]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($user), json_encode($user->getErrors()));
        $this->undo[] = fn() => Craft::$app->getElements()->deleteElement($user, true);

        return $user;
    }

    /**
     * For the rest of the test, there have to be blocks in a field. Changed in memory only
     *
     * @return \Closure What puts it back sooner
     */
    private function makeRequired(Entry $owner, string $field): \Closure
    {
        $layoutElement = $owner->getFieldLayout()->getFieldByHandle($field)->layoutElement;
        $isRequired = $layoutElement->required;
        $layoutElement->required = true;

        return $this->undo[] = function () use ($layoutElement, $isRequired): void {
            $layoutElement->required = $isRequired;
        };
    }

    /** For the rest of the test, a field's blocks are shown as they are, or as cards. Changed in memory only */
    private function showAs(string $newMode, string $handle): void
    {
        $field = Craft::$app->getFields()->getFieldByHandle($handle);
        $viewMode = $field->viewMode;
        $field->viewMode = $newMode;
        $this->undo[] = function () use ($field, $viewMode): void {
            $field->viewMode = $viewMode;
        };
    }

    /**
     * @param array<string, mixed> $on See testOnAPageWithAGroup()
     * @return string[] What an entry shows: its blocks, and with a dash those inside them, with their text if any
     */
    private function shown(Entry $owner, array $on): array
    {
        ['matrix' => $matrix, 'inner' => $inner] = $on;
        $text = $this->textField($inner, $this->nestedMatrix($matrix)[2]);
        $status = fn(Entry $block) => $block->enabled ? '' : ' (hidden)';
        $shown = [];
        foreach ($this->blocksOf($owner, $matrix) as $block) {
            $shown[] = $block->title . $status($block);
            foreach ($this->blocksOf($block, $inner) as $item) {
                $shown[] = "- {$item->title}" . rtrim(": {$item->getFieldValue($text)}", ': ') . $status($item);
            }
        }

        return $shown;
    }

    /**
     * @param array<string, mixed> $on See testOnAPageWithAGroup()
     * @return int[] The blocks shown() tells about
     */
    private function idsIn(Entry $owner, array $on): array
    {
        $ids = [];
        foreach ($this->blocksOf($owner, $on['matrix']) as $block) {
            $ids[] = (int) $block->id;
            array_push($ids, ...array_map(fn(Entry $item) => (int) $item->id, $this->blocksOf($block, $on['inner'])));
        }

        return $ids;
    }

    /**
     * As if an entry's blocks had been added an hour ago: nobody adds one, and changes it in a variant, in one minute
     *
     * @param array<string, mixed> $on See testOnAPageWithAGroup()
     */
    private function makeBlocksOlder(Entry $owner, array $on): void
    {
        $ids = $this->idsIn($owner, $on);
        $copies = (new Query())->select(['id'])->from('{{%elements}}')->where(['canonicalId' => $ids])->column();
        $date = Db::prepareDateForDb(new \DateTime('-1 hour'));
        // (hidden ones have none from Craft 5.10 on)
        $where = ['and', ['id' => [...$ids, ...$copies]], ['not', ['postDate' => null]]];
        Db::update('{{%entries}}', ['postDate' => $date], $where, updateTimestamp: false);
    }

    /** The variant changes Y1, so it has its own X and Y1. (Blocks it hasn't changed are the page's own.) */
    private function giveTheVariantItsOwnBlock(array $on): void
    {
        ['test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'blocks' => $blocks] = $on;
        $draft = $test->getVariantEntry();
        $x = $draft->getFieldValue($matrix)->status(null)->one();
        $ys = $x->getFieldValue($inner)->status(null)->all();
        $type = $ys[0]->getType()->handle;
        $draft->setFieldValue($matrix, ['sortOrder' => array_map(fn(Entry $b) => (string) $b->id, $draft->getFieldValue($matrix)->status(null)->all()), 'entries' => [
            (string) $x->id => ['type' => $x->getType()->handle, 'enabled' => true, 'fields' => [$inner => [
                'sortOrder' => array_map(fn(Entry $y) => (string) $y->id, $ys),
                'entries' => [(string) $ys[0]->id => ['type' => $type, 'enabled' => true, 'title' => 'Y1 (variant)', 'fields' => []]],
            ]]],
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
        $this->assertSame(['Y1 (variant)', 'Y2', 'Y3'], $blocks($test->getVariantEntry())['X']);
        Clock::nextSecond();
    }

    /** Save an entry's blocks: those of $keep (by title), with the changes in $changes (title => block data) */
    private function saveBlocks(Entry $entry, string $matrix, array $keep, array $changes = []): void
    {
        $ids = [];
        foreach ($entry->getFieldValue($matrix)->status(null)->all() as $block) {
            $ids[$block->title] = (string) $block->id;
        }
        $entries = [];
        foreach ($changes as $title => $data) {
            $entries[$ids[$title]] = $data;
        }
        $entry->setFieldValue($matrix, ['sortOrder' => array_map(fn($title) => $ids[$title], $keep), 'entries' => $entries]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
        Clock::nextSecond();
    }

    /** @return Entry[] An entry's blocks as they are in the database, every one (or its addresses) */
    private function blocksOf(Entry $owner, string $field): array
    {
        $owner = Entry::find()->id($owner->id)->siteId($owner->siteId)->status(null)
            ->drafts(null)->provisionalDrafts(null)->revisions(null)->one();

        return $owner->getFieldValue($field)->status(null)->all();
    }

    /** @return string[] */
    private function blockTitles(Entry $owner, string $field): array
    {
        return array_map(fn(ElementInterface $block) => (string) $block->title, $this->blocksOf($owner, $field));
    }

    /**
     * A request of the entry editor, up to where Craft reads what it's about. It hasn't checked by then whether anyone's
     * logged in
     *
     * @param array<string, int|string|null> $params
     * @param User|null $user Who it's from, or null for anyone who isn't logged in
     */
    private function startRequest(string $action, array $params, ?User $user): void
    {
        $session = Craft::$app->getUser();
        $before = $session->getIdentity();
        $session->setIdentity($user);
        Craft::$app->getRequest()->setBodyParams(array_filter($params));
        try {
            $event = new ActionEvent(new InlineAction($action, new ElementsController('elements', Craft::$app), ''));
            Event::trigger(ElementsController::class, Controller::EVENT_BEFORE_ACTION, $event);
        } finally {
            $session->setIdentity($before);
            Craft::$app->getRequest()->setBodyParams([]);
        }
    }

    /** @return int[] The places of an entry's blocks (not of a content block) */
    private function placesIn(Entry $owner): array
    {
        return array_map('intval', (new Query())
            ->select(['o.sortOrder'])
            ->from(['o' => '{{%elements_owners}}'])
            ->innerJoin(['n' => '{{%entries}}'], '[[n.id]] = [[o.elementId]]')
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[n.id]]')
            ->where(['o.ownerId' => $owner->id, 'e.dateDeleted' => null])
            ->orderBy(['o.sortOrder' => SORT_ASC])
            ->column());
    }

    /** What an editor changed in the entry form, saved */
    private function saveEditorsDraft(Entry $own): void
    {
        $own = Entry::find()->draftId($own->draftId)->provisionalDrafts()->siteId($own->siteId)->status(null)->one();
        Craft::$app->getDrafts()->applyDraft($own);
        RequestEnd::reach();
        Clock::nextSecond();
    }

    /** That a draft has changed its blocks, as the entry form records it when a card is saved or deleted */
    private function recordAsChanged(Entry $own, string $matrix): void
    {
        $field = $own->getFieldLayout()->getFieldByHandle($matrix);
        $now = ['dateUpdated' => Db::prepareDateForDb(new \DateTime())];
        Db::upsert('{{%changedfields}}', [
            'elementId' => $own->id,
            'siteId' => $own->siteId,
            'fieldId' => $field->id,
            'layoutElementUid' => $field->layoutElement->uid,
            'propagated' => false,
        ] + $now, $now, updateTimestamp: false);
    }

    /** What Craft 5.5 to 5.12.5 records when a block's draft moves into the editor's draft of the page */
    private function recordAsMoved(int $blockId, int $siteId, string $when = 'now'): void
    {
        Db::upsert('{{%changedattributes}}', [
            'elementId' => $blockId,
            'siteId' => $siteId,
            'attribute' => 'primaryOwnerId',
            'dateUpdated' => Db::prepareDateForDb(new \DateTime($when)),
            'propagated' => false,
        ], updateTimestamp: false);
    }

    /** The page, or its variant, with block $title added at the end of the Matrix field (or in group X's own) */
    private function addBlock(array $on, Entry $entry, string $title, bool $inX = false): void
    {
        ['matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $ids = fn(array $blocks) => array_map(fn(Entry $b) => (string) $b->id, $blocks);
        $all = $entry->getFieldValue($matrix)->status(null)->all();
        if ($inX) {
            $x = array_values(array_filter($all, fn(Entry $b) => str_starts_with((string) $b->title, 'X')))[0];
            $entry->setFieldValue($matrix, ['sortOrder' => $ids($all), 'entries' => [(string) $x->id => $group($x->title, [
                'sortOrder' => [...$ids($x->getFieldValue($inner)->status(null)->all()), 'new1'],
                'entries' => ['new1' => $item($title)],
            ])]]);
        } else {
            $entry->setFieldValue($matrix, ['sortOrder' => [...$ids($all), 'new1'], 'entries' => ['new1' => $group($title, null)]]);
        }
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
        Clock::nextSecond();
    }

    /**
     * The page's editor deletes K, and Y2 in the group X
     *
     * @param array<string, mixed> $on See pageWithAGroup()
     */
    private function deleteBlocks(array $on): void
    {
        ['page' => $page, 'matrix' => $matrix] = $on;
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        [, $y1, , $y3] = array_map('strval', $this->idsIn($page, $on));
        $kept = ['sortOrder' => [$y1, $y3], 'entries' => []];
        $this->saveBlocks($page, $matrix, ['X'], ['X' => $on['group']('X', $kept)]);
        RequestEnd::reach();
        $this->assertSame(['X', '- Y1', '- Y3'], $this->shown($page, $on));
    }

    /** The page gets back what it had in a revision */
    private function revertTo(Entry $revision): void
    {
        // (read again, or Craft goes by the blocks it has read already)
        $revision = Entry::find()->id($revision->id)->revisions()->siteId($revision->siteId)->status(null)->one();
        Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
        RequestEnd::reach();
        Clock::nextSecond();
    }

    private function publishWinner(Test $test, string $variant = Test::VARIANT_VARIANT): void
    {
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, $variant));
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        RequestEnd::reach();
    }

    /** The database's error when something else was saved at the same moment, and it let that go first */
    private static function conflict(): \yii\db\Exception
    {
        return new \yii\db\Exception(
            'SQLSTATE[HY000]: General error: 1020 The SQL being executed was: DELETE FROM `searchindex`',
            ['HY000', 1020, 'Record has changed since last read']
        );
    }

    /** @return bool|string What the plugin says then */
    private function publishDuringAConflict(Test $test): bool|string
    {
        $fail = fn() => throw self::conflict();
        Event::on(Drafts::class, Drafts::EVENT_BEFORE_APPLY_DRAFT, $fail);
        try {
            return ABTestCraft::getInstance()->variantDrafts->publish($test);
        } finally {
            Event::off(Drafts::class, Drafts::EVENT_BEFORE_APPLY_DRAFT, $fail);
        }
    }

    /** @param array<string, mixed> $attributes */
    private function saveAs(Entry $entry, array $attributes): void
    {
        Craft::configure($entry, $attributes);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
    }

    /**
     * Save a block inside a block by itself, as in a browser tab of its own. Before Craft 5.12, that didn't touch what
     * it's in
     *
     * @param array<string, mixed> $attributes
     */
    private function saveByItself(Entry $block, array $attributes): void
    {
        $dates = [];
        for ($owner = $block->getOwner(); $owner !== null; $owner = $owner->getOwner()) {
            $dates[(int) $owner->id] = $owner->dateUpdated;
        }
        $this->saveAs($block, $attributes);
        foreach ($dates as $id => $date) {
            Db::update('{{%elements}}', ['dateUpdated' => Db::prepareDateForDb($date)], ['id' => $id], [], false);
        }
        RequestEnd::reach();
    }

    /** Put a new block into another as a script can, without saving that */
    private function addByItself(Entry $owner, string $field, string $type, string $title): void
    {
        $block = new Entry([
            'siteId' => $owner->siteId,
            'fieldId' => $owner->getFieldLayout()->getFieldByHandle($field)->id,
            'typeId' => Craft::$app->getEntries()->getEntryTypeByHandle($type)->id,
        ]);
        $block->setPrimaryOwner($owner);
        $block->setOwner($owner);
        $this->saveByItself($block, ['title' => $title]);
    }

    private function makePage(?int $alsoOnSiteId = null): Entry
    {
        return $this->makePageIn($this->samplePage($alsoOnSiteId));
    }

    /**
     * A page in a section that keeps revisions, optionally of an entry type with a Matrix field (the CI site's
     * Articles; on other sites, the first that fits). Returns the page and the Matrix field's handle and block type.
     *
     * @return array{0: Entry, 1: string|null, 2: string|null}
     */
    private function makeVersionedPage(bool $withMatrix = false): array
    {
        $siteId = (int) Craft::$app->getSites()->getPrimarySite()->id;
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $settings = $section->getSiteSettings()[$siteId] ?? null;
            if (!$section->enableVersioning || $section->type === \craft\models\Section::TYPE_SINGLE || !$settings?->hasUrls) {
                continue;
            }
            foreach ($section->getEntryTypes() as $type) {
                if (!$type->hasTitleField) {
                    continue;
                }
                $matrix = null;
                $blockType = null;
                foreach ($type->getFieldLayout()->getCustomFields() as $field) {
                    if ($field instanceof \craft\fields\Matrix) {
                        foreach ($field->getEntryTypes() as $candidate) {
                            if ($candidate->hasTitleField) {
                                [$matrix, $blockType] = [$field->handle, $candidate->handle];
                                break 2;
                            }
                        }
                    }
                }
                if ($withMatrix && !$matrix) {
                    continue;
                }
                $sample = new Entry(['sectionId' => $section->id, 'typeId' => $type->id, 'siteId' => $siteId]);
                try {
                    return [$this->makePageIn($sample), $matrix, $blockType];
                } catch (\PHPUnit\Framework\AssertionFailedError) {
                    // (required fields: try the next one)
                }
            }
        }
        $this->markTestSkipped($withMatrix
            ? 'Needs a section with revisions and an entry type with a Matrix field'
            : 'Needs a section that keeps revisions');
    }

    /**
     * A block type of the Matrix field with a Matrix field of its own, and that field's block type (the CI site's
     * Group block)
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function nestedMatrix(string $matrix): array
    {
        $field = Craft::$app->getFields()->getFieldByHandle($matrix);
        foreach ($field instanceof \craft\fields\Matrix ? $field->getEntryTypes() : [] as $type) {
            foreach ($type->getFieldLayout()->getCustomFields() as $inner) {
                if ($inner instanceof \craft\fields\Matrix && $type->hasTitleField) {
                    foreach ($inner->getEntryTypes() as $itemType) {
                        if ($itemType->hasTitleField) {
                            return [$type->handle, $inner->handle, $itemType->handle];
                        }
                    }
                }
            }
        }
        $this->markTestSkipped('Needs a block type with a Matrix field of its own (the CI site\'s Group block)');
    }

    /**
     * @param array<string, mixed> $on See testOnAPageWithAGroup()
     * @return array{0: \craft\fields\Matrix, 1: string} The Matrix field in the blocks inside the group, and its block
     *     type (the CI site's Lines)
     */
    private function linesIn(array $on): array
    {
        $item = $this->blocksOf($this->blocksOf($on['page'], $on['matrix'])[0], $on['inner'])[0];
        foreach ($item->getFieldLayout()->getCustomFields() as $field) {
            foreach ($field instanceof \craft\fields\Matrix ? $field->getEntryTypes() : [] as $type) {
                if ($type->hasTitleField) {
                    return [Craft::$app->getFields()->getFieldById($field->id), $type->handle];
                }
            }
        }
        $this->markTestSkipped('Needs a third level of blocks (the CI site\'s Lines)');
    }

    /** A plain text field of the block type (the CI site's Summary) */
    private function textField(string $matrix, string $blockType): string
    {
        $field = Craft::$app->getFields()->getFieldByHandle($matrix);
        foreach ($field instanceof \craft\fields\Matrix ? $field->getEntryTypes() : [] as $type) {
            if ($type->handle !== $blockType) {
                continue;
            }
            foreach ($type->getFieldLayout()->getCustomFields() as $candidate) {
                if ($candidate instanceof \craft\fields\PlainText) {
                    return $candidate->handle;
                }
            }
        }
        $this->markTestSkipped('Needs a block type with a plain text field (the CI site\'s Summary)');
    }

    /** For the rest of the test, the block type's plain text field is a dropdown with the options "one" and "two" */
    private function useDropdown(string $matrix, string $blockType): string
    {
        $handle = $this->textField($matrix, $blockType);
        foreach (Craft::$app->getEntries()->getEntryTypeByHandle($blockType)->getFieldLayout()->getTabs() as $tab) {
            $elements = $dropdowns = $tab->getElements();
            foreach ($elements as $i => $element) {
                $field = $element instanceof CustomField ? $element->getField() : null;
                if ($field?->handle === $handle) {
                    $dropdowns[$i] = clone $element;
                    $dropdowns[$i]->setField(new Dropdown([
                        'id' => $field->id,
                        'uid' => $field->uid,
                        'name' => $field->name,
                        'handle' => $handle,
                        'options' => array_map(fn(string $o) => ['label' => $o, 'value' => $o, 'default' => false], ['one', 'two']),
                    ]));
                }
            }
            // In memory only
            $tab->setElements($dropdowns);
            $this->undo[] = fn() => $tab->setElements($elements);
        }

        return $handle;
    }

    /**
     * For the rest of the test, entries of these types have a field of this class too. In memory only: the database knows
     * it as another one, a plain text field (the CI site's Summary)
     *
     * @param EntryType[] $entryTypes
     * @param class-string<FieldInterface> $class
     * @param array<string, mixed> $settings
     */
    private function addField(array $entryTypes, string $class, array $settings = []): string
    {
        $isText = fn(FieldInterface $field) => $field instanceof \craft\fields\PlainText;
        $known = current(array_filter(Craft::$app->getFields()->getAllFields(), $isText));
        if (!$known) {
            $this->markTestSkipped('Needs a plain text field (the CI site\'s Summary)');
        }
        $handle = 'abtcField' . StringHelper::randomString(6);
        CustomFieldBehavior::$fieldHandles[$handle] = true;
        $this->undo[] = function () use ($handle): void {
            unset(CustomFieldBehavior::$fieldHandles[$handle]);
        };
        $field = new $class(['id' => $known->id, 'uid' => $known->uid, 'name' => $handle, 'handle' => $handle] + $settings);
        foreach ($entryTypes as $type) {
            $this->addToLayout($type, $field);
        }

        return $handle;
    }

    /** For the rest of the test, entries of a type have these fields too, after their others. In memory only */
    private function addToLayout(EntryType $type, FieldInterface ...$fields): void
    {
        $tab = $type->getFieldLayout()->getTabs()[0];
        $elements = $tab->getElements();
        $added = array_map(fn(FieldInterface $field) => new CustomField($field, ['uid' => StringHelper::UUID()]), $fields);
        $tab->setElements([...$elements, ...$added]);
        $this->undo[] = fn() => $tab->setElements($elements);
    }

    /** For the rest of the test, pages of a type have a field with addresses too, shown as cards */
    private function useAddresses(Entry $page): string
    {
        $fields = Craft::$app->getFields();
        $handle = 'abtcOffices' . StringHelper::randomString(6);
        // (not saved as Craft does it, so the site's project config stays as it is)
        $row = ['name' => 'Offices', 'handle' => $handle, 'context' => 'global', 'searchable' => false];
        $settings = json_encode(['viewMode' => Addresses::VIEW_MODE_CARDS]);
        Db::insert(Table::FIELDS, $row + ['type' => Addresses::class, 'settings' => $settings]);
        $fields->refreshFields();
        CustomFieldBehavior::$fieldHandles[$handle] = true;
        $field = $fields->getFieldByHandle($handle);
        $this->undo[] = function () use ($fields, $field): void {
            unset(CustomFieldBehavior::$fieldHandles[$field->handle]);
            Db::delete(Table::FIELDS, ['id' => $field->id]);
            $fields->refreshFields();
        };
        $this->addToLayout($page->getType(), $field);

        return $handle;
    }

    /** A rich text field that can have entries in it (CKEditor). For the rest of the test, blocks of a type have it */
    private function giveText(string $blockType): FieldInterface
    {
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            $types = is_a($field, 'craft\ckeditor\Field') ? array_values($field->getEntryTypes()) : [];
            if (!($types[0] ?? null)?->hasTitleField) {
                continue;
            }
            $type = Craft::$app->getEntries()->getEntryTypeByHandle($blockType);
            if ($type->getFieldLayout()->getFieldByHandle($field->handle) === null) {
                $this->addToLayout($type, $field);
            }

            return $field;
        }
        $this->markTestSkipped('Needs a CKEditor field with nested entries that have a title');
    }

    /**
     * For the rest of the test, a plugin saves each block again once Craft has saved it, and once Craft has applied its
     * slideout's draft. (Not such a draft itself: when Craft has just made one, it can't be saved yet)
     */
    private function saveBlocksAgain(): void
    {
        $isAgain = false;
        $saveAgain = function (ElementEvent|DraftEvent $event) use (&$isAgain): void {
            $block = $event instanceof DraftEvent ? $event->canonical : $event->element;
            $isBlock = $block instanceof Entry && $block->getPrimaryOwnerId() !== null;
            if (!$isAgain && $isBlock && !$block->getIsDraft() && !$block->getIsRevision()) {
                $isAgain = true;
                Craft::$app->getElements()->saveElement($block, false);
                $isAgain = false;
            }
        };
        $events = [Elements::class => Elements::EVENT_AFTER_SAVE_ELEMENT, Drafts::class => Drafts::EVENT_AFTER_APPLY_DRAFT];
        foreach ($events as $class => $event) {
            // (it comes before ABTestCraft, as plugins do that are loaded)
            Event::on($class, $event, $saveAgain, null, false);
            $this->undo[] = fn() => Event::off($class, $event, $saveAgain);
        }
    }

    /**
     * Before 5.8.16, Craft refuses to save a card or an entry in a text that's in a draft's own copy of a block. So a
     * variant has its own copy of the entries in a text once its block has been saved twice
     */
    private function needsSlideoutsInCopies(): void
    {
        if (version_compare(Craft::$app->getVersion(), '5.8.16', '<')) {
            $this->markTestSkipped('Craft refuses this in any draft before 5.8.16');
        }
    }

    /** A new entry for a block's text: what refers to it there */
    private function newInText(Entry $block, FieldInterface $field, string $title): string
    {
        $typeId = array_values($field->getEntryTypes())[0]->id;
        $entry = new Entry(['fieldId' => $field->id, 'typeId' => $typeId, 'siteId' => $block->siteId]);
        $entry->setPrimaryOwner($block);
        $entry->setOwner($block);
        $this->saveAs($entry, ['title' => $title]);

        return "<craft-entry data-entry-id=\"{$entry->id}\"></craft-entry>";
    }

    /** What a block's text shows: its words and, by title, the entries in it */
    private function textOf(Entry $block, FieldInterface $field): string
    {
        $value = $block->getFieldValue($field->handle);
        // (a deleted one still shows there, until Craft deletes it for good a month later)
        $entries = $value->getEntries()->trashed(false)->orderBy('title')->all();
        $words = strip_tags((string) strstr($value->getRawContent(), '</p>', true));

        return "{$words}: " . implode(', ', array_map(fn(Entry $entry) => (string) $entry->title, $entries));
    }

    /**
     * A test on a page whose group X has a text with two entries in it, C1 and C2
     *
     * @return array<string, mixed> See testOnAPageWithAGroup(). And `field`: the text's; `groupIn`: X, on the page or in
     *     a variant; `retitle`: changes its title in its slideout; `typeText`: changes its text there, and saves that
     *     unless it's to be left open; and `retitleEntry`: changes the title of an entry in the text, in its own slideout
     */
    private function testWithARichText(int $languages = 1, int $variants = 1): array
    {
        ['page' => $page, 'matrix' => $matrix] = $on = $this->testWithSlideouts($languages, $variants);
        $field = $this->giveText($this->nestedMatrix($matrix)[0]);
        $groupIn = fn(Entry $owner): Entry => $this->blocksOf($owner, $matrix)[0];
        foreach (Entry::find()->id($page->id)->siteId('*')->status(null)->all() as $page) {
            $x = $groupIn($page);
            // (each language has a text of its own, or they have one between them)
            if ((string) $x->getFieldValue($field->handle)?->getRawContent() === '') {
                $html = '<p>Text</p>' . $this->newInText($x, $field, 'C1') . $this->newInText($x, $field, 'C2');
                $this->saveAs($groupIn($page), ['fieldValues' => [$field->handle => $html]]);
            }
        }
        RequestEnd::reach();
        Clock::nextSecond();
        $typeText = function (Entry $owner, string $words, bool $withC2 = true, bool $isSaved = true) use ($field, $groupIn, $matrix): void {
            $x = $groupIn($owner);
            preg_match_all('#<craft-entry.*?</craft-entry>#s', $x->getFieldValue($field->handle)->getRawContent(), $tags);
            $html = "<p>{$words}</p>" . implode('', array_slice($tags[0], 0, $withC2 ? null : 1));
            $form = EntryForm::of($owner, $this->admin);
            $slideout = $form->open($matrix, (string) $x->title)->type(null, [$field->handle => $html]);
            if ($isSaved) {
                $slideout->save([$field->handle => $html]);
                $form->save();
            }
        };
        $retitle = function (Entry $owner, string $title) use ($groupIn, $matrix): void {
            $form = EntryForm::of($owner, $this->admin);
            $form->open($matrix, (string) $groupIn($owner)->title)->type($title)->save();
            $form->save();
        };
        $retitleEntry = function (Entry $owner, string $before, string $title) use ($field, $groupIn, $matrix): void {
            $form = EntryForm::of($owner, $this->admin);
            $slideout = $form->open($matrix, (string) $groupIn($owner)->title)->type(null);
            $entries = fn(): array => array_column(Entry::find()->ownerId($slideout->elementId)->fieldId($field->id)
                ->siteId($owner->siteId)->status(null)->all(), 'id', 'title');
            $id = $entries()[$before];
            $slideout->open($field->handle, $before)->type($title)->save();
            // (it can have another ID then, and Craft's editor puts that into the text)
            $draft = Entry::find()->id($slideout->elementId)->drafts(null)->provisionalDrafts(null)
                ->siteId($owner->siteId)->status(null)->one();
            $html = $draft->getFieldValue($field->handle)->getRawContent();
            $text = [$field->handle => str_replace("\"{$id}\"", "\"{$entries()[$title]}\"", $html)];
            $slideout->type(null, $text)->save($text);
            $form->save();
        };

        return $on + compact('field', 'groupIn', 'retitle', 'typeText', 'retitleEntry');
    }

    /**
     * The same, and the variant has a text of its own there, with its own copy of each entry. Up to 1.11.0, Craft made
     * those when X was changed in the variant for the second time (R44-O-16)
     *
     * @return array<string, mixed> See testWithARichText()
     */
    private function testWithItsOwnRichText(): array
    {
        ['test' => $test, 'field' => $field, 'groupIn' => $groupIn, 'typeText' => $typeText] = $on = $this->testWithARichText();
        $typeText($test->getVariantEntry(), 'Variant');
        $this->giveOwnEntries($groupIn($test->getVariantEntry()), $field);
        RequestEnd::reach();
        Clock::nextSecond();
        $this->assertSame('Variant: C1, C2', $this->textOf($groupIn($test->getVariantEntry()), $field));

        return $on;
    }

    /** A variant's own copy of a block gets its own copy of each entry in its text as well, unless it has that */
    private function giveOwnEntries(Entry $copy, FieldInterface $field): void
    {
        $html = $copy->getFieldValue($field->handle)->getRawContent();
        preg_match_all('/data-entry-id="(\d+)"/', $html, $ids);
        $copyIds = [];
        foreach ($ids[1] as $id) {
            $copyId = ABTestCraft::getInstance()->variantBlocks->giveCopy((int) $id, (int) $copy->id);
            if ($copyId !== null) {
                $copyIds[] = $copyId;
                $html = str_replace("\"{$id}\"", "\"{$copyId}\"", $html);
            }
        }
        $this->saveAs($copy, ['fieldValues' => [$field->handle => $html]]);
        // (all in one second, or Craft's merge takes the copies for changed)
        $isUnchanged = ['dateUpdated' => new Expression('[[dateCreated]]')];
        Db::update('{{%elements}}', $isUnchanged, ['id' => $copyIds], [], false);
    }

    /**
     * @param array<string, mixed> $on See testOnAPageWithAGroup()
     * @return array{0: string, 1: string} A content block of the group's, and a plain text field in it (the CI site's
     *     Note and Summary)
     */
    private function contentBlock(array $on): array
    {
        $group = $this->blocksOf($on['page'], $on['matrix'])[0];
        foreach ($group->getFieldLayout()->getCustomFields() as $field) {
            foreach ($field instanceof \craft\fields\ContentBlock ? $field->getFieldLayout()->getCustomFields() : [] as $inner) {
                if ($inner instanceof \craft\fields\PlainText) {
                    return [$field->handle, $inner->handle];
                }
            }
        }
        $this->markTestSkipped('Needs a group with a content block in it (Craft 5.8 and later, the CI site\'s Note)');
    }

    private function samplePage(?int $alsoOnSiteId): Entry
    {
        $sample = null;
        $query = Entry::find()->uri(':notempty:')->status(null)->limit(50);
        if ($alsoOnSiteId) {
            $query->siteId($alsoOnSiteId);
        }
        foreach ($query->all() as $entry) {
            $section = $entry->getSection();
            if ($section && $section->type !== \craft\models\Section::TYPE_SINGLE && $entry->getType()->hasTitleField) {
                $sample = $entry;
                break;
            }
        }
        if (!$sample) {
            $this->markTestSkipped('Needs a channel or structure entry type with a title field and URLs');
        }

        return $sample;
    }

    /**
     * A new page in the same section, entry type and site as $sample
     */
    private function makePageIn(Entry $sample): Entry
    {
        $page = new Entry();
        $page->sectionId = $sample->sectionId;
        $page->typeId = $sample->typeId;
        $page->siteId = $sample->siteId;
        $page->title = 'Variant drafts page ' . StringHelper::randomString(6);
        $page->slug = 'variant-drafts-' . strtolower(StringHelper::randomString(8));
        $page->setAuthorIds([(int) $this->admin->id]);
        $page->enabled = true;
        if (!Craft::$app->getElements()->saveElement($page)) {
            $this->fail('Couldn\'t save a page: ' . json_encode($page->getErrors()));
        }
        $this->pageIds[] = (int) $page->id;

        return Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
    }

    private function newTest(Entry $page): Test
    {
        $test = new Test();
        $test->siteId = (int) $page->siteId;
        $test->name = 'Same-page test ' . StringHelper::randomString(6);
        $test->handle = 'samePage' . StringHelper::randomString(8);
        $test->controlEntryId = (int) $page->id;
        $test->variantType = Test::VARIANT_TYPE_DRAFT;
        $test->createVariantDraft = true;
        $test->goalType = Goal::TYPE_PHONE;

        return $test;
    }

    /** @param Entry|null $draft A draft of the page that's to be the variant */
    private function createTest(Entry $page, string $status = Test::STATUS_DRAFT, ?Entry $draft = null): Test
    {
        $test = $this->newTest($page);
        if ($draft !== null) {
            $test->createVariantDraft = false;
            $test->getFirstVariant()->draftId = (int) $draft->draftId;
        }
        $test->status = $status;
        if ($status === Test::STATUS_RUNNING) {
            $test->startedAt = new \DateTime('-1 day');
        }
        if (!ABTestCraft::getInstance()->tests->saveTest($test)) {
            $this->fail('Couldn\'t save the test: ' . json_encode($test->getErrors()));
        }
        $this->testIds[] = (int) $test->id;

        return $test;
    }
}
