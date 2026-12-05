<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;

/**
 * A test's variants (1.8.0), stored one row per variant. The first variant is
 * also kept in the tests table's variantEntryId / variantDraftId /
 * trafficSplit columns, which code from before 1.8.0 (and tests that only
 * ever have one variant) keep reading.
 */
class VariantsService extends Component
{
    public const TABLE = '{{%abtestcraft_variants}}';

    /** @var array<int, Variant[]> Loaded per request */
    private array $cache = [];

    /**
     * A test's stored variants, in order (empty when none are stored: a test
     * saved before 1.8.0's migration, or written straight to the database)
     *
     * @return Variant[]
     */
    public function getStoredVariants(int $testId): array
    {
        // Copies: two loaded copies of a test (before and after an edit) mustn't share variants
        if (isset($this->cache[$testId])) {
            return array_map(fn(Variant $variant) => clone $variant, $this->cache[$testId]);
        }

        $rows = (new Query())
            ->from(self::TABLE)
            ->where(['testId' => $testId])
            ->orderBy(['sortOrder' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        $variants = array_map(fn(array $row) => self::fromRow($row), $rows);
        // Remembered for one web request only: console commands and queue workers run long enough for a
        // test to change meanwhile
        if (!Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->cache[$testId] = $variants;
        }

        return array_map(fn(Variant $variant) => clone $variant, $variants);
    }

    /**
     * Load several tests' variants in one query (the Tests index, the dashboard widget)
     *
     * @param int[] $testIds
     */
    public function preload(array $testIds): void
    {
        $testIds = array_values(array_diff(array_map('intval', $testIds), array_keys($this->cache)));
        if ($testIds === [] || Craft::$app->getRequest()->getIsConsoleRequest()) {
            return;
        }
        $rows = (new Query())
            ->from(self::TABLE)
            ->where(['testId' => $testIds])
            ->orderBy(['testId' => SORT_ASC, 'sortOrder' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        foreach ($testIds as $testId) {
            $this->cache[$testId] = [];
        }
        foreach ($rows as $row) {
            $this->cache[(int) $row['testId']][] = self::fromRow($row);
        }
    }

    private static function fromRow(array $row): Variant
    {
        return new Variant([
            'id' => (int) $row['id'],
            'testId' => (int) $row['testId'],
            'key' => (string) $row['key'],
            'sortOrder' => (int) $row['sortOrder'],
            'entryId' => $row['entryId'] !== null ? (int) $row['entryId'] : null,
            'draftId' => $row['draftId'] !== null ? (int) $row['draftId'] : null,
            'trafficShare' => (int) $row['trafficShare'],
            'disabledAt' => $row['disabledAt'] ? new DateTime($row['disabledAt'] . ' UTC') : null,
            'disabledReason' => $row['disabledReason'],
        ]);
    }

    /**
     * Store a test's variants: update the ones it has, add new ones, remove
     * any it no longer has
     */
    public function saveForTest(Test $test): void
    {
        $testId = (int) $test->id;
        $variants = $test->getVariants();
        $keys = array_map(fn(Variant $variant) => $variant->key, $variants);
        $db = Craft::$app->getDb();

        $db->createCommand()->delete(self::TABLE, ['and', ['testId' => $testId], ['not in', 'key', $keys]])->execute();

        foreach (array_values($variants) as $i => $variant) {
            $columns = [
                'sortOrder' => $i,
                'entryId' => $test->isDraftVariant() ? null : $variant->entryId,
                'draftId' => $test->isDraftVariant() ? $variant->draftId : null,
                'trafficShare' => $variant->trafficShare,
                'disabledAt' => $variant->disabledAt ? Db::prepareDateForDb($variant->disabledAt) : null,
                'disabledReason' => $variant->disabledReason,
            ];
            $exists = (new Query())->from(self::TABLE)->where(['testId' => $testId, 'key' => $variant->key])->exists();
            if ($exists) {
                $db->createCommand()
                    ->update(self::TABLE, $columns, ['testId' => $testId, 'key' => $variant->key])
                    ->execute();
            } else {
                $db->createCommand()->insert(self::TABLE, $columns + [
                    'testId' => $testId,
                    'key' => $variant->key,
                    'uid' => StringHelper::UUID(),
                ])->execute();
            }
            $variant->testId = $testId;
            $variant->sortOrder = $i;
        }

        unset($this->cache[$testId]);
    }

    /**
     * IDs of the tests that have a variant draft
     *
     * @return int[]
     */
    public function getTestIdsByDraftId(int $draftId): array
    {
        return array_map('intval', (new Query())
            ->select(['testId'])
            ->from(self::TABLE)
            ->where(['draftId' => $draftId])
            ->column());
    }

    /**
     * IDs of the tests that use an entry as one of their variants
     *
     * @return int[]
     */
    public function getTestIdsByEntryId(int $entryId): array
    {
        return array_map('intval', (new Query())
            ->select(['testId'])
            ->from(self::TABLE)
            ->where(['entryId' => $entryId])
            ->column());
    }

    public function forget(?int $testId = null): void
    {
        if ($testId === null) {
            $this->cache = [];
        } else {
            unset($this->cache[$testId]);
        }
    }
}
