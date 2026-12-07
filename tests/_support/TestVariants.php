<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\services\VariantsService;

/**
 * For tests written straight to the tests table: their variants, stored as
 * the plugin stores them (since 1.9.0 the tests table has no variant columns)
 */
final class TestVariants
{
    /**
     * Store one of a test's variants (the first, "variant", by default)
     */
    public static function add(
        int|string $testId,
        int|string|null $entryId,
        int|string|null $draftId = null,
        int|string $share = 50,
        string $key = Variant::KEY_FIRST,
    ): void {
        $testId = (int) $testId;
        $now = Db::prepareDateForDb(new DateTime());
        $sortOrder = (int) array_search($key, Variant::KEYS, true);
        Craft::$app->getDb()->createCommand()->insert(VariantsService::TABLE, [
            'testId' => $testId,
            'key' => $key,
            'sortOrder' => $sortOrder,
            'entryId' => $entryId !== null ? (int) $entryId : null,
            'draftId' => $draftId !== null ? (int) $draftId : null,
            'trafficShare' => (int) $share,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ])->execute();
        ABTestCraft::getInstance()->variants->forget($testId);
    }

    /**
     * A one-variant test's variant, for a test model built in memory
     */
    public static function one(?int $entryId, ?int $draftId = null, int $share = 50): array
    {
        return [new Variant(['entryId' => $entryId, 'draftId' => $draftId, 'trafficShare' => $share])];
    }
}
