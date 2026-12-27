<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\events\ElementEvent;
use craft\helpers\Db;
use craft\models\Structure;
use craft\services\Elements;
use craft\services\Structures;
use livehand\abtestcraft\tests\Support\Clock;
use livehand\abtestcraft\tests\Support\NeoBlock;
use livehand\abtestcraft\tests\Support\RequestEnd;
use livehand\abtestcraft\tests\Support\TestedPages;
use yii\base\Event;

/**
 * Pages with a field of Neo's, another plugin. The test sites don't have it: these tests make its two tables, and do
 * what it does (5.5.16) when Craft merges a page into a draft
 *
 * @group variant-drafts
 */
class NeoBlocksIntegrationTest extends Unit
{
    use TestedPages;

    /** The variant's structure: Neo has one for each owner of blocks */
    private int $structureId = 0;

    /**
     * R45-S1-3: the variant's editor had removed A, and it was corrected on the page. Neo gave the variant a copy of
     * it, and publishing did too: the page had it again. And R45-S2-1: corrected on the page, a block that the variant
     * had changed was the variant's first one from then on
     */
    public function testAVariantKeepsItsNeoBlocksInTheirOrder(): void
    {
        ['page' => $page, 'draft' => $draft, 'a' => $a, 'fieldId' => $fieldId] = $this->testWithoutA();
        [$b, $c, $d, $e] = array_map(fn(string $title) => $this->block($title, $fieldId), ['B', 'C', 'D', 'E']);
        $own = $this->block('Own', $fieldId);
        [$ownB, $ownE] = [$this->block('B (variant)', $fieldId, $b), $this->block('E (variant)', $fieldId, $e)];
        $this->place($draft, [[$own, 1], [$ownB, 1], [$c, 2], [$d, 1], [$ownE, 2]]);
        $this->assertSame(['Own', 'B (variant)', '- C', 'D', '- E (variant)'], $this->placed($draft));

        Clock::nextSecond();
        [$new, $last] = [$this->block('New in B', $fieldId), $this->block('Last', $fieldId)];
        $copies = [];
        $this->whenMerged($draft, function (Structures $structures) use ($a, $c, $d, $ownB, $ownE, $new, $last, $fieldId, &$copies): void {
            $copyOfA = $this->block('A', $fieldId, $a);
            $structures->prependToRoot($this->structureId, $copyOfA, Structures::MODE_INSERT);
            foreach ([$ownB, $ownE] as $changed) {
                $structures->moveBefore($this->structureId, $changed, $copyOfA, Structures::MODE_AUTO);
            }
            if ($copies === []) {
                $copies = [$this->block('New in B', $fieldId, $new), $this->block('Last', $fieldId, $last)];
                $structures->moveAfter($this->structureId, $copies[0], $c, Structures::MODE_INSERT);
                $structures->moveAfter($this->structureId, $copies[1], $d, Structures::MODE_INSERT);
            }
        });
        $expected = ['Own', 'B (variant)', '- C', '- New in B', 'D', '- E (variant)', 'Last'];
        foreach (['corrected', 'corrected again'] as $title) {
            $this->saveAs($page, ['title' => $title]);
            RequestEnd::reach();
            $this->assertSame($expected, $this->placed($draft));
            $this->assertSame($expected, $this->placed($draft, true));
        }
    }

    /**
     * R45-S2-1, if the same save of the page also removed a block. What the variant had changed in that stays, and
     * moves up
     */
    public function testAVariantKeepsTheOrderOfItsNeoBlocksWhenThePageLosesOne(): void
    {
        ['page' => $page, 'draft' => $draft, 'fieldId' => $fieldId] = $this->testWithoutA();
        [$b, $group, $c, $d] = array_map(fn(string $title) => $this->block($title, $fieldId), ['B', 'Group', 'C', 'D']);
        [$ownB, $ownC] = [$this->block('B (variant)', $fieldId, $b), $this->block('C (variant)', $fieldId, $c)];
        $this->place($draft, [[$d, 1], [$group, 1], [$ownC, 2], [$ownB, 1]]);
        $this->assertSame(['D', 'Group', '- C (variant)', 'B (variant)'], $this->placed($draft));
        $this->whenMerged($draft, function (Structures $structures) use ($group, $d, $ownB): void {
            Craft::$app->getElements()->deleteElement($group);
            $structures->moveBefore($this->structureId, $ownB, $d, Structures::MODE_AUTO);
        });
        $this->saveAs($page, ['title' => 'corrected']);
        RequestEnd::reach();
        $this->assertSame(['D', 'C (variant)', 'B (variant)'], $this->placed($draft));
        $this->assertSame(['D', 'C (variant)', 'B (variant)'], $this->placed($draft, true));
    }

    /**
     * R45-S1-3, for a variant without any: Neo has no place that they could be put back to then
     */
    public function testAVariantWithoutNeoBlocksStaysWithoutThem(): void
    {
        ['page' => $page, 'draft' => $draft, 'a' => $a, 'fieldId' => $fieldId] = $this->testWithoutA();
        $this->place($draft, []);
        $this->whenMerged($draft, function (Structures $structures) use ($a, $fieldId): void {
            $structures->prependToRoot($this->structureId, $this->block('A', $fieldId, $a), Structures::MODE_INSERT);
        });
        $this->saveAs($page, ['title' => 'corrected']);
        RequestEnd::reach();
        $this->assertSame([], $this->placed($draft));
    }

    /**
     * What Neo brings stays, unless the variant's editor removed it. A was gone from the page, and is back: by a
     * revert, or as someone saved a form that they had opened before. The variant still has a place for it then, or
     * its own copy was deleted with it. Or that editor changed another field only
     */
    public function testANeoBlockThatsBackOnThePageIsInTheVariantOnce(): void
    {
        $cases = [
            'reverted' => ['A', 'Own'],
            'reverted, it had its own' => ['A', 'Own'],
            'reverted, its editor removed it' => ['Own'],
            'saved again' => ['A', 'Own'],
            'corrected, its editor removed its own' => ['Own'],
            'another field' => ['A', 'Own'],
        ];
        foreach ($cases as $case => $expected) {
            ['page' => $page, 'draft' => $draft, 'a' => $a, 'fieldId' => $fieldId, 'revision' => $revision] = $this->testWithoutA($case === 'another field');
            $own = $this->block('Own', $fieldId);
            $this->place($draft, [[$own, 1]]);
            if (in_array($case, ['reverted', 'saved again'], true)) {
                Db::insert(Table::ELEMENTS_OWNERS, ['elementId' => $a->id, 'ownerId' => $draft->id, 'sortOrder' => 1]);
            } elseif (str_ends_with($case, 'its own')) {
                $copy = $this->block('A', $fieldId, $a);
                Db::insert(Table::ELEMENTS_OWNERS, ['elementId' => $copy->id, 'ownerId' => $draft->id, 'sortOrder' => 1]);
                Craft::$app->getElements()->deleteElement($copy);
            }
            $isDone = false;
            $this->whenMerged($draft, function (Structures $structures) use ($a, $fieldId, &$isDone): void {
                if (!$isDone) {
                    $structures->prependToRoot($this->structureId, $this->block('A', $fieldId, $a), Structures::MODE_INSERT);
                    $isDone = true;
                }
            });
            str_starts_with($case, 'reverted') ? $this->revertTo($revision) : $this->saveAs($page, ['title' => 'corrected']);
            RequestEnd::reach();
            $this->assertTrue($isDone);
            $this->assertSame($expected, $this->placed($draft), $case);
            $this->assertFalse($this->isIn($draft, $a), $case);
        }
    }

    /**
     * A running test on a page that has had a block A since before the test. The variant doesn't have it
     *
     * @param bool $inAnotherField Whether A is in another field than the one that the variant's editor changed
     * @return array{page: Entry, draft: Entry, a: NeoBlock, fieldId: int, revision: Entry}
     */
    private function testWithoutA(bool $inAnotherField = false): array
    {
        $this->useNeo();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'revision' => $revision] = $this->testOnAPageWithAGroup();
        // (any field that's recorded as changed in the variant will do)
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['K']);
        $fieldId = (int) Craft::$app->getFields()->getFieldByHandle($inAnotherField ? $inner : $matrix)->id;
        $a = $this->block('A', $fieldId);
        Db::update(Table::ELEMENTS, ['dateCreated' => Db::prepareDateForDb(new \DateTime('-1 hour'))], ['id' => $a->id], updateTimestamp: false);

        return ['page' => $page, 'draft' => $test->getVariantEntry(), 'a' => $a, 'fieldId' => $fieldId, 'revision' => $revision];
    }

    /** As if Neo was installed, until the end of the test: what the plugin reads of it */
    private function useNeo(): void
    {
        $plugins = Craft::$app->getPlugins();
        if ($plugins->isPluginEnabled('neo')) {
            return;
        }
        $db = Craft::$app->getDb();
        // (temporary ones: others would end the test's transaction on MySQL)
        $db->createCommand('CREATE TEMPORARY TABLE {{%neoblocks}} ([[id]] int, [[fieldId]] int)')->execute();
        $db->createCommand('CREATE TEMPORARY TABLE {{%neoblockstructures}} ([[structureId]] int, [[ownerId]] int)')->execute();
        $property = new \ReflectionProperty($plugins, '_storedPluginInfo');
        $info = $property->getValue($plugins);
        $property->setValue($plugins, ['neo' => ['enabled' => true]] + $info);
        $this->undo[] = function () use ($plugins, $property, $info, $db): void {
            $property->setValue($plugins, $info);
            foreach (['neoblocks', 'neoblockstructures'] as $table) {
                $db->createCommand('DROP ' . ($db->getIsMysql() ? 'TEMPORARY ' : '') . "TABLE {{%$table}}")->execute();
            }
        };
    }

    private function block(string $title, int $fieldId, ?NeoBlock $copyOf = null): NeoBlock
    {
        $block = new NeoBlock();
        $block->title = $title;
        if ($copyOf !== null) {
            $block->setCanonicalId($copyOf->id);
        }
        $this->assertTrue(Craft::$app->getElements()->saveElement($block), json_encode($block->getErrors()));
        Craft::$app->getDb()->createCommand('INSERT INTO {{%neoblocks}} VALUES (:id, :fieldId)', ['id' => $block->id, 'fieldId' => $fieldId])->execute();
        $this->undo[] = fn() => Craft::$app->getElements()->deleteElementById((int) $block->id, hardDelete: true);

        return $block;
    }

    /**
     * Give the variant its blocks
     *
     * @param array{NeoBlock, int}[] $blocks With their levels
     */
    private function place(Entry $draft, array $blocks): void
    {
        $structures = Craft::$app->getStructures();
        $structure = new Structure();
        $this->assertTrue($structures->saveStructure($structure));
        $this->structureId = (int) $structure->id;
        $this->undo[] = fn() => $structures->deleteStructureById((int) $structure->id);
        Craft::$app->getDb()->createCommand('INSERT INTO {{%neoblockstructures}} VALUES (:id, :ownerId)', ['id' => $structure->id, 'ownerId' => $draft->id])->execute();
        $parent = null;
        foreach ($blocks as $i => [$block, $level]) {
            if ($level === 1) {
                $structures->appendToRoot($this->structureId, $block, Structures::MODE_INSERT);
                $parent = $block;
            } else {
                $structures->append($this->structureId, $block, $parent, Structures::MODE_INSERT);
            }
            Db::insert(Table::ELEMENTS_OWNERS, ['elementId' => $block->id, 'ownerId' => $draft->id, 'sortOrder' => $i + 1]);
        }
    }

    /**
     * What Neo does when a page is merged into the variant
     *
     * @param \Closure(Structures): void $do
     */
    private function whenMerged(Entry $draft, \Closure $do): void
    {
        $handler = function (ElementEvent $event) use ($draft, $do): void {
            if ((int) $event->element->id === (int) $draft->id) {
                $do(Craft::$app->getStructures());
                // (each block has a place among its owner's too, in no order that Neo goes by)
                $blocks = NeoBlock::find()->innerJoin(['place' => Table::STRUCTUREELEMENTS], '[[place.elementId]] = [[elements.id]]')
                    ->where(['place.structureId' => $this->structureId])->all();
                foreach ($blocks as $block) {
                    if (!$this->isIn($draft, $block)) {
                        Db::insert(Table::ELEMENTS_OWNERS, ['elementId' => $block->id, 'ownerId' => $draft->id, 'sortOrder' => 1]);
                    }
                }
            }
        };
        Event::on(Elements::class, Elements::EVENT_AFTER_MERGE_CANONICAL_CHANGES, $handler);
        $this->undo[] = fn() => Event::off(Elements::class, Elements::EVENT_AFTER_MERGE_CANONICAL_CHANGES, $handler);
    }

    private function isIn(Entry $draft, NeoBlock $block): bool
    {
        return (new Query())->from(Table::ELEMENTS_OWNERS)->where(['elementId' => $block->id, 'ownerId' => $draft->id])->exists();
    }

    /**
     * @param bool $byOwner In the order that Craft has for an owner's blocks, not in the structure's
     * @return string[] The variant's blocks in their order: "- " before those in another
     */
    private function placed(Entry $draft, bool $byOwner = false): array
    {
        $rows = (new Query())
            ->select(['title' => 'site.title', 'level' => 'place.level', 'lft' => 'place.lft', 'rgt' => 'place.rgt'])
            ->from(['place' => Table::STRUCTUREELEMENTS])
            ->innerJoin(['site' => Table::ELEMENTS_SITES], '[[site.elementId]] = [[place.elementId]]')
            ->innerJoin(['owner' => Table::ELEMENTS_OWNERS], '[[owner.elementId]] = [[place.elementId]]')
            ->where(['place.structureId' => $this->structureId, 'owner.ownerId' => $draft->id])
            ->orderBy([$byOwner ? 'owner.sortOrder' : 'place.lft' => SORT_ASC])
            ->all();
        // (every number from 1 on is there once)
        $numbers = [...array_column($rows, 'lft'), ...array_column($rows, 'rgt')];
        sort($numbers);
        if ($rows !== []) {
            $this->assertSame(range(2, count($rows) * 2 + 1), array_map('intval', $numbers));
        }

        return array_map(fn(array $row) => str_repeat('- ', (int) $row['level'] - 1) . $row['title'], $rows);
    }
}
